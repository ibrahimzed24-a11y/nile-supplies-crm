import { query, safeQuery } from "@/lib/db";
import { UNANSWERED_INQUIRY_STATUSES } from "@/lib/crm";

// Reports & Actions: the next step for every open inquiry and order, worked out from live CRM data.
// The CRM's own statuses map onto five working stages:
//   New              inquiry status new
//   Sourcing         inquiry awaiting_supplier_pricing or quoting, no supplier price recorded yet
//   Quotes Received  inquiry awaiting_supplier_pricing or quoting with a supplier offer or supplier-link quote
//   Confirmed        inquiry won with no order yet, or order at Deposit Received
//   Shipped          order at Shipped
// Nothing here sends a message: an action button records an internal task on the record.

export const REPORTS_TIMEZONE = "Africa/Cairo";
export const SOURCING_FOLLOW_UP_HOURS = 48;
export const SOURCING_STATUSES = ["awaiting_supplier_pricing", "quoting"];

export const STAGES = ["New", "Sourcing", "Quotes Received", "Confirmed", "Shipped"] as const;
export type Stage = (typeof STAGES)[number];

export const ACTION_KEYS = ["send_rfqs", "ping_supplier", "build_table", "request_deposit", "notify_buyer"] as const;
export type ActionKey = (typeof ACTION_KEYS)[number];

export const ACTIONS: Record<ActionKey, { label: string; step: string; adminOnly: boolean; anchor: string }> = {
  send_rfqs: { label: "Send RFQs", step: "Review & RFQ", adminOnly: false, anchor: "#rfq" },
  ping_supplier: { label: "Ping Supplier", step: "Supplier Follow-up", adminOnly: false, anchor: "#rfq" },
  build_table: { label: "Build Table", step: "Buyer Comparison", adminOnly: false, anchor: "#supplier-quote" },
  request_deposit: { label: "Request $", step: "Verify Deposit", adminOnly: true, anchor: "" },
  notify_buyer: { label: "Notify Buyer", step: "Tracking Update", adminOnly: false, anchor: "" },
};

export function isStage(value: string): value is Stage {
  return (STAGES as readonly string[]).includes(value);
}

export function isActionKey(value: string): value is ActionKey {
  return (ACTION_KEYS as readonly string[]).includes(value);
}

// The five rules. Returns null when the stage needs no action yet.
export function nextAction(stage: string | null | undefined, hoursInStatus: number): ActionKey | null {
  switch (stage) {
    case "New":
      return "send_rfqs";
    case "Sourcing":
      return hoursInStatus > SOURCING_FOLLOW_UP_HOURS ? "ping_supplier" : null;
    case "Quotes Received":
      return "build_table";
    case "Confirmed":
      return "request_deposit";
    case "Shipped":
      return "notify_buyer";
    default:
      return null;
  }
}

export type ActionItem = {
  entity_type: "inquiry" | "order";
  entity_id: string;
  reference: string;
  party: string | null;
  detail: string | null;
  raw_status: string;
  is_test: boolean;
  stage: Stage;
  since: Date;
  since_estimated: boolean;
  hours: number;
  action: ActionKey;
};

type ItemRow = Omit<ActionItem, "stage" | "hours" | "action"> & { stage: string; hours: number | string };

