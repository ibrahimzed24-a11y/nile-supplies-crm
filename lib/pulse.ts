import { safeQuery } from "@/lib/db";
import { UNANSWERED_INQUIRY_STATUSES } from "@/lib/crm";

// Executive Pulse: business numbers for /reports, worked out from live CRM records only.
// Nothing here estimates profit or margin: the CRM holds no cost, commission or payment records for that.
//   Sourcing speed   inquiry received => first buyer quote recorded (quotes table)
//   Conversion       inquiries with an order linked, of all inquiries
//   Revenue source   recorded order value (orders.value_usd) by buyer company
//   Pipeline value   open orders (not Delivered) with a value + latest USD buyer quote on open inquiries with no order
//   Funnel           each step counts inquiries that reached at least that step
//   Demand           inquiries by category, and quoted products and volumes from each inquiry's latest quote

export const TREND_WINDOW_DAYS = 30;
// A trend is shown only when both windows hold at least this many records.
export const MIN_TREND_SAMPLE = 3;
// Below this many inquiries an insight says it is an early reading.
export const SMALL_SAMPLE = 10;

export type Trend = { current: number; previous: number; delta: number };

export function trendOf(current: number | null, currentN: number, previous: number | null, previousN: number, min = MIN_TREND_SAMPLE): Trend | null {
  if (current === null || previous === null || !Number.isFinite(current) || !Number.isFinite(previous)) return null;
  if (currentN < min || previousN < min) return null;
  return { current, previous, delta: current - previous };
}

export function ratio(n: number, d: number): number | null {
  return d > 0 ? n / d : null;
}

export type PulseRow = {
  inquiries: number;
  quoted: number;
  ordered: number;
  delivered: number;
  avg_quote_hours: number | null;
  timed: number;
  speed_cur: number | null;
  speed_cur_n: number;
  speed_prev: number | null;
  speed_prev_n: number;
  conv_cur: number;
  conv_cur_n: number;
  conv_prev: number;
  conv_prev_n: number;
  overdue_unquoted: number;
  lost_unordered: number;
  unlinked_orders: number;
};

const PULSE_SQL = `
WITH f AS (
  SELECT i.id, i.created_at, i.status, i.sla_deadline,
    (SELECT min(q.created_at) FROM quotes q WHERE q.inquiry_id = i.id) AS quoted_at,
    EXISTS (SELECT 1 FROM orders o WHERE o.inquiry_id = i.id) AS ordered,
    EXISTS (SELECT 1 FROM orders o WHERE o.inquiry_id = i.id AND (o.shipment_stage = 'Delivered' OR o.delivered_at IS NOT NULL)) AS delivered
  FROM inquiries i WHERE i.is_test = $1
), g AS (
  SELECT *, extract(epoch FROM quoted_at - created_at) / 3600 AS quote_hours FROM f
)
SELECT
  count(*)::int AS inquiries,
  count(*) FILTER (WHERE quoted_at IS NOT NULL OR status IN ('quoted', 'Marked Up & Ready', 'won') OR ordered)::int AS quoted,
  count(*) FILTER (WHERE ordered)::int AS ordered,
  count(*) FILTER (WHERE delivered)::int AS delivered,
  (avg(quote_hours) FILTER (WHERE quoted_at IS NOT NULL))::float AS avg_quote_hours,
  count(*) FILTER (WHERE quoted_at IS NOT NULL)::int AS timed,
  (avg(quote_hours) FILTER (WHERE quoted_at >= now() - $3::int * interval '1 day'))::float AS speed_cur,
  count(*) FILTER (WHERE quoted_at >= now() - $3::int * interval '1 day')::int AS speed_cur_n,
  (avg(quote_hours) FILTER (WHERE quoted_at >= now() - 2 * $3::int * interval '1 day' AND quoted_at < now() - $3::int * interval '1 day'))::float AS speed_prev,
  count(*) FILTER (WHERE quoted_at >= now() - 2 * $3::int * interval '1 day' AND quoted_at < now() - $3::int * interval '1 day')::int AS speed_prev_n,
  count(*) FILTER (WHERE ordered AND created_at >= now() - $3::int * interval '1 day')::int AS conv_cur,
  count(*) FILTER (WHERE created_at >= now() - $3::int * interval '1 day')::int AS conv_cur_n,
  count(*) FILTER (WHERE ordered AND created_at >= now() - 2 * $3::int * interval '1 day' AND created_at < now() - $3::int * interval '1 day')::int AS conv_prev,
  count(*) FILTER (WHERE created_at >= now() - 2 * $3::int * interval '1 day' AND created_at < now() - $3::int * interval '1 day')::int AS conv_prev_n,
  count(*) FILTER (WHERE status = ANY($2::text[]) AND sla_deadline < now() AND quoted_at IS NULL)::int AS overdue_unquoted,
  count(*) FILTER (WHERE status IN ('lost', 'closed') AND NOT ordered)::int AS lost_unordered,
  (SELECT count(*) FROM orders o WHERE o.is_test = $1 AND o.inquiry_id IS NULL)::int AS unlinked_orders
FROM g`;

