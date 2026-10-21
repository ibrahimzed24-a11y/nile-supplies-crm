import { createHash } from "node:crypto";
import { query } from "@/lib/db";
import { CERT_WARNING_DAYS, MIN_SUPPLIERS_PER_CATEGORY, PRODUCT_CATEGORIES } from "@/lib/crm";
import { inquiryCategories } from "@/lib/rfq";

// CRM workflows (migration 007). Each one is off until an admin activates it on /workflows, and every
// run, test and failure is written to crm_workflow_log.
export const WORKFLOWS = [
  { key: "intake_dedup", label: "Inquiry intake and de-duplication" },
  { key: "sla_tracking", label: "24 h and 48 h SLA tracking with dashboard alerts" },
  { key: "status_transitions", label: "Inquiry status transitions" },
  { key: "supplier_matching", label: "Supplier matching and Arabic RFQ preparation" },
  { key: "quote_comparison", label: "Quote intake and multi-supplier comparison" },
  { key: "buyer_notifications", label: "Buyer quote notifications" },
  { key: "order_tracking", label: "Order creation and milestone tracking" },
  { key: "logistics_records", label: "ETA and temperature-log records" },
  { key: "compliance_alerts", label: "Certification-expiry and low-supplier-coverage alerts" },
] as const;
export type WorkflowKey = (typeof WORKFLOWS)[number]["key"];

export const DEDUP_WINDOW_DAYS = 7;
export const INCOTERMS = ["EXW", "FOB", "CFR", "CIF"];
export const OFFER_SOURCES = ["email", "phone", "whatsapp", "supplier_link", "other"];

// Allowed inquiry status changes; the same table is enforced in the database (crm_inquiry_transition_allowed).
export const TRANSITIONS: Record<string, string[]> = {
  new: ["awaiting_supplier_pricing", "quoting", "quoted", "Marked Up & Ready", "lost", "closed"],
  awaiting_supplier_pricing: ["quoting", "quoted", "Marked Up & Ready", "lost", "closed"],
  quoting: ["awaiting_supplier_pricing", "quoted", "Marked Up & Ready", "lost", "closed"],
  quoted: ["quoting", "Marked Up & Ready", "won", "lost", "closed"],
  "Marked Up & Ready": ["quoting", "quoted", "won", "lost", "closed"],
  won: ["closed"],
  lost: ["new", "closed"],
  closed: [],
};

// Off when the table is missing, so the CRM behaves as before until migration 007 has run.
export async function workflowEnabled(key: WorkflowKey): Promise<boolean> {
  try {
    const rows = await query<{ enabled: boolean }>("SELECT enabled FROM crm_workflows WHERE key = $1", [key]);
    return rows[0]?.enabled === true;
  } catch {
    return false;
  }
}

export async function setWorkflow(key: WorkflowKey, enabled: boolean, actor: string) {
  await query(
    "UPDATE crm_workflows SET enabled = $2, activated_at = CASE WHEN $2 THEN now() ELSE activated_at END, " +
      "activated_by = CASE WHEN $2 THEN $3 ELSE activated_by END, updated_at = now() WHERE key = $1",
    [key, enabled, actor],
  );
  await logWorkflow(key, "info", enabled ? "Activated" : "Deactivated", { actor });
}

export async function logWorkflow(
  workflow: string,
  outcome: "ok" | "failed" | "skipped" | "info",
  detail: string,
  opts: { entityType?: string; entityId?: string | number | null; isTest?: boolean; actor?: string } = {},
) {
  try {
    await query(
      "INSERT INTO crm_workflow_log (workflow, outcome, detail, entity_type, entity_id, is_test, created_by) VALUES ($1,$2,$3,$4,$5,$6,$7)",
      [workflow, outcome, detail.slice(0, 2000), opts.entityType ?? null, opts.entityId ?? null, opts.isTest ?? false, opts.actor ?? null],
    );
  } catch (err) {
    console.error("workflow log failed", err instanceof Error ? err.message : err);
  }
}

// --- 1. Intake and de-duplication -------------------------------------------------------------
export function inquiryDedupHash(email: string, company: string, category: string | null, details: string) {
  const norm = (v: string) => v.toLowerCase().replace(/\s+/g, " ").trim();
  return createHash("sha256")
    .update([norm(email), norm(company), norm(category ?? ""), norm(details)].join("|"))
    .digest("hex");
}