// since_estimated: the exact time the record entered its status is not stored, so the wait shown is
// measured from the last known change and the real wait is at least that long.
const ITEMS_SQL = `
WITH inq AS (
  SELECT 'inquiry'::text AS entity_type, i.id::text AS entity_id,
    COALESCE(i.reference, 'CRM-' || lpad(i.id::text, 5, '0')) AS reference,
    b.company_name AS party, i.category AS detail, i.status AS raw_status, i.is_test,
    CASE
      WHEN i.status = 'new' THEN 'New'
      WHEN i.status = ANY($2::text[]) AND (EXISTS (SELECT 1 FROM supplier_offers so WHERE so.inquiry_id = i.id)
        OR EXISTS (SELECT 1 FROM supplier_quotes sq WHERE sq.inquiry_id = i.id)) THEN 'Quotes Received'
      WHEN i.status = ANY($2::text[]) THEN 'Sourcing'
      WHEN i.status = 'won' AND NOT EXISTS (SELECT 1 FROM orders o WHERE o.inquiry_id = i.id) THEN 'Confirmed'
    END AS stage,
    COALESCE(i.status_changed_at, i.created_at) AS since,
    (i.status <> 'new' AND i.status_changed_at IS NULL) AS since_estimated
  FROM inquiries i LEFT JOIN buyers b ON b.id = i.buyer_id
  WHERE i.is_test = $1
), ord AS (
  SELECT 'order'::text, o.id::text, COALESCE(o.reference, '#' || o.id::text),
    b.company_name, s.company_name, o.shipment_stage, o.is_test,
    CASE o.shipment_stage WHEN 'Deposit Received' THEN 'Confirmed' WHEN 'Shipped' THEN 'Shipped' END,
    COALESCE(h.changed_at, o.updated_at, o.created_at),
    h.changed_at IS NULL
  FROM orders o
  LEFT JOIN buyers b ON b.id = o.buyer_id
  LEFT JOIN suppliers s ON s.id = o.supplier_id
  LEFT JOIN LATERAL (SELECT max(x.changed_at) AS changed_at FROM order_stage_history x
                     WHERE x.order_id = o.id AND x.to_stage = o.shipment_stage) h ON true
  WHERE o.is_test = $1
)
SELECT u.*, (extract(epoch FROM now() - u.since) / 3600)::float AS hours
FROM (SELECT * FROM inq UNION ALL SELECT * FROM ord) u
WHERE u.stage IS NOT NULL AND ($3::text IS NULL OR (u.entity_type = $3::text AND u.entity_id = $4::text))
ORDER BY u.since ASC
LIMIT 1000`;

// Every record that needs an action, longest wait first. waiting = Sourcing inquiries still inside 48 h.
export async function loadActionItems(isTest: boolean, only?: { type: string; id: string }) {
  const r = await safeQuery<ItemRow>(ITEMS_SQL, [isTest, SOURCING_STATUSES, only?.type ?? null, only?.id ?? null]);
  const rows: ActionItem[] = [];
  let waiting = 0;
  for (const row of r.rows) {
    const hours = Number(row.hours);
    const action = nextAction(row.stage, hours);
    if (action && isStage(row.stage)) rows.push({ ...row, stage: row.stage, hours, action });
    else if (row.stage === "Sourcing") waiting++;
  }
  rows.sort((a, b) => b.hours - a.hours);
  return { rows, waiting, error: r.error };
}

export type Tiles = { critical: number; pending: number; due_today: number };

// Critical: past the 48 h SLA with no quote sent (same rule as the Overview). Pending: being sourced
// with no supplier price recorded. Milestones: open orders whose ETA is today (Cairo date).
export function loadTiles(isTest: boolean) {
  return safeQuery<Tiles>(
    "SELECT " +
      "(SELECT count(*) FROM inquiries i WHERE i.is_test = $1 AND i.status = ANY($2::text[]) AND i.sla_deadline < now() " +
      "  AND NOT EXISTS (SELECT 1 FROM quotes q WHERE q.inquiry_id = i.id))::int AS critical, " +
      "(SELECT count(*) FROM inquiries i WHERE i.is_test = $1 AND i.status = ANY($3::text[]) " +
      "  AND NOT EXISTS (SELECT 1 FROM supplier_offers so WHERE so.inquiry_id = i.id) " +
      "  AND NOT EXISTS (SELECT 1 FROM supplier_quotes sq WHERE sq.inquiry_id = i.id))::int AS pending, " +
      "(SELECT count(*) FROM orders o WHERE o.is_test = $1 AND o.shipment_stage <> 'Delivered' " +
      "  AND o.eta = (now() AT TIME ZONE $4::text)::date)::int AS due_today",
    [isTest, UNANSWERED_INQUIRY_STATUSES, SOURCING_STATUSES, REPORTS_TIMEZONE],
  );
}

export type Health = {
  avg_quote_hours: number | null;
  quoted: number;
  inquiries: number;
  converted: number;
  orders_without_value: number;
};
export type BuyerRevenue = { buyer: string; total: number; orders: number };

// Share of the total held by the n largest values; null when there is nothing to divide.
export function topShare(totals: number[], n = 3) {
  const sorted = [...totals].sort((a, b) => b - a);
  const total = sorted.reduce((s, v) => s + v, 0);
  const top = sorted.slice(0, n).reduce((s, v) => s + v, 0);
  return { share: total > 0 ? top / total : null, top, total };
}

