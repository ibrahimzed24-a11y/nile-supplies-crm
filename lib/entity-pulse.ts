import { safeQuery } from "@/lib/db";
import { CLOSED_INQUIRY_STATUSES, UNANSWERED_INQUIRY_STATUSES } from "@/lib/crm";

// Pulse numbers for the Inquiries, Orders, Buyers and Suppliers pages and the Overview cockpit.
// Live records only (is_test rows are left out). Nothing is estimated: a value that cannot be worked out
// from the records comes back null and the page shows "Not enough data".
//
// The WHERE fragments below are shared by the counts and by the list filters, so every
// "View records →" link opens exactly the rows that were counted (with live=1 the list leaves test rows out too).

export const LAPSED_DAYS = 30;
export const CERT_ALERT_DAYS = 30;

export const INQUIRY_FIRST_RESPONSE_BREACHED = "i.status = 'new' AND i.first_response_deadline < now()";
export const INQUIRY_RESPONDED = "i.first_response_at IS NOT NULL";
export const INQUIRY_QUOTED = "EXISTS (SELECT 1 FROM quotes q WHERE q.inquiry_id = i.id)";
export const INQUIRY_ORDERED = "EXISTS (SELECT 1 FROM orders o WHERE o.inquiry_id = i.id AND NOT o.is_test)";

export const ORDER_ETA_ISSUE = "o.shipment_stage <> 'Delivered' AND (o.eta IS NULL OR o.eta < current_date)";

const BUYER_HAS_ORDER = "EXISTS (SELECT 1 FROM orders o WHERE o.buyer_id = b.id AND NOT o.is_test)";
// A customer (status Active customer, or at least one order) with no order placed in the last 30 days.
export const BUYER_LAPSED =
  `(b.status = 'active' OR ${BUYER_HAS_ORDER}) AND NOT EXISTS (SELECT 1 FROM orders o WHERE o.buyer_id = b.id AND NOT o.is_test ` +
  `AND o.created_at >= now() - interval '${LAPSED_DAYS} days')`;
export const BUYER_ORDERED = BUYER_HAS_ORDER;
export const BUYER_REPEAT = "(SELECT count(*) FROM orders o WHERE o.buyer_id = b.id AND NOT o.is_test) > 1";
export const BUYER_OPEN_INQUIRY =
  "EXISTS (SELECT 1 FROM inquiries i WHERE i.buyer_id = b.id AND NOT i.is_test AND i.status NOT IN ('won', 'lost', 'closed'))";
export const BUYER_OUTREACH = "b.outreach_status IS NOT NULL";

const CERT_EXPIRING = `c.expires_on >= current_date AND c.expires_on <= current_date + ${CERT_ALERT_DAYS}`;
export const SUPPLIER_CERT_EXPIRING = `EXISTS (SELECT 1 FROM supplier_certifications c WHERE c.supplier_id = s.id AND ${CERT_EXPIRING})`;
export const SUPPLIER_CERT_EXPIRED = "EXISTS (SELECT 1 FROM supplier_certifications c WHERE c.supplier_id = s.id AND c.expires_on < current_date)";
export const SUPPLIER_CERT_CURRENT = "EXISTS (SELECT 1 FROM supplier_certifications c WHERE c.supplier_id = s.id AND c.expires_on >= current_date)";
export const SUPPLIER_QUOTED =
  "(EXISTS (SELECT 1 FROM supplier_offers x WHERE x.supplier_id = s.id) OR EXISTS (SELECT 1 FROM supplier_quotes x WHERE x.supplier_id = s.id) " +
  "OR EXISTS (SELECT 1 FROM quotes x WHERE x.supplier_id = s.id))";
export const SUPPLIER_SUPPLIED = "EXISTS (SELECT 1 FROM orders o WHERE o.supplier_id = s.id AND NOT o.is_test)";
export const SUPPLIER_LEAD_RECORDED = "(s.lead_time_min_days IS NOT NULL OR s.lead_time_max_days IS NOT NULL)";