export async function findRecentDuplicate(hash: string) {
  const rows = await query<{ id: string; reference: string }>(
    "SELECT id::text AS id, reference FROM inquiries WHERE dedup_hash = $1 AND created_at > now() - make_interval(days => $2) " +
      "AND status NOT IN ('lost', 'closed') ORDER BY created_at DESC LIMIT 1",
    [hash, DEDUP_WINDOW_DAYS],
  );
  return rows[0] ?? null;
}

export async function recordDuplicate(inquiryId: string, actor: string, isTest: boolean) {
  await query("UPDATE inquiries SET duplicate_count = duplicate_count + 1, last_duplicate_at = now() WHERE id = $1", [inquiryId]);
  await query("INSERT INTO activities (entity_type, entity_id, note, created_by) VALUES ('inquiry', $1, $2, $3)", [
    inquiryId,
    "Duplicate submission merged into this inquiry (same buyer, category and request within " + DEDUP_WINDOW_DAYS + " days).",
    actor,
  ]);
  await logWorkflow("intake_dedup", "ok", "Duplicate merged", { entityType: "inquiry", entityId: inquiryId, isTest, actor });
}

// --- 3. Status transitions ----------------------------------------------------------------------
export async function changeInquiryStatus(inquiryId: string, from: string, to: string, actor: string) {
  if (!(TRANSITIONS[from] ?? []).includes(to)) return { ok: false as const, error: "Status cannot change from " + from + " to " + to + "." };
  const rows = await query<{ id: string }>(
    "UPDATE inquiries SET status = $2 FROM (SELECT set_config('crm.actor', $3, true)) a " +
      "WHERE inquiries.id = $1 AND inquiries.status = $4 RETURNING inquiries.id::text AS id",
    [inquiryId, to, actor, from],
  );
  if (!rows[0]) return { ok: false as const, error: "The inquiry changed in the meantime; reload and try again." };
  await query("INSERT INTO activities (entity_type, entity_id, note, created_by) VALUES ('inquiry', $1, $2, $3)", [
    inquiryId, "Status changed from " + from + " to " + to + ".", actor,
  ]);
  return { ok: true as const };
}

// --- 4. Supplier matching -------------------------------------------------------------------------
// Only suppliers already on file are proposed; nothing is invented. The RFQ itself still goes only to
// the approved vendor list (suppliers_avl), as before.
export type SupplierMatch = {
  source: "avl" | "supplier";
  id: string;
  supplier_id: string | null;
  company_name: string;
  email: string | null;
  lead_time: string | null;
  certs: string | null;
};
export async function matchSuppliers(category: string | null, isTest: boolean, details: string | null = null): Promise<SupplierMatch[]> {
  // The categories of the requested items ("- Tomatoes (Fresh Produce): 5 kg"), or the inquiry's own
  // category when it lists no items. A supplier covering several categories ("Fresh Produce, Dairy") matches any of them.
  const categories = inquiryCategories(category ?? "", details);
  if (!categories.length) return [];
  const avl = await query<SupplierMatch>(
    "SELECT 'avl' AS source, id::text AS id, supplier_id::text AS supplier_id, company_name, email, NULL AS lead_time, NULL AS certs " +
      "FROM suppliers_avl WHERE is_active AND country = 'Egypt' AND is_test = $2 " +
      "AND EXISTS (SELECT 1 FROM regexp_split_to_table(category, '\\s*[,;/|]\\s*') c WHERE lower(trim(c)) = ANY($1::text[])) ORDER BY id",
    [categories, isTest],
  );
  const sup = await query<SupplierMatch>(
    "SELECT 'supplier' AS source, s.id::text AS id, s.id::text AS supplier_id, s.company_name, s.email, " +
      "CASE WHEN s.lead_time_min_days IS NOT NULL THEN s.lead_time_min_days || '-' || COALESCE(s.lead_time_max_days, s.lead_time_min_days) || ' days' END AS lead_time, " +
      "(SELECT string_agg(c.name || ' (expires ' || c.expires_on || ')', ', ' ORDER BY c.expires_on) FROM supplier_certifications c " +
      " WHERE c.supplier_id = s.id AND c.expires_on >= current_date) AS certs " +
      "FROM suppliers s WHERE s.is_test = $2 AND (lower(s.category) = ANY($1::text[]) " +
      "OR EXISTS (SELECT 1 FROM unnest(s.categories) sc WHERE lower(sc) = ANY($1::text[]))) ORDER BY s.company_name",
    [categories, isTest],
  );
  return [...avl, ...sup.filter((s) => !avl.some((a) => a.supplier_id === s.id))];
}