export type PipelineRow = {
  orders_value: number;
  open_orders: number;
  orders_no_value: number;
  quotes_value: number;
  open_quotes: number;
  quotes_other_currency: number;
};

const PIPELINE_SQL = `
WITH lq AS (
  SELECT DISTINCT ON (q.inquiry_id) q.inquiry_id, q.currency, q.total
  FROM quotes q JOIN inquiries i ON i.id = q.inquiry_id
  WHERE i.is_test = $1 AND i.status NOT IN ('won', 'lost', 'closed')
    AND NOT EXISTS (SELECT 1 FROM orders o WHERE o.inquiry_id = i.id)
  ORDER BY q.inquiry_id, q.created_at DESC, q.id DESC
), oo AS (
  SELECT value_usd FROM orders WHERE is_test = $1 AND shipment_stage <> 'Delivered' AND delivered_at IS NULL
)
SELECT
  (SELECT COALESCE(sum(value_usd), 0) FROM oo)::float AS orders_value,
  (SELECT count(*) FROM oo)::int AS open_orders,
  (SELECT count(*) FROM oo WHERE value_usd IS NULL)::int AS orders_no_value,
  (SELECT COALESCE(sum(total), 0) FROM lq WHERE currency = 'USD')::float AS quotes_value,
  (SELECT count(*) FROM lq WHERE currency = 'USD')::int AS open_quotes,
  (SELECT count(*) FROM lq WHERE currency <> 'USD')::int AS quotes_other_currency`;

export type CategoryDemand = { category: string; inquiries: number; ordered: number; order_value: number };
export type ProductDemand = { product: string; unit: string; quantity: number; inquiries: number };

const CATEGORY_SQL = `
SELECT COALESCE(NULLIF(btrim(i.category), ''), 'Not specified') AS category,
  count(DISTINCT i.id)::int AS inquiries,
  count(DISTINCT o.inquiry_id)::int AS ordered,
  COALESCE(sum(o.value_usd), 0)::float AS order_value
FROM inquiries i LEFT JOIN orders o ON o.inquiry_id = i.id
WHERE i.is_test = $1
GROUP BY 1 ORDER BY inquiries DESC, order_value DESC, 1 LIMIT 12`;

// Volumes are summed per product and unit; different units are never added together.
const PRODUCT_SQL = `
WITH lq AS (
  SELECT DISTINCT ON (q.inquiry_id) q.inquiry_id, q.line_items
  FROM quotes q JOIN inquiries i ON i.id = q.inquiry_id
  WHERE i.is_test = $1 AND jsonb_typeof(q.line_items) = 'array'
  ORDER BY q.inquiry_id, q.created_at DESC, q.id DESC
)
SELECT min(btrim(li->>'description')) AS product,
  COALESCE(NULLIF(lower(btrim(li->>'unit')), ''), 'units') AS unit,
  sum((li->>'quantity')::numeric)::float AS quantity,
  count(DISTINCT lq.inquiry_id)::int AS inquiries
FROM lq CROSS JOIN LATERAL jsonb_array_elements(lq.line_items) li
WHERE jsonb_typeof(li) = 'object' AND btrim(COALESCE(li->>'description', '')) <> ''
  AND (li->>'quantity') ~ '^[0-9]+([.][0-9]+)?$'
GROUP BY lower(btrim(li->>'description')), 2
ORDER BY inquiries DESC, quantity DESC, 1 LIMIT 8`;