// The alert sentences (singular wording when the count is 1).
export const ALERT_TEXT = {
  inquiries: (n: number) => `${n} ${n === 1 ? "inquiry has" : "inquiries have"} passed the 24h first-response SLA.`,
  orders: (n: number) => `${n} ${n === 1 ? "order is" : "orders are"} overdue for delivery or missing an ETA.`,
  buyers: (n: number) => `${n} ${n === 1 ? "buyer has" : "buyers have"} not placed an order in ${LAPSED_DAYS} days.`,
  suppliers: (n: number) => `${n} supplier ${n === 1 ? "certification is" : "certifications are"} expiring within ${CERT_ALERT_DAYS} days.`,
};

export type InquiryPulse = {
  total: number;
  open: number;
  first_breached: number;
  quote_breached: number;
  responded: number;
  responded_in_24: number;
  median_first_hours: number | null;
  quoted: number;
  quoted_in_48: number;
  median_quote_hours: number | null;
  ordered: number;
};

const INQUIRY_SQL = `
WITH f AS (
  SELECT i.id, i.status, i.created_at, i.sla_deadline, i.first_response_deadline, i.first_response_at,
    (SELECT min(q.created_at) FROM quotes q WHERE q.inquiry_id = i.id) AS quoted_at,
    ${INQUIRY_ORDERED} AS ordered
  FROM inquiries i WHERE NOT i.is_test
)
SELECT count(*)::int AS total,
  count(*) FILTER (WHERE status <> ALL($1::text[]))::int AS open,
  count(*) FILTER (WHERE status = 'new' AND first_response_deadline < now())::int AS first_breached,
  count(*) FILTER (WHERE status = ANY($2::text[]) AND sla_deadline < now() AND quoted_at IS NULL)::int AS quote_breached,
  count(first_response_at)::int AS responded,
  count(*) FILTER (WHERE first_response_at <= first_response_deadline)::int AS responded_in_24,
  (percentile_cont(0.5) WITHIN GROUP (ORDER BY extract(epoch FROM first_response_at - created_at) / 3600))::float AS median_first_hours,
  count(quoted_at)::int AS quoted,
  count(*) FILTER (WHERE quoted_at <= sla_deadline)::int AS quoted_in_48,
  (percentile_cont(0.5) WITHIN GROUP (ORDER BY extract(epoch FROM quoted_at - created_at) / 3600))::float AS median_quote_hours,
  count(*) FILTER (WHERE ordered)::int AS ordered
FROM f`;

export type OrderPulse = {
  total: number;
  active: number;
  eta_issues: number;
  no_supplier: number;
  open_value: number | null;
  open_valued: number;
  delivered: number;
  delivered_timed: number;
  on_time: number;
  avg_days: number | null;
  avg_days_n: number;
};

const ORDER_SQL = `
SELECT count(*)::int AS total,
  count(*) FILTER (WHERE o.shipment_stage <> 'Delivered')::int AS active,
  count(*) FILTER (WHERE ${ORDER_ETA_ISSUE})::int AS eta_issues,
  count(*) FILTER (WHERE o.shipment_stage <> 'Delivered' AND o.supplier_id IS NULL)::int AS no_supplier,
  (sum(o.value_usd) FILTER (WHERE o.shipment_stage <> 'Delivered'))::float AS open_value,
  count(o.value_usd) FILTER (WHERE o.shipment_stage <> 'Delivered')::int AS open_valued,
  count(*) FILTER (WHERE o.shipment_stage = 'Delivered')::int AS delivered,
  count(*) FILTER (WHERE o.shipment_stage = 'Delivered' AND o.delivered_at IS NOT NULL AND o.eta IS NOT NULL)::int AS delivered_timed,
  count(*) FILTER (WHERE o.shipment_stage = 'Delivered' AND o.delivered_at IS NOT NULL AND o.eta IS NOT NULL AND o.delivered_at::date <= o.eta)::int AS on_time,
  (avg(extract(epoch FROM o.delivered_at - o.created_at) / 86400) FILTER (WHERE o.shipment_stage = 'Delivered' AND o.delivered_at IS NOT NULL))::float AS avg_days,
  count(*) FILTER (WHERE o.shipment_stage = 'Delivered' AND o.delivered_at IS NOT NULL)::int AS avg_days_n
FROM orders o WHERE NOT o.is_test`;