export async function loadPipelineHealth(isTest: boolean) {
  const [health, revenue] = await Promise.all([
    safeQuery<Health>(
      "WITH f AS (SELECT i.id, i.created_at, (SELECT min(q.created_at) FROM quotes q WHERE q.inquiry_id = i.id) AS quoted_at " +
        "FROM inquiries i WHERE i.is_test = $1) " +
        "SELECT (SELECT avg(extract(epoch FROM quoted_at - created_at) / 3600) FROM f WHERE quoted_at IS NOT NULL)::float AS avg_quote_hours, " +
        "(SELECT count(*) FROM f WHERE quoted_at IS NOT NULL)::int AS quoted, " +
        "(SELECT count(*) FROM f)::int AS inquiries, " +
        "(SELECT count(DISTINCT o.inquiry_id) FROM orders o JOIN f ON f.id = o.inquiry_id)::int AS converted, " +
        "(SELECT count(*) FROM orders o WHERE o.is_test = $1 AND o.value_usd IS NULL)::int AS orders_without_value",
      [isTest],
    ),
    safeQuery<BuyerRevenue>(
      "SELECT COALESCE(min(b.company_name), 'Orders with no buyer') AS buyer, sum(o.value_usd)::float AS total, count(*)::int AS orders " +
        "FROM orders o LEFT JOIN buyers b ON b.id = o.buyer_id WHERE o.is_test = $1 AND o.value_usd IS NOT NULL " +
        "GROUP BY lower(btrim(b.company_name)) ORDER BY total DESC",
      [isTest],
    ),
  ]);
  return { health: health.rows[0] ?? null, revenue: revenue.rows, error: health.error ?? revenue.error };
}

export type OpenAction = { id: string; entity_type: string; entity_id: string; action: string; created_by: string | null; created_at: Date };

export function loadOpenActions(isTest: boolean) {
  return safeQuery<OpenAction>(
    "SELECT id::text AS id, entity_type, entity_id::text AS entity_id, action, created_by, created_at FROM crm_report_actions " +
      "WHERE status = 'open' AND is_test = $1",
    [isTest],
  );
}

export async function logReports(outcome: "ok" | "failed" | "info", detail: string, isTest: boolean, actor: string, entity?: { type: string; id: string }) {
  await query(
    "INSERT INTO crm_workflow_log (workflow, outcome, detail, entity_type, entity_id, is_test, created_by) VALUES ('reports', $1, $2, $3, $4, $5, $6)",
    [outcome, detail.slice(0, 1000), entity?.type ?? null, entity?.id ?? null, isTest, actor],
  );
}

// Records the action as an open internal task. Returns false when the same task is already open.
export async function queueReportAction(item: Pick<ActionItem, "entity_type" | "entity_id" | "reference" | "stage" | "action" | "is_test">, actor: string) {
  const def = ACTIONS[item.action];
  const rows = await query<{ id: string }>(
    "INSERT INTO crm_report_actions (entity_type, entity_id, stage, action, is_test, created_by) VALUES ($1, $2, $3, $4, $5, $6) " +
      "ON CONFLICT (entity_type, entity_id, action) WHERE status = 'open' DO NOTHING RETURNING id::text AS id",
    [item.entity_type, item.entity_id, item.stage, item.action, item.is_test, actor],
  );
  if (!rows.length) return false;
  await query("INSERT INTO activities (entity_type, entity_id, note, created_by) VALUES ($1, $2, $3, $4)", [
    item.entity_type,
    item.entity_id,
    "Reports & Actions: \"" + def.label + "\" queued (" + item.stage + " => " + def.step + "). Internal task only, nothing was sent.",
    actor,
  ]);
  await logReports("info", def.label + " queued for " + item.reference, item.is_test, actor, { type: item.entity_type, id: item.entity_id });
  return true;
}

// Closes an open task. Returns false when it was already closed.
export async function completeReportAction(id: string, actor: string) {
  const rows = await query<{ entity_type: string; entity_id: string; action: string; is_test: boolean }>(
    "UPDATE crm_report_actions SET status = 'done', done_by = $2, done_at = now() WHERE id = $1 AND status = 'open' " +
      "RETURNING entity_type, entity_id::text AS entity_id, action, is_test",
    [id, actor],
  );
  const row = rows[0];
  if (!row) return false;
  const label = isActionKey(row.action) ? ACTIONS[row.action].label : row.action;
  await query("INSERT INTO activities (entity_type, entity_id, note, created_by) VALUES ($1, $2, $3, $4)", [
    row.entity_type,
    row.entity_id,
    "Reports & Actions: \"" + label + "\" marked done.",
    actor,
  ]);
  return true;
}