// --- 5. Supplier offers and comparison ----------------------------------------------------------
export type Offer = {
  id: string; supplier_id: string; company_name: string; currency: string; amount: string; incoterm: string;
  lead_time_days: number | null; valid_until: string | null; moq: string | null; notes: string | null;
  source: string; selected_at: string | null; created_at: string;
};
export async function listOffers(inquiryId: string): Promise<Offer[]> {
  return query<Offer>(
    "SELECT o.id::text AS id, o.supplier_id::text AS supplier_id, s.company_name, o.currency, o.amount::text AS amount, o.incoterm, " +
      "o.lead_time_days, o.valid_until::text AS valid_until, o.moq, o.notes, o.source, o.selected_at::text AS selected_at, o.created_at::text AS created_at " +
      "FROM supplier_offers o JOIN suppliers s ON s.id = o.supplier_id WHERE o.inquiry_id = $1 " +
      "ORDER BY o.currency, o.incoterm, o.amount, o.lead_time_days NULLS LAST",
    [inquiryId],
  );
}

export async function addOffer(input: {
  inquiryId: string; supplierId: string; currency: string; amount: number; incoterm: string;
  leadTimeDays: number | null; validUntil: string | null; moq: string | null; notes: string | null; source: string;
  isTest: boolean; actor: string;
}) {
  const rows = await query<{ id: string }>(
    "INSERT INTO supplier_offers (inquiry_id, supplier_id, currency, amount, incoterm, lead_time_days, valid_until, moq, notes, source, is_test, created_by) " +
      "VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10,$11,$12) ON CONFLICT DO NOTHING RETURNING id::text AS id",
    [input.inquiryId, input.supplierId, input.currency, input.amount, input.incoterm, input.leadTimeDays, input.validUntil,
      input.moq, input.notes, input.source, input.isTest, input.actor],
  );
  return rows[0]?.id ?? null; // null: the same offer was already recorded
}

// --- 7. Order creation ----------------------------------------------------------------------------
// Admin only, after the buyer accepted and the deposit is confirmed. The value comes from the latest
// buyer quote (or stays empty); the supplier from the selected offer. No price is invented.
export async function createOrderFromInquiry(inquiryId: string, offerId: string | null, actor: string) {
  const inq = (await query<{ id: string; status: string; buyer_id: string | null; is_test: boolean }>(
    "SELECT id::text AS id, status, buyer_id::text AS buyer_id, is_test FROM inquiries WHERE id = $1", [inquiryId],
  ))[0];
  if (!inq) return { ok: false as const, error: "Inquiry not found." };
  if (!["quoted", "Marked Up & Ready"].includes(inq.status)) return { ok: false as const, error: "Only a quoted inquiry can become an order." };
  const existing = await query("SELECT 1 FROM orders WHERE inquiry_id = $1 LIMIT 1", [inquiryId]);
  if (existing.length) return { ok: false as const, error: "This inquiry already has an order." };
  let supplierId: string | null = null;
  if (offerId) {
    const offer = await query<{ supplier_id: string }>(
      "UPDATE supplier_offers SET selected_at = now() WHERE id = $1 AND inquiry_id = $2 RETURNING supplier_id::text AS supplier_id", [offerId, inquiryId],
    );
    supplierId = offer[0]?.supplier_id ?? null;
  }
  const quote = (await query<{ id: string; total: string | null; currency: string }>(
    "SELECT id::text AS id, total::text AS total, currency FROM quotes WHERE inquiry_id = $1 ORDER BY created_at DESC LIMIT 1", [inquiryId],
  ))[0];
  const value = quote && quote.currency === "USD" ? quote.total : null;
  const rows = await query<{ id: string; reference: string }>(
    "INSERT INTO orders (id, reference, inquiry_id, buyer_id, supplier_id, shipment_stage, value_usd, is_test) " +
      "SELECT n.id, $6 || lpad(n.id::text, 5, '0'), $1, $2, $3, 'Deposit Received', $4, $5 FROM (SELECT nextval(pg_get_serial_sequence('orders', 'id')) AS id) n " +
      "RETURNING id::text AS id, reference",
    [inquiryId, inq.buyer_id, supplierId, value, inq.is_test, inq.is_test ? "TEST-ORD-" : "ORD-"],
  );
  await query("INSERT INTO activities (entity_type, entity_id, note, created_by) VALUES ('order', $1, $2, $3)", [
    rows[0].id, "Order created from the inquiry after deposit confirmation.", actor,
  ]);
  await logWorkflow("order_tracking", "ok", "Order " + rows[0].reference + " created", { entityType: "order", entityId: rows[0].id, isTest: inq.is_test, actor });
  return { ok: true as const, id: rows[0].id, reference: rows[0].reference };
}

