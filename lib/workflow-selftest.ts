import { query } from "@/lib/db";
import { sendEmail } from "@/lib/email";
import { buildEmail, dispatchSupplierRfq, groupSuppliers, latinLeftovers, parseRfqItems } from "@/lib/rfq";
import {
  addOffer, changeInquiryStatus, createOrderFromInquiry, findRecentDuplicate, inquiryDedupHash, listOffers, logWorkflow,
  matchSuppliers, recordEta, recordTemperature, refreshAlerts, type WorkflowKey,
} from "@/lib/workflows";

// Runs every workflow end to end on isolated test records (is_test = true, *.example.test addresses,
// "TEST" labels). Nothing real is emailed, priced or ordered: every send to a test address is suppressed.
export type StepResult = { workflow: WorkflowKey; ok: boolean; detail: string };

export async function runSelfTest(actor: string): Promise<StepResult[]> {
  const results: StepResult[] = [];
  const stamp = Date.now().toString(36);
  const ctx: { buyerId?: string; inquiryId?: string; supplierId?: string; supplier2Id?: string; lateId?: string; orderId?: string; offerIds: string[] } = { offerIds: [] };
  const category = "Dry Goods";
  const buyerEmail = "buyer-" + stamp + "@example.test";
  const details = "TEST self-check " + stamp + "\nMessage: TEST ONLY, not a real request.";

  async function step(workflow: WorkflowKey, fn: () => Promise<string>) {
    try {
      const detail = await fn();
      results.push({ workflow, ok: true, detail });
      await logWorkflow(workflow, "ok", "Self-test: " + detail, { isTest: true, actor });
    } catch (err) {
      const detail = err instanceof Error ? err.message : String(err);
      results.push({ workflow, ok: false, detail });
      await logWorkflow(workflow, "failed", "Self-test: " + detail, { isTest: true, actor });
    }
  }
  function check(cond: unknown, message: string) {
    if (!cond) throw new Error(message);
  }

  await step("intake_dedup", async () => {
    const buyer = await query<{ id: string }>(
      "INSERT INTO buyers (company_name, contact_name, email, notes, is_test) VALUES ($1, 'TEST Contact', $2, 'Self-test record', true) RETURNING id::text AS id",
      ["TEST Resort " + stamp, buyerEmail],
    );
    ctx.buyerId = buyer[0].id;
    const hash = inquiryDedupHash(buyerEmail, "TEST Resort " + stamp, category, details);
    const inq = await query<{ id: string }>(
      "INSERT INTO inquiries (id, reference, buyer_id, category, details, dedup_hash, is_test) " +
        "SELECT n.id, 'TEST-' || lpad(n.id::text, 5, '0'), $1, $2, $3, $4, true FROM (SELECT nextval(pg_get_serial_sequence('inquiries', 'id')) AS id) n RETURNING id::text AS id",
      [ctx.buyerId, category, details, hash],
    );
    ctx.inquiryId = inq[0].id;
    const again = inquiryDedupHash(" " + buyerEmail.toUpperCase(), "test resort " + stamp, category, details.replace("\n", "\n  "));
    const dup = await findRecentDuplicate(again);
    check(dup?.id === ctx.inquiryId, "a resubmission was not recognised as a duplicate");
    const other = await findRecentDuplicate(inquiryDedupHash(buyerEmail, "TEST Resort " + stamp, "Beverages", details));
    check(!other, "a different category was treated as a duplicate");
    return "inquiry created; resubmission detected as duplicate; different request not merged";
  });

  await step("sla_tracking", async () => {
    check(ctx.inquiryId, "no test inquiry");
    const row = await query<{ h24: number; h48: number }>(
      "SELECT round(extract(epoch FROM first_response_deadline - created_at) / 3600)::int AS h24, round(extract(epoch FROM sla_deadline - created_at) / 3600)::int AS h48 FROM inquiries WHERE id = $1",
      [ctx.inquiryId],
    );
    check(row[0]?.h24 === 24 && row[0]?.h48 === 48, "deadlines are not 24 h / 48 h");
    const late = await query<{ id: string }>(
      "INSERT INTO inquiries (id, reference, buyer_id, category, details, is_test, created_at, first_response_deadline, sla_deadline) " +
        "SELECT n.id, 'TEST-' || lpad(n.id::text, 5, '0'), $1, $2, 'TEST overdue SLA check', true, now() - interval '50 hours', now() - interval '26 hours', now() - interval '2 hours' " +
        "FROM (SELECT nextval(pg_get_serial_sequence('inquiries', 'id')) AS id) n RETURNING id::text AS id",
      [ctx.buyerId, category],
    );
    ctx.lateId = late[0].id;
    await refreshAlerts(actor, true);
    const alerts = await query<{ kind: string }>("SELECT kind FROM crm_alerts WHERE entity_key = $1 AND resolved_at IS NULL", ["inquiry:" + late[0].id]);
    const kinds = alerts.map((a) => a.kind).sort().join(",");
    check(kinds === "sla_24h,sla_48h", "overdue inquiry raised [" + kinds + "] instead of sla_24h,sla_48h");
    return "deadlines 24 h / 48 h; overdue test inquiry raised both dashboard alerts";
  });

  await step("status_transitions", async () => {
    check(ctx.inquiryId, "no test inquiry");
    const bad = await changeInquiryStatus(ctx.inquiryId!, "new", "won", actor);
    check(!bad.ok, "new -> won was allowed");
    const stale = await changeInquiryStatus(ctx.inquiryId!, "quoting", "quoted", actor);
    check(!stale.ok, "a change from a stale status was applied");
    const good = await changeInquiryStatus(ctx.inquiryId!, "new", "quoting", actor);
    check(good.ok, "new -> quoting refused: " + (good.ok ? "" : good.error));
    const hist = await query<{ n: number; fr: string | null }>(
      "SELECT count(*)::int AS n, (SELECT first_response_at::text FROM inquiries WHERE id = $1) AS fr FROM inquiry_status_history WHERE inquiry_id = $1 AND to_status = 'quoting'",
      [ctx.inquiryId],
    );
    check(hist[0].n === 1 && hist[0].fr, "history or first response time not recorded");
    return "new -> won refused; stale change refused; new -> quoting recorded in history with first response time";
  });

  await step("supplier_matching", async () => {
    check(ctx.inquiryId, "no test inquiry");
    const s1 = await query<{ id: string }>(
      "INSERT INTO suppliers (company_name, contact_name, email, category, categories, notes, is_test) VALUES ($1, 'TEST', $2, $3, ARRAY[$3], 'Self-test record', true) RETURNING id::text AS id",
      ["TEST Supplier A " + stamp, "supplier-a-" + stamp + "@example.test", category],
    );
    const s2 = await query<{ id: string }>(
      "INSERT INTO suppliers (company_name, contact_name, email, category, categories, notes, is_test) VALUES ($1, 'TEST', $2, $3, ARRAY[$3], 'Self-test record', true) RETURNING id::text AS id",
      ["TEST Supplier B " + stamp, "supplier-b-" + stamp + "@example.test", category],
    );
    ctx.supplierId = s1[0].id;
    ctx.supplier2Id = s2[0].id;
    await query(
      "INSERT INTO suppliers_avl (supplier_id, company_name, email, category, country, is_active, notes, is_test) VALUES ($1, $2, $3, $4, 'Egypt', true, 'Self-test record', true)",
      [ctx.supplierId, "TEST Supplier A " + stamp, "supplier-a-" + stamp + "@example.test", category],
    );
    const matches = await matchSuppliers(category, true);
    check(matches.length >= 2, "expected 2 test matches, got " + matches.length);
    const real = await matchSuppliers(category, false);
    check(!real.some((m) => m.company_name.startsWith("TEST Supplier")), "test suppliers leaked into real matching");
    check(ctx.lateId, "no test inquiry in New for the RFQ");
    const rfq = await dispatchSupplierRfq(ctx.lateId!);
    const disp = await query<{ status: string }>(
      "SELECT status FROM email_dispatches WHERE kind = 'supplier_rfq' AND entity_type = 'inquiry' AND entity_id = $1", [ctx.lateId],
    );
    check(disp[0]?.status === "suppressed", "RFQ dispatch status " + (disp[0]?.status ?? "none") + " (" + JSON.stringify(rfq).slice(0, 200) + ")");
    const second = await dispatchSupplierRfq(ctx.lateId!);
    const count = await query<{ n: number }>(
      "SELECT count(*)::int AS n FROM email_dispatches WHERE kind = 'supplier_rfq' AND entity_type = 'inquiry' AND entity_id = $1", [ctx.lateId],
    );
    check(count[0].n === 1, "second RFQ created another dispatch");
    // Arabic RFQ: a supplier gets only the items in the categories it covers, no English, no buyer phone.
    const parsed = parseRfqItems("Procurement Pocket items:\n- Tomatoes (Fresh Produce): 5 Metric Tons (MT)\n- Egyptian Rice (Dry Goods): 5 Metric Tons (MT)\n\nNotes:\nPhone / WhatsApp: 9825115");
    const groups = groupSuppliers([{ email: "a@example.test", company_name: "TEST", category: "Fresh Produce" }], ["fresh produce", "dry goods"], parsed.items);
    check(groups.length === 1 && groups[0].items.map((i) => i.name).join() === "Tomatoes", "a Fresh Produce supplier should get Tomatoes only");
    const ar = buildEmail({ reference: "TEST-1", categories: groups[0].categories, items: groups[0].items, freeText: "", requiredBy: "", attached: 0 });
    const latin = latinLeftovers(ar, "TEST-1");
    check(!latin.length, "English left in the Arabic RFQ: " + latin.join(", "));
    check(!(ar.subject + ar.text + ar.html).includes("9825115"), "buyer phone leaked into the RFQ");
    check(ar.text.includes("+20 120 345 5111") && ar.text.includes("+960 923 0264") && ar.text.includes("contact@nilesupplies.com"), "RFQ contact lines missing");
    return matches.length + " test suppliers matched, none leaked to real matching; Arabic RFQ built (items filtered by category, no English) and suppressed (not sent); repeat RFQ blocked" + (second ? "" : "");
  });

  await step("quote_comparison", async () => {
    check(ctx.inquiryId && ctx.supplierId && ctx.supplier2Id, "no test suppliers");
    const base = { inquiryId: ctx.inquiryId!, currency: "USD", incoterm: "FOB", validUntil: null, moq: null, source: "email", isTest: true, actor };
    const a = await addOffer({ ...base, supplierId: ctx.supplierId!, amount: 100, leadTimeDays: 21, notes: "TEST figure, not a price" });
    const dup = await addOffer({ ...base, supplierId: ctx.supplierId!, amount: 100, leadTimeDays: 21, notes: "TEST duplicate" });
    const b = await addOffer({ ...base, supplierId: ctx.supplier2Id!, amount: 90, leadTimeDays: 30, notes: "TEST figure, not a price" });
    check(a && b && !dup, "offer insert or duplicate prevention failed");
    ctx.offerIds = [b!, a!];
    const offers = await listOffers(ctx.inquiryId!);
    check(offers.length === 2 && offers[0].id === b, "comparison not ordered by price");
    return "2 test offers compared (lowest first); identical offer rejected as duplicate";
  });

  await step("buyer_notifications", async () => {
    const r = await sendEmail(buyerEmail, "TEST quote notification", "TEST", []);
    check(r.id?.startsWith("suppressed:") && !r.error, "buyer email was not suppressed: " + (r.error ?? r.id));
    return "buyer quote email to a test address suppressed (nothing sent)";
  });

  await step("order_tracking", async () => {
    check(ctx.inquiryId, "no test inquiry");
    const early = await createOrderFromInquiry(ctx.inquiryId!, ctx.offerIds[0] ?? null, actor);
    check(!early.ok, "an order was created for an unquoted inquiry");
    await query("UPDATE inquiries SET status = 'quoted' FROM (SELECT set_config('crm.actor', $2, true)) a WHERE inquiries.id = $1", [ctx.inquiryId, actor]);
    const made = await createOrderFromInquiry(ctx.inquiryId!, ctx.offerIds[0] ?? null, actor);
    check(made.ok, "order creation failed: " + (made.ok ? "" : made.error));
    ctx.orderId = made.ok ? made.id : undefined;
    const again = await createOrderFromInquiry(ctx.inquiryId!, null, actor);
    check(!again.ok, "a second order was created for the same inquiry");
    await query("UPDATE orders SET shipment_stage = 'PO Issued' WHERE id = $1", [ctx.orderId]);
    const hist = await query<{ n: number }>("SELECT count(*)::int AS n FROM order_stage_history WHERE order_id = $1", [ctx.orderId]);
    check(hist[0].n === 2, "milestone history has " + hist[0].n + " rows, expected 2");
    return "unquoted inquiry refused; test order " + (made.ok ? made.reference : "") + " created once; duplicate refused; milestones logged";
  });

  await step("logistics_records", async () => {
    check(ctx.orderId, "no test order");
    await recordEta(ctx.orderId!, "2000-01-01", "carrier", "TEST ETA", actor);
    await recordTemperature({ orderId: ctx.orderId!, recordedAt: new Date().toISOString(), temperatureC: -12, minC: -25, maxC: -18,
      location: "TEST", loggerId: "TEST-LOGGER", note: "TEST reading", actor });
    const eta = await query<{ n: number }>("SELECT count(*)::int AS n FROM order_eta_updates WHERE order_id = $1 AND source = 'carrier'", [ctx.orderId]);
    check(eta[0].n === 1, "ETA update not logged");
    await refreshAlerts(actor, true);
    const alerts = await query<{ kind: string }>(
      "SELECT kind FROM crm_alerts WHERE resolved_at IS NULL AND (entity_key = $1 OR entity_key IN (SELECT 'temp:' || id FROM order_temperature_logs WHERE order_id = $2::bigint)) ORDER BY kind",
      ["order:" + ctx.orderId, ctx.orderId],
    );
    check(alerts.map((a) => a.kind).join(",") === "eta_overdue,temperature_excursion", "alerts were [" + alerts.map((a) => a.kind).join(",") + "]");
    return "ETA change logged with source; temperature reading stored; overdue ETA and excursion alerts raised";
  });

  await step("compliance_alerts", async () => {
    check(ctx.supplierId, "no test supplier");
    const cert = await query<{ id: string }>(
      "INSERT INTO supplier_certifications (supplier_id, name, certificate_number, issued_by, issued_on, expires_on, notes, created_by) " +
        "VALUES ($1, 'TEST certificate', 'TEST-0000', 'TEST', current_date - 300, current_date + 10, 'Self-test record, not a real certificate', $2) RETURNING id::text AS id",
      [ctx.supplierId, actor],
    );
    await refreshAlerts(actor, true);
    const a = await query<{ n: number }>("SELECT count(*)::int AS n FROM crm_alerts WHERE kind = 'cert_expiring' AND entity_key = $1 AND resolved_at IS NULL", ["cert:" + cert[0].id]);
    check(a[0].n === 1, "certificate expiry alert not raised");
    const low = await query<{ n: number }>("SELECT count(*)::int AS n FROM crm_alerts WHERE kind = 'low_coverage' AND resolved_at IS NULL");
    return "expiring test certificate raised an alert; " + low[0].n + " category(ies) below the minimum supplier coverage";
  });

  return results;
}