export type BuyerPulse = {
  contacts: number;
  companies: number;
  lapsed: number;
  ordered: number;
  repeat: number;
  open_inquiry: number;
  outreach: number;
};

const BUYER_SQL = `
SELECT count(*)::int AS contacts,
  count(DISTINCT lower(btrim(b.company_name)))::int AS companies,
  count(*) FILTER (WHERE ${BUYER_LAPSED})::int AS lapsed,
  count(*) FILTER (WHERE ${BUYER_ORDERED})::int AS ordered,
  count(*) FILTER (WHERE ${BUYER_REPEAT})::int AS repeat,
  count(*) FILTER (WHERE ${BUYER_OPEN_INQUIRY})::int AS open_inquiry,
  count(*) FILTER (WHERE ${BUYER_OUTREACH})::int AS outreach
FROM buyers b WHERE NOT b.is_test`;

export type SupplierPulse = {
  total: number;
  onboarding: number;
  active: number;
  paused: number;
  active_certified: number;
  quoted: number;
  supplied: number;
  avg_lead: number | null;
  lead_n: number;
  certs: number;
  certs_expiring: number;
  certs_expired: number;
};

const SUPPLIER_SQL = `
SELECT count(*)::int AS total,
  count(*) FILTER (WHERE s.status = 'onboarding')::int AS onboarding,
  count(*) FILTER (WHERE s.status = 'active')::int AS active,
  count(*) FILTER (WHERE s.status = 'paused')::int AS paused,
  count(*) FILTER (WHERE s.status = 'active' AND ${SUPPLIER_CERT_CURRENT})::int AS active_certified,
  count(*) FILTER (WHERE ${SUPPLIER_QUOTED})::int AS quoted,
  count(*) FILTER (WHERE ${SUPPLIER_SUPPLIED})::int AS supplied,
  (avg((COALESCE(s.lead_time_min_days, s.lead_time_max_days) + COALESCE(s.lead_time_max_days, s.lead_time_min_days)) / 2.0))::float AS avg_lead,
  count(*) FILTER (WHERE ${SUPPLIER_LEAD_RECORDED})::int AS lead_n,
  (SELECT count(*) FROM supplier_certifications c JOIN suppliers x ON x.id = c.supplier_id WHERE NOT x.is_test)::int AS certs,
  (SELECT count(*) FROM supplier_certifications c JOIN suppliers x ON x.id = c.supplier_id WHERE NOT x.is_test AND ${CERT_EXPIRING})::int AS certs_expiring,
  (SELECT count(*) FROM supplier_certifications c JOIN suppliers x ON x.id = c.supplier_id WHERE NOT x.is_test AND c.expires_on < current_date)::int AS certs_expired
FROM suppliers s WHERE NOT s.is_test`;

export async function loadInquiryPulse() {
  const [pulse, stages] = await Promise.all([
    safeQuery<InquiryPulse>(INQUIRY_SQL, [CLOSED_INQUIRY_STATUSES, UNANSWERED_INQUIRY_STATUSES]),
    safeQuery<{ status: string; n: number }>("SELECT status, count(*)::int AS n FROM inquiries WHERE NOT is_test GROUP BY status"),
  ]);
  return { pulse: pulse.rows[0] ?? null, error: pulse.error, stages: new Map(stages.rows.map((r) => [r.status, r.n])), stagesError: stages.error };
}

export async function loadOrderPulse() {
  const [pulse, stages] = await Promise.all([
    safeQuery<OrderPulse>(ORDER_SQL),
    safeQuery<{ stage: string; n: number }>("SELECT shipment_stage AS stage, count(*)::int AS n FROM orders WHERE NOT is_test GROUP BY shipment_stage"),
  ]);
  return { pulse: pulse.rows[0] ?? null, error: pulse.error, stages: new Map(stages.rows.map((r) => [r.stage, r.n])), stagesError: stages.error };
}