// --- 8. ETA and temperature logs ------------------------------------------------------------------
export async function recordEta(orderId: string, eta: string | null, source: string, note: string | null, actor: string) {
  await query(
    "UPDATE orders SET eta = $2::date, updated_at = now() FROM (SELECT set_config('crm.actor', $3, true), set_config('crm.eta_source', $4, true), " +
      "set_config('crm.eta_note', $5, true)) a WHERE orders.id = $1",
    [orderId, eta, actor, source, note ?? ""],
  );
}

export async function recordTemperature(input: {
  orderId: string; recordedAt: string; temperatureC: number; minC: number | null; maxC: number | null;
  location: string | null; loggerId: string | null; note: string | null; actor: string;
}) {
  await query(
    "INSERT INTO order_temperature_logs (order_id, recorded_at, temperature_c, min_c, max_c, location, logger_id, note, recorded_by) VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9)",
    [input.orderId, input.recordedAt, input.temperatureC, input.minC, input.maxC, input.location, input.loggerId, input.note, input.actor],
  );
}

// --- 2 and 9. Alerts ------------------------------------------------------------------------------
type AlertRow = { kind: string; entity_key: string; href: string | null; detail: string; is_test: boolean };
// all: check every kind even when its workflow is off (used by the self-test).
export async function refreshAlerts(actor = "system", all = false) {
  const [sla, compliance, logistics] = all
    ? [true, true, true]
    : await Promise.all([workflowEnabled("sla_tracking"), workflowEnabled("compliance_alerts"), workflowEnabled("logistics_records")]);
  const found: AlertRow[] = [];
  const kinds: string[] = [];
  if (sla) {
    kinds.push("sla_24h", "sla_48h");
    found.push(...(await query<AlertRow>(
      "SELECT 'sla_24h' AS kind, 'inquiry:' || id AS entity_key, '/inquiries/' || id AS href, " +
        "reference || ': no first response within 24 h' AS detail, is_test FROM inquiries " +
        "WHERE status = 'new' AND first_response_deadline < now() " +
        "UNION ALL SELECT 'sla_48h', 'inquiry:' || id, '/inquiries/' || id, reference || ': no buyer quote within 48 h', is_test FROM inquiries " +
        "WHERE status IN ('new', 'awaiting_supplier_pricing', 'quoting') AND sla_deadline < now()",
    )));
  }
  if (compliance) {
    kinds.push("cert_expiring", "cert_expired", "low_coverage");
    found.push(...(await query<AlertRow>(
      "SELECT CASE WHEN c.expires_on < current_date THEN 'cert_expired' ELSE 'cert_expiring' END AS kind, 'cert:' || c.id AS entity_key, " +
        "'/suppliers/' || s.id AS href, s.company_name || ': ' || c.name || CASE WHEN c.expires_on < current_date THEN ' expired on ' ELSE ' expires on ' END || c.expires_on AS detail, " +
        "s.is_test FROM supplier_certifications c JOIN suppliers s ON s.id = c.supplier_id WHERE c.expires_on < current_date + $1::int",
      [CERT_WARNING_DAYS],
    )));
    const coverage = await query<{ category: string; n: number }>(
      "SELECT category, count(*)::int AS n FROM suppliers_avl WHERE is_active AND NOT is_test AND country = 'Egypt' GROUP BY category",
    );
    for (const category of PRODUCT_CATEGORIES) {
      const n = coverage.find((c) => c.category === category)?.n ?? 0;
      if (n < MIN_SUPPLIERS_PER_CATEGORY) {
        found.push({ kind: "low_coverage", entity_key: "category:" + category, href: "/suppliers",
          detail: category + ": " + n + " active approved supplier(s), minimum " + MIN_SUPPLIERS_PER_CATEGORY, is_test: false });
      }
    }
  }
  if (logistics) {
    kinds.push("eta_overdue", "temperature_excursion");
    found.push(...(await query<AlertRow>(
      "SELECT 'eta_overdue' AS kind, 'order:' || id AS entity_key, '/orders/' || id AS href, reference || ': ETA ' || eta || ' passed, not delivered' AS detail, is_test " +
        "FROM orders WHERE eta < current_date AND shipment_stage <> 'Delivered' " +
        "UNION ALL SELECT 'temperature_excursion', 'temp:' || t.id, '/orders/' || o.id, o.reference || ': ' || t.temperature_c || ' C at ' || to_char(t.recorded_at, 'YYYY-MM-DD HH24:MI') || ' outside ' || t.min_c || '..' || t.max_c || ' C', o.is_test " +
        "FROM order_temperature_logs t JOIN orders o ON o.id = t.order_id WHERE (t.min_c IS NOT NULL AND t.temperature_c < t.min_c) OR (t.max_c IS NOT NULL AND t.temperature_c > t.max_c)",
    )));
  }
  for (const a of found) {
    await query(
      "INSERT INTO crm_alerts (kind, entity_key, href, detail, is_test) VALUES ($1,$2,$3,$4,$5) ON CONFLICT (kind, entity_key) DO UPDATE " +
        "SET detail = EXCLUDED.detail, href = EXCLUDED.href, last_seen_at = now(), resolved_at = NULL",
      [a.kind, a.entity_key, a.href, a.detail, a.is_test],
    );
  }
  // An alert that is no longer found is resolved.
  await query(
    "UPDATE crm_alerts SET resolved_at = now() WHERE resolved_at IS NULL AND kind = ANY($1::text[]) AND NOT ((kind || '|' || entity_key) = ANY($2::text[]))",
    [kinds, found.map((a) => a.kind + "|" + a.entity_key)],
  );
  await logWorkflow("sla_tracking", "info", "Alerts refreshed: " + found.length + " open (" + (kinds.join(", ") || "no alert workflow active") + ")", { actor });
  return { open: found.length, kinds };
}