export async function loadPulse(isTest: boolean) {
  const [pulse, pipeline, categories, products] = await Promise.all([
    safeQuery<PulseRow>(PULSE_SQL, [isTest, UNANSWERED_INQUIRY_STATUSES, TREND_WINDOW_DAYS]),
    safeQuery<PipelineRow>(PIPELINE_SQL, [isTest]),
    safeQuery<CategoryDemand>(CATEGORY_SQL, [isTest]),
    safeQuery<ProductDemand>(PRODUCT_SQL, [isTest]),
  ]);
  return {
    pulse: pulse.rows[0] ?? null,
    pipeline: pipeline.rows[0] ?? null,
    categories: categories.rows,
    products: products.rows,
    error: pulse.error ?? pipeline.error,
    demandError: categories.error ?? products.error,
  };
}

export type FunnelStep = { key: string; label: string; count: number; hint: string };

export function funnelSteps(p: Pick<PulseRow, "inquiries" | "quoted" | "ordered" | "delivered">): FunnelStep[] {
  return [
    { key: "inquiries", label: "Total Inquiries", count: p.inquiries, hint: "Every live inquiry received" },
    { key: "quoted", label: "Quotes Sent", count: p.quoted, hint: "A buyer quote was recorded, or the inquiry moved past quoting" },
    { key: "ordered", label: "Orders Placed", count: p.ordered, hint: "An order is linked to the inquiry" },
    { key: "delivered", label: "Successfully Delivered", count: p.delivered, hint: "The linked order reached Delivered" },
  ];
}

const count = (n: number, one: string, many: string) => n + " " + (n === 1 ? one : many);

// One plain-language sentence about the biggest gap in the funnel, or null when the data does not support one.
export function funnelInsight(p: PulseRow): string | null {
  if (p.inquiries <= 0) return null;
  const steps = funnelSteps(p);
  let worst = -1;
  let gap = 0;
  for (let i = 1; i < steps.length; i++) {
    const g = steps[i - 1].count - steps[i].count;
    if (steps[i - 1].count > 0 && g > gap) {
      gap = g;
      worst = i;
    }
  }
  if (worst < 0) return null;
  const from = steps[worst - 1].count;
  const share = Math.round((gap / from) * 100);
  const one = gap === 1;
  let text: string;
  if (worst === 1) {
    text = gap + " of " + count(from, "inquiry", "inquiries") + " (" + share + "%) " + (one ? "has" : "have") + " no buyer quote yet: the biggest gap in the flow.";
    if (p.overdue_unquoted > 0) text += " " + p.overdue_unquoted + (p.overdue_unquoted === 1 ? " is" : " are") + " past the 48 h quote deadline.";
  } else if (worst === 2) {
    text = gap + " of " + count(from, "quoted inquiry", "quoted inquiries") + " (" + share + "%) " + (one ? "has" : "have") + " not become an order yet: the biggest gap in the flow.";
    if (p.lost_unordered > 0) text += " " + p.lost_unordered + (p.lost_unordered === 1 ? " was" : " were") + " marked lost or closed.";
  } else {
    text = gap + " of " + count(from, "order", "orders") + " (" + share + "%) " + (one ? "is" : "are") + " not delivered yet: the biggest gap in the flow.";
  }
  if (p.inquiries < SMALL_SAMPLE) text += " Based on " + count(p.inquiries, "inquiry", "inquiries") + " so far, so read it as an early signal.";
  return text;
}

// The leading category, only when one category clearly leads.
export function demandInsight(rows: CategoryDemand[]): string | null {
  const total = rows.reduce((s, r) => s + r.inquiries, 0);
  if (rows.length < 2 || total <= 0 || rows[0].inquiries === rows[1].inquiries) return null;
  const top = rows[0];
  return top.category + " leads demand with " + top.inquiries + " of " + total + " inquiries (" + Math.round((top.inquiries / total) * 100) + "%).";
}