export async function loadBuyerPulse() {
  const [pulse, stages] = await Promise.all([
    safeQuery<BuyerPulse>(BUYER_SQL),
    safeQuery<{ status: string; n: number }>("SELECT status, count(*)::int AS n FROM buyers WHERE NOT is_test GROUP BY status"),
  ]);
  return { pulse: pulse.rows[0] ?? null, error: pulse.error, stages: new Map(stages.rows.map((r) => [r.status, r.n])), stagesError: stages.error };
}

export async function loadSupplierPulse() {
  const pulse = await safeQuery<SupplierPulse>(SUPPLIER_SQL);
  return { pulse: pulse.rows[0] ?? null, error: pulse.error };
}

export type AttentionRow = { id: string; type: string; href: string; record: string; party: string; issue: string; due: Date | string | null };

// Every open issue behind the four alerts (plus the 48 h quote SLA), soonest first.
const ATTENTION_SQL = `
SELECT * FROM (
  SELECT 'Inquiry' AS type, 'i24-' || i.id AS id, '/inquiries/' || i.id AS href, COALESCE(i.reference, '#' || i.id) AS record,
    COALESCE(b.company_name, 'No buyer') AS party, 'Passed the 24h first-response SLA' AS issue, i.first_response_deadline AS due
  FROM inquiries i LEFT JOIN buyers b ON b.id = i.buyer_id WHERE NOT i.is_test AND ${INQUIRY_FIRST_RESPONSE_BREACHED}
  UNION ALL
  SELECT 'Inquiry', 'i48-' || i.id, '/inquiries/' || i.id, COALESCE(i.reference, '#' || i.id),
    COALESCE(b.company_name, 'No buyer'), 'Past the 48 h quote SLA with no quote', i.sla_deadline
  FROM inquiries i LEFT JOIN buyers b ON b.id = i.buyer_id
  WHERE NOT i.is_test AND i.status = ANY($1::text[]) AND i.sla_deadline < now() AND NOT ${INQUIRY_QUOTED}
  UNION ALL
  SELECT 'Order', 'o-' || o.id, '/orders/' || o.id, COALESCE(o.reference, '#' || o.id), COALESCE(b.company_name, 'No buyer'),
    CASE WHEN o.eta IS NULL THEN 'Missing an ETA' ELSE 'Overdue for delivery' END, o.eta::timestamptz
  FROM orders o LEFT JOIN buyers b ON b.id = o.buyer_id WHERE NOT o.is_test AND ${ORDER_ETA_ISSUE}
  UNION ALL
  SELECT 'Buyer', 'b-' || b.id, '/buyers/' || b.id, b.company_name, COALESCE(b.contact_name, '—'),
    CASE WHEN l.last_at IS NULL THEN 'Active customer with no order yet' ELSE 'No order in ${LAPSED_DAYS} days' END, l.last_at
  FROM buyers b LEFT JOIN LATERAL (SELECT max(o.created_at) AS last_at FROM orders o WHERE o.buyer_id = b.id AND NOT o.is_test) l ON true
  WHERE NOT b.is_test AND ${BUYER_LAPSED}
  UNION ALL
  SELECT 'Supplier', 'c-' || c.id, '/suppliers/' || s.id || '#certifications', s.company_name, c.name,
    'Certification expiring within ${CERT_ALERT_DAYS} days', c.expires_on::timestamptz
  FROM supplier_certifications c JOIN suppliers s ON s.id = c.supplier_id WHERE NOT s.is_test AND ${CERT_EXPIRING}
) t ORDER BY due ASC NULLS FIRST, type, record LIMIT 60`;

export async function loadAttention() {
  return safeQuery<AttentionRow>(ATTENTION_SQL, [UNANSWERED_INQUIRY_STATUSES]);
}