export type OpenAlert = { id: string; kind: string; href: string | null; detail: string; is_test: boolean; first_seen_at: string; acknowledged_at: string | null };
export async function openAlerts(): Promise<OpenAlert[]> {
  try {
    return await query<OpenAlert>(
      "SELECT id::text AS id, kind, href, detail, is_test, first_seen_at::text AS first_seen_at, acknowledged_at::text AS acknowledged_at " +
        "FROM crm_alerts WHERE resolved_at IS NULL ORDER BY acknowledged_at NULLS FIRST, first_seen_at",
    );
  } catch {
    return [];
  }
}

// Removes every isolated test record, children first. Real records are never touched.
export async function purgeTestRecords() {
  await query("DELETE FROM crm_alerts WHERE is_test");
  await query("DELETE FROM order_temperature_logs WHERE order_id IN (SELECT id FROM orders WHERE is_test)");
  await query("DELETE FROM activities WHERE (entity_type = 'order' AND entity_id IN (SELECT id FROM orders WHERE is_test)) OR (entity_type = 'inquiry' AND entity_id IN (SELECT id FROM inquiries WHERE is_test))");
  await query("DELETE FROM orders WHERE is_test");
  await query("DELETE FROM email_dispatches WHERE entity_type = 'inquiry' AND entity_id IN (SELECT id FROM inquiries WHERE is_test)");
  await query("DELETE FROM supplier_offers WHERE is_test OR inquiry_id IN (SELECT id FROM inquiries WHERE is_test)");
  await query("DELETE FROM inquiries WHERE is_test");
  await query("DELETE FROM supplier_certifications WHERE supplier_id IN (SELECT id FROM suppliers WHERE is_test)");
  await query("DELETE FROM suppliers_avl WHERE is_test");
  await query("DELETE FROM suppliers WHERE is_test");
  await query("DELETE FROM buyers WHERE is_test");
}
