import { query } from "@/lib/db";
import {
  ACTIONS,
  REPORTS_TIMEZONE,
  completeReportAction,
  loadActionItems,
  loadTiles,
  logReports,
  nextAction,
  queueReportAction,
  topShare,
} from "@/lib/reports";
import { demandInsight, funnelInsight, loadPulse, trendOf, type PulseRow } from "@/lib/pulse";

// Self-test for Reports & Actions. Pure checks of every rule, then an end-to-end pass on its own
// test records (is_test, @example.test, paused supplier) that are deleted again in finally.
// Real records are never read for writing, and nothing is emailed or messaged.

export type SelfTestResult = { name: string; pass: boolean; detail: string };

export async function runReportsSelfTest(actor: string) {
  const results: SelfTestResult[] = [];
  const check = (name: string, pass: boolean, detail = "") => results.push({ name, pass, detail });

  check("Rule: New => Review & RFQ / Send RFQs", nextAction("New", 1) === "send_rfqs" && ACTIONS.send_rfqs.step === "Review & RFQ");
  check("Rule: Sourcing at 48 h exactly => no action yet", nextAction("Sourcing", 48) === null);
  check("Rule: Sourcing over 48 h => Supplier Follow-up / Ping Supplier", nextAction("Sourcing", 48.01) === "ping_supplier" && ACTIONS.ping_supplier.step === "Supplier Follow-up");
  check("Rule: Quotes Received => Buyer Comparison / Build Table", nextAction("Quotes Received", 0) === "build_table" && ACTIONS.build_table.step === "Buyer Comparison");
  check("Rule: Confirmed => Verify Deposit / Request $ (admin only)", nextAction("Confirmed", 0) === "request_deposit" && ACTIONS.request_deposit.adminOnly);
  check("Rule: Shipped => Tracking Update / Notify Buyer", nextAction("Shipped", 0) === "notify_buyer" && ACTIONS.notify_buyer.step === "Tracking Update");
  check("Rule: other stages => no action", nextAction("Delivered", 500) === null && nextAction(null, 500) === null);
  const share = topShare([50, 30, 10, 10]);
  check("Top 3 share of revenue", share.share === 0.9, String(share.share));
  check("Top 3 share with no revenue is not a number", topShare([]).share === null);
  check("Pulse: no trend without a previous window", trendOf(5, 4, null, 0) === null);
  check("Pulse: no trend below the minimum sample", trendOf(5, 2, 4, 5) === null);
  check("Pulse: trend is current minus previous", trendOf(5, 3, 4, 3)?.delta === 1);
  const sample: PulseRow = {
    inquiries: 4, quoted: 1, ordered: 1, delivered: 0, avg_quote_hours: 1, timed: 1, speed_cur: null, speed_cur_n: 0,
    speed_prev: null, speed_prev_n: 0, conv_cur: 0, conv_cur_n: 0, conv_prev: 0, conv_prev_n: 0,
    overdue_unquoted: 3, lost_unordered: 0, unlinked_orders: 0,
  };
  const said = funnelInsight(sample) ?? "";
  check("Pulse: insight names the biggest funnel gap", said.startsWith("3 of 4 inquiries (75%) have no buyer quote yet") && said.includes("3 are past"), said);
  check("Pulse: no insight without inquiries", funnelInsight({ ...sample, inquiries: 0, quoted: 0, ordered: 0 }) === null);
  check("Pulse: no demand insight on a tie", demandInsight([
    { category: "X", inquiries: 2, ordered: 0, order_value: 0 },
    { category: "Y", inquiries: 2, ordered: 0, order_value: 0 },
  ]) === null);

  const tag = "TEST-RPT-" + Date.now().toString(36).toUpperCase();
  const ids = { buyer: "", supplier: "", inquiries: [] as string[], orders: [] as string[] };
  try {
    const before = (await loadTiles(true)).rows[0];
    const pulseBefore = await loadPulse(true);
    ids.buyer = (await query<{ id: string }>(
      "INSERT INTO buyers (company_name, contact_name, email, status, is_test) VALUES ($1, 'Self-test', $2, 'prospect', true) RETURNING id::text AS id",
      [tag + " Resort", tag.toLowerCase() + "@example.test"],
    ))[0].id;
    ids.supplier = (await query<{ id: string }>(
      "INSERT INTO suppliers (company_name, email, status, notes, is_test) VALUES ($1, $2, 'paused', 'TEST supplier for the Reports self-test', true) RETURNING id::text AS id",
      [tag + " Supplier", tag.toLowerCase() + ".supplier@example.test"],
    ))[0].id;
    const inquiry = async (key: string, status: string, hoursAgo: number, slaHours: number) => {
      const id = (await query<{ id: string }>(
        "INSERT INTO inquiries (reference, buyer_id, category, details, status, is_test, created_at, status_changed_at, sla_deadline) " +
          "VALUES ($1, $2, 'TEST reports', 'TEST record for the Reports self-test', $3::text, true, now() - $4::float8 * interval '1 hour', " +
          "CASE WHEN $3::text = 'new' THEN NULL ELSE now() - $4::float8 * interval '1 hour' END, now() + $5::float8 * interval '1 hour') RETURNING id::text AS id",
        [tag + "-" + key, ids.buyer, status, hoursAgo, slaHours],
      ))[0].id;
      ids.inquiries.push(id);
      return id;
    };
    const A = await inquiry("A", "new", 5, 43);
    const B = await inquiry("B", "awaiting_supplier_pricing", 60, -12);
    const C = await inquiry("C", "quoting", 10, 38);
    const D = await inquiry("D", "quoting", 20, 28);
    const E = await inquiry("E", "won", 30, 18);
    await query(
      "INSERT INTO supplier_offers (inquiry_id, supplier_id, currency, amount, incoterm, notes, source, is_test, created_by) VALUES ($1, $2, 'USD', 1, 'EXW', 'TEST placeholder, not a real price', 'other', true, $3)",
      [D, ids.supplier, actor],
    );
    const order = async (key: string, stage: string, etaToday: boolean) => {
      const id = (await query<{ id: string }>(
        "INSERT INTO orders (reference, buyer_id, supplier_id, shipment_stage, eta, is_test) " +
          "VALUES ($1, $2, $3, $4, CASE WHEN $5::boolean THEN (now() AT TIME ZONE $6::text)::date END, true) RETURNING id::text AS id",
        [tag + "-" + key, ids.buyer, ids.supplier, stage, etaToday, REPORTS_TIMEZONE],
      ))[0].id;
      ids.orders.push(id);
      return id;
    };
    const F = await order("F", "Deposit Received", false);
    const G = await order("G", "Shipped", true);
    // H: quoted 30 h after it arrived, ordered and delivered, for the funnel, speed, demand and pipeline checks.
    const H = await inquiry("H", "quoted", 30, 18);
    await query(
      "INSERT INTO quotes (inquiry_id, reference, idempotency_key, currency, line_items, base_subtotal, margin_percent, margin_amount, freight, total, notes, created_by) " +
        "VALUES ($1, $2, $2, 'USD', $3::jsonb, 1, 0, 0, 0, 1, 'TEST quote for the Reports self-test', $4)",
      [H, tag + "-Q", JSON.stringify([{ description: tag + " item", quantity: 12.5, unit: "kg", basePrice: 0.08, unitPrice: 0.08, amount: 1, baseAmount: 1 }]), actor],
    );
    const I = (await query<{ id: string }>(
      "INSERT INTO orders (reference, inquiry_id, buyer_id, supplier_id, shipment_stage, value_usd, delivered_at, is_test) VALUES ($1, $2, $3, $4, 'Delivered', 100, now(), true) RETURNING id::text AS id",
      [tag + "-I", H, ids.buyer, ids.supplier],
    ))[0].id;
    ids.orders.push(I);

    const items = await loadActionItems(true);
    if (items.error) throw new Error(items.error);
    const mine = items.rows.filter((r) => r.reference.startsWith(tag));
    const find = (type: string, id: string) => mine.find((r) => r.entity_type === type && r.entity_id === id);
    const expect = (name: string, type: string, id: string, stage: string | null, action: string | null) => {
      const row = find(type, id);
      check(name, stage === null ? !row : row?.stage === stage && row?.action === action, row ? row.stage + " / " + row.action : "not listed");
    };
    expect("Live: new inquiry => Send RFQs", "inquiry", A, "New", "send_rfqs");
    expect("Live: sourcing 60 h => Ping Supplier", "inquiry", B, "Sourcing", "ping_supplier");
    expect("Live: sourcing 10 h => not listed yet", "inquiry", C, null, null);
    expect("Live: supplier offer recorded => Build Table", "inquiry", D, "Quotes Received", "build_table");
    expect("Live: won inquiry without order => Request $", "inquiry", E, "Confirmed", "request_deposit");
    expect("Live: order at Deposit Received => Request $", "order", F, "Confirmed", "request_deposit");
    expect("Live: order Shipped => Notify Buyer", "order", G, "Shipped", "notify_buyer");
    const order4 = mine.filter((r) => r.entity_type === "inquiry").map((r) => r.entity_id).join(",");
    check("Sort: longest wait first", order4 === [B, E, D, A].join(","), order4);

    const after = (await loadTiles(true)).rows[0];
    if (before && after) {
      check("Tile Critical counts the SLA breach", after.critical - before.critical === 1, before.critical + " => " + after.critical);
      check("Tile Pending counts sourcing without supplier price", after.pending - before.pending === 2, before.pending + " => " + after.pending);
      check("Tile Milestones counts the order due today", after.due_today - before.due_today === 1, before.due_today + " => " + after.due_today);
    } else check("Tiles load", false, "no tile row");

    const pulseAfter = await loadPulse(true);
    const pb = pulseBefore.pulse;
    const pa = pulseAfter.pulse;
    if (pulseAfter.error || !pb || !pa) {
      check("Pulse loads", false, pulseAfter.error ?? "no pulse row");
    } else {
      const d = (k: "inquiries" | "quoted" | "ordered" | "delivered" | "timed") => pa[k] - pb[k];
      check("Funnel: Total Inquiries counts every inquiry", d("inquiries") === 6, String(d("inquiries")));
      check("Funnel: Quotes Sent counts quoted, won and ordered inquiries", d("quoted") === 2, String(d("quoted")));
      check("Funnel: Orders Placed counts the linked order", d("ordered") === 1, String(d("ordered")));
      check("Funnel: Successfully Delivered counts the delivered order", d("delivered") === 1, String(d("delivered")));
      check("Funnel: each step is at most the one before", pa.inquiries >= pa.quoted && pa.quoted >= pa.ordered && pa.ordered >= pa.delivered);
      check("Sourcing speed: the quoted inquiry is timed", d("timed") === 1, String(d("timed")));
    }
    const plb = pulseBefore.pipeline;
    const pla = pulseAfter.pipeline;
    if (plb && pla) {
      check("Pipeline: open orders counted, delivered order left out", pla.open_orders - plb.open_orders === 2 && pla.orders_value === plb.orders_value, plb.open_orders + " => " + pla.open_orders);
      check("Pipeline: open orders without a value are flagged", pla.orders_no_value - plb.orders_no_value === 2);
    } else check("Pipeline loads", false, pulseAfter.error ?? "no pipeline row");
    const cat = (rows: typeof pulseAfter.categories) => rows.find((c) => c.category === "TEST reports")?.inquiries ?? 0;
    check("Demand: category counts the test inquiries", cat(pulseAfter.categories) - cat(pulseBefore.categories) === 6, String(cat(pulseAfter.categories)));
    const item = pulseAfter.products.find((r) => r.product === tag + " item");
    check("Demand: quoted product volume kept per unit", item?.quantity === 12.5 && item?.unit === "kg", item ? item.quantity + " " + item.unit : "not listed");

    const rowA = find("inquiry", A);
    if (rowA) {
      const first = await queueReportAction(rowA, actor);
      const second = await queueReportAction(rowA, actor);
      check("Duplicate action: second click refused", first && !second);
      const open = await query<{ id: string }>(
        "SELECT id::text AS id FROM crm_report_actions WHERE entity_type = 'inquiry' AND entity_id = $1 AND status = 'open'",
        [A],
      );
      const done = open[0] ? await completeReportAction(open[0].id, actor) : false;
      const again = await queueReportAction(rowA, actor);
      check("Action can be queued again after it is marked done", done && again);
    } else check("Duplicate action", false, "test inquiry A not listed");
  } catch (err) {
    check("Self-test ran to the end", false, err instanceof Error ? err.message : "error");
  } finally {
    const all = [...ids.inquiries, ...ids.orders];
    try {
      if (all.length) {
        await query("DELETE FROM crm_report_actions WHERE is_test AND entity_id = ANY($1::bigint[])", [all]);
        await query(
          "DELETE FROM activities WHERE (entity_type = 'inquiry' AND entity_id = ANY($1::bigint[])) OR (entity_type = 'order' AND entity_id = ANY($2::bigint[]))",
          [ids.inquiries, ids.orders],
        );
      }
      if (ids.orders.length) await query("DELETE FROM orders WHERE is_test AND id = ANY($1::bigint[])", [ids.orders]);
      if (ids.inquiries.length) {
        await query("DELETE FROM supplier_offers WHERE is_test AND inquiry_id = ANY($1::bigint[])", [ids.inquiries]);
        await query("DELETE FROM quotes WHERE inquiry_id IN (SELECT id FROM inquiries WHERE is_test AND id = ANY($1::bigint[]))", [ids.inquiries]);
        await query("DELETE FROM inquiries WHERE is_test AND id = ANY($1::bigint[])", [ids.inquiries]);
      }
      if (ids.supplier) await query("DELETE FROM suppliers WHERE is_test AND id = $1", [ids.supplier]);
      if (ids.buyer) await query("DELETE FROM buyers WHERE is_test AND id = $1", [ids.buyer]);
      check("Cleanup: test records removed", true);
    } catch (err) {
      check("Cleanup: test records removed", false, err instanceof Error ? err.message : "error");
    }
  }
  const failed = results.filter((r) => !r.pass);
  await logReports(
    failed.length ? "failed" : "ok",
    "Self-test " + (results.length - failed.length) + "/" + results.length + " passed" + (failed.length ? ". Failed: " + failed.map((f) => f.name + (f.detail ? " (" + f.detail + ")" : "")).join("; ") : ""),
    true,
    actor,
  );
  return results;
}
