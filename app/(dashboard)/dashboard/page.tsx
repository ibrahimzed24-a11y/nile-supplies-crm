import type { Metadata } from "next";
import { SlaBanner } from "@/components/SlaBanner";
import Link from "next/link";
import { requireUser } from "@/auth";
import { safeQuery } from "@/lib/db";
import { DataTable, DbNotice, PageHeader, formatCell, type Column } from "@/components/DataTable";
import { Badge } from "@/components/Filters";
import {
  CERT_WARNING_DAYS,
  CLOSED_INQUIRY_STATUSES,
  INQUIRY_STATUSES,
  INQUIRY_STATUS_LABELS,
  MIN_SUPPLIERS_PER_CATEGORY,
  PRODUCT_CATEGORIES,
  UNANSWERED_INQUIRY_STATUSES,
  dateOnly,
  daysFromToday,
  hours,
  utc,
} from "@/lib/crm";
import { formatMoney } from "@/lib/quote";

export const metadata: Metadata = { title: "Overview" };

type Stats = {
  suppliers: number;
  buyers: number;
  buyer_companies: number;
  open_inquiries: number;
  sla_breaches: number;
  active_orders: number;
  orders_missing: number;
  open_order_value: string | null;
  quoted_value: string | null;
};

type Response = {
  total: number;
  responded: number;
  within_sla: number;
  median_hours: number | null;
  avg_hours: number | null;
  won: number;
  lost: number;
};

type Breach = { id: string; reference: string | null; buyer: string | null; status: string; sla_deadline: Date };
type Cert = { id: string; supplier_id: string; supplier: string; name: string; expires_on: Date | string };
type OrderIssue = {
  id: string;
  reference: string | null;
  buyer: string | null;
  supplier_id: string | null;
  eta: Date | string | null;
  shipment_stage: string;
};
type Coverage = { category: string; active_suppliers: number; avl: number };

const recentColumns: Column[] = [
  { key: "reference", label: "Reference", render: (row) => formatCell(row.reference ?? `#${String(row.id)}`) },
  { key: "buyer", label: "Buyer" },
  { key: "category", label: "Category" },
  { key: "status", label: "Status", render: (row) => INQUIRY_STATUS_LABELS[String(row.status)] ?? formatCell(row.status) },
  { key: "sla_deadline", label: "SLA deadline", render: (row) => formatCell(row.sla_deadline) },
];

function Kpi({ href, label, value, hint, alert }: { href: string; label: string; value: string; hint?: string; alert?: boolean }) {
  return (
    <Link
      href={href}
      className={`block rounded-xl border bg-white p-5 shadow-sm transition hover:border-nile-700 hover:shadow focus:outline-none focus-visible:ring-2 focus-visible:ring-nile-700 ${
        alert ? "border-red-300" : "border-stone-200"
      }`}
    >
      <p className="text-xs font-semibold uppercase tracking-wide text-stone-500">{label}</p>
      <p className={`mt-2 font-serif text-3xl ${alert ? "text-red-700" : "text-nile-900"}`}>{value}</p>
      {hint ? <p className="mt-1 text-xs text-stone-500">{hint}</p> : null}
    </Link>
  );
}

function AttentionList({ title, empty, children, count }: { title: string; empty: string; children: React.ReactNode; count: number }) {
  return (
    <div className="space-y-2">
      <h3 className="flex items-center gap-2 text-sm font-semibold text-nile-900">
        {title} <Badge tone={count ? "red" : "green"}>{String(count)}</Badge>
      </h3>
      {count ? <ul className="divide-y divide-stone-100 text-sm">{children}</ul> : <p className="text-sm text-stone-500">{empty}</p>}
    </div>
  );
}

export default async function DashboardPage() {
  const user = await requireUser();
  const [stats, recent, pipeline, response, breaches, certs, orderIssues, coverage] = await Promise.all([
    safeQuery<Stats>(
      "SELECT (SELECT count(*) FROM suppliers WHERE status = 'active')::int AS suppliers, " +
        "(SELECT count(*) FROM buyers)::int AS buyers, " +
        "(SELECT count(DISTINCT lower(btrim(company_name))) FROM buyers)::int AS buyer_companies, " +
        "(SELECT count(*) FROM inquiries WHERE status <> ALL($1::text[]))::int AS open_inquiries, " +
        "(SELECT count(*) FROM inquiries i WHERE i.status = ANY($2::text[]) AND i.sla_deadline < now() " +
        "  AND NOT EXISTS (SELECT 1 FROM quotes q WHERE q.inquiry_id = i.id))::int AS sla_breaches, " +
        "(SELECT count(*) FROM orders WHERE shipment_stage <> 'Delivered')::int AS active_orders, " +
        "(SELECT count(*) FROM orders WHERE shipment_stage <> 'Delivered' AND (supplier_id IS NULL OR eta IS NULL))::int AS orders_missing, " +
        "(SELECT sum(value_usd) FROM orders WHERE shipment_stage <> 'Delivered')::text AS open_order_value, " +
        "(SELECT sum(t.total) FROM (SELECT DISTINCT ON (q.inquiry_id) q.total FROM quotes q JOIN inquiries i ON i.id = q.inquiry_id " +
        "  WHERE i.status IN ('quoted', 'Marked Up & Ready') ORDER BY q.inquiry_id, q.created_at DESC) t)::text AS quoted_value",
      [CLOSED_INQUIRY_STATUSES, UNANSWERED_INQUIRY_STATUSES],
    ),
    safeQuery(
      "SELECT i.id, i.reference, b.company_name AS buyer, i.category, i.status, i.sla_deadline " +
        "FROM inquiries i LEFT JOIN buyers b ON b.id = i.buyer_id ORDER BY i.created_at DESC LIMIT 8",
    ),
    safeQuery<{ status: string; n: number }>("SELECT status, count(*)::int AS n FROM inquiries GROUP BY status"),
    // First response = the first quote saved for the inquiry (manual, supplier link or supplier email).
    safeQuery<Response>(
      "WITH f AS (SELECT i.id, i.status, i.created_at, i.sla_deadline, min(q.created_at) AS responded_at " +
        "FROM inquiries i LEFT JOIN quotes q ON q.inquiry_id = i.id GROUP BY i.id) " +
        "SELECT count(*)::int AS total, count(responded_at)::int AS responded, " +
        "count(*) FILTER (WHERE responded_at <= sla_deadline)::int AS within_sla, " +
        "(percentile_cont(0.5) WITHIN GROUP (ORDER BY extract(epoch FROM responded_at - created_at) / 3600))::float AS median_hours, " +
        "(avg(extract(epoch FROM responded_at - created_at) / 3600))::float AS avg_hours, " +
        "count(*) FILTER (WHERE status = 'won')::int AS won, count(*) FILTER (WHERE status = 'lost')::int AS lost FROM f",
    ),
    safeQuery<Breach>(
      "SELECT i.id, i.reference, b.company_name AS buyer, i.status, i.sla_deadline FROM inquiries i " +
        "LEFT JOIN buyers b ON b.id = i.buyer_id WHERE i.status = ANY($1::text[]) AND i.sla_deadline < now() " +
        "AND NOT EXISTS (SELECT 1 FROM quotes q WHERE q.inquiry_id = i.id) ORDER BY i.sla_deadline LIMIT 20",
      [UNANSWERED_INQUIRY_STATUSES],
    ),
    safeQuery<Cert>(
      "SELECT c.id, c.supplier_id, s.company_name AS supplier, c.name, c.expires_on FROM supplier_certifications c " +
        "JOIN suppliers s ON s.id = c.supplier_id WHERE s.status <> 'paused' AND c.expires_on <= current_date + $1::int " +
        "ORDER BY c.expires_on LIMIT 20",
      [CERT_WARNING_DAYS],
    ),
    safeQuery<OrderIssue>(
      "SELECT o.id, o.reference, b.company_name AS buyer, o.supplier_id, o.eta, o.shipment_stage FROM orders o " +
        "LEFT JOIN buyers b ON b.id = o.buyer_id WHERE o.shipment_stage <> 'Delivered' " +
        "AND (o.supplier_id IS NULL OR o.eta IS NULL OR o.eta < current_date) ORDER BY o.created_at LIMIT 20",
    ),
    safeQuery<Coverage>(
      "SELECT c.category, " +
        "(SELECT count(*) FROM suppliers s WHERE s.status = 'active' AND c.category = ANY(s.categories))::int AS active_suppliers, " +
        "(SELECT count(DISTINCT lower(a.email)) FROM suppliers_avl a WHERE a.is_active AND a.category = c.category)::int AS avl " +
        "FROM unnest($1::text[]) AS c(category)",
      [PRODUCT_CATEGORIES],
    ),
  ]);
  const s = stats.rows[0];
  const r = response.rows[0];
  const counts = new Map(pipeline.rows.map((p) => [p.status, p.n]));
  const thin = coverage.rows.filter((c) => c.active_suppliers < MIN_SUPPLIERS_PER_CATEGORY);
  const attentionCount = breaches.rows.length + certs.rows.length + orderIssues.rows.length + thin.length;
  const money = (v: string | null | undefined) => (v === null || v === undefined ? "—" : formatMoney(Number(v)));

  return (
    <div className="space-y-8">
      <PageHeader
        title={"Welcome" + (user.name ? ", " + user.name : "")}
        description="Egypt-to-Maldives sourcing at a glance. Every card opens the matching list."
      />

      {stats.error ? (
        <DbNotice error={stats.error} />
      ) : (
        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
          <Kpi href="/inquiries?status=open" label="Open inquiries" value={String(s?.open_inquiries ?? 0)} />
          <Kpi
            href="/inquiries?sla=breached"
            label="SLA breaches"
            value={String(s?.sla_breaches ?? 0)}
            hint="Past 48 h with no quote sent"
            alert={(s?.sla_breaches ?? 0) > 0}
          />
          <Kpi
            href="/orders?stage=active"
            label="Active orders"
            value={String(s?.active_orders ?? 0)}
            hint={s?.orders_missing ? `${s.orders_missing} missing supplier or ETA` : undefined}
            alert={(s?.orders_missing ?? 0) > 0}
          />
          <Kpi href="/buyers" label="Buyers" value={String(s?.buyers ?? 0)} hint={`${s?.buyer_companies ?? 0} companies`} />
          <Kpi href="/suppliers?status=active" label="Active suppliers" value={String(s?.suppliers ?? 0)} />
        </div>
      )}

      <SlaBanner />
      <section className="space-y-4 rounded-xl border border-red-200 bg-white p-5 shadow-sm" aria-labelledby="attention">
        <h2 id="attention" className="flex items-center gap-2 font-serif text-lg text-nile-900">
          Needs attention <Badge tone={attentionCount ? "red" : "green"}>{String(attentionCount)}</Badge>
        </h2>
        <div className="grid gap-6 lg:grid-cols-2">
          <AttentionList title="SLA breaches" count={breaches.rows.length} empty="No inquiry is past its 48-hour deadline without a quote.">
            {breaches.rows.map((b) => (
              <li key={b.id} className="py-1.5">
                <Link href={`/inquiries/${b.id}`} className="font-medium text-nile-700 hover:underline">
                  {b.reference ?? `#${b.id}`}
                </Link>{" "}
                · {b.buyer ?? "No buyer"} · {INQUIRY_STATUS_LABELS[b.status] ?? b.status} ·{" "}
                <span className="text-red-700">due {utc(b.sla_deadline)}</span>
              </li>
            ))}
          </AttentionList>
          <AttentionList
            title={`Certifications expired or expiring within ${CERT_WARNING_DAYS} days`}
            count={certs.error ? 0 : certs.rows.length}
            empty={certs.error ? "Certifications are not available until migration 006 is run." : "No certification is expiring soon."}
          >
            {certs.rows.map((c) => {
              const days = daysFromToday(c.expires_on) ?? 0;
              return (
                <li key={c.id} className="py-1.5">
                  <Link href={`/suppliers/${c.supplier_id}#certifications`} className="font-medium text-nile-700 hover:underline">
                    {c.supplier}
                  </Link>{" "}
                  · {c.name} ·{" "}
                  <span className={days < 0 ? "text-red-700" : "text-amber-800"}>
                    {days < 0 ? `expired ${dateOnly(c.expires_on)}` : `expires ${dateOnly(c.expires_on)} (${days} days)`}
                  </span>
                </li>
              );
            })}
          </AttentionList>
          <AttentionList title="Orders missing a supplier or ETA, or past ETA" count={orderIssues.rows.length} empty="Every active order has a supplier and a current ETA.">
            {orderIssues.rows.map((o) => {
              const problems = [
                o.supplier_id ? "" : "no supplier",
                o.eta ? ((daysFromToday(o.eta) ?? 0) < 0 ? `past ETA ${dateOnly(o.eta)}` : "") : "no ETA",
              ].filter(Boolean);
              return (
                <li key={o.id} className="py-1.5">
                  <Link href={`/orders/${o.id}`} className="font-medium text-nile-700 hover:underline">
                    {o.reference ?? `#${o.id}`}
                  </Link>{" "}
                  · {o.buyer ?? "No buyer"} · {o.shipment_stage} · <span className="text-red-700">{problems.join(", ")}</span>
                </li>
              );
            })}
          </AttentionList>
          <AttentionList
            title={`Categories with fewer than ${MIN_SUPPLIERS_PER_CATEGORY} active suppliers`}
            count={coverage.error ? 0 : thin.length}
            empty={coverage.error ? "Coverage is not available until migration 006 is run." : "Every category has enough active suppliers."}
          >
            {thin.map((c) => (
              <li key={c.category} className="py-1.5">
                <Link href={`/suppliers?category=${encodeURIComponent(c.category)}`} className="font-medium text-nile-700 hover:underline">
                  {c.category}
                </Link>{" "}
                · <span className="text-red-700">{c.active_suppliers} active</span> of {MIN_SUPPLIERS_PER_CATEGORY} needed ·{" "}
                {c.avl} on the RFQ email list
              </li>
            ))}
          </AttentionList>
        </div>
      </section>

      <div className="grid gap-6 lg:grid-cols-2">
        <section className="space-y-3 rounded-xl border border-stone-200 bg-white p-5 shadow-sm">
          <h2 className="font-serif text-lg text-nile-900">Inquiry pipeline</h2>
          {pipeline.error ? (
            <DbNotice error={pipeline.error} />
          ) : (
            <ul className="grid grid-cols-2 gap-2 sm:grid-cols-4">
              {INQUIRY_STATUSES.map((status) => (
                <li key={status}>
                  <Link
                    href={`/inquiries?status=${encodeURIComponent(status)}`}
                    className="block rounded-lg border border-stone-200 p-3 hover:border-nile-700"
                  >
                    <span className="block text-xs text-stone-500">{INQUIRY_STATUS_LABELS[status]}</span>
                    <span className="font-serif text-xl text-nile-900">{counts.get(status) ?? 0}</span>
                  </Link>
                </li>
              ))}
            </ul>
          )}
          <dl className="grid gap-3 border-t border-stone-100 pt-3 text-sm sm:grid-cols-2">
            <div>
              <dt className="text-xs font-semibold uppercase tracking-wide text-stone-500">Quoted, awaiting buyer (USD)</dt>
              <dd className="mt-0.5 text-stone-800">{money(s?.quoted_value)}</dd>
            </div>
            <div>
              <dt className="text-xs font-semibold uppercase tracking-wide text-stone-500">Open order value (USD)</dt>
              <dd className="mt-0.5 text-stone-800">{money(s?.open_order_value)}</dd>
            </div>
          </dl>
        </section>

        <section className="space-y-3 rounded-xl border border-stone-200 bg-white p-5 shadow-sm">
          <h2 className="font-serif text-lg text-nile-900">Response time</h2>
          {response.error || !r ? (
            <DbNotice error={response.error ?? "No data"} />
          ) : (
            <dl className="grid gap-3 text-sm sm:grid-cols-2">
              <div>
                <dt className="text-xs font-semibold uppercase tracking-wide text-stone-500">Median time to first quote</dt>
                <dd className="mt-0.5 font-serif text-2xl text-nile-900">{hours(r.median_hours)}</dd>
              </div>
              <div>
                <dt className="text-xs font-semibold uppercase tracking-wide text-stone-500">Average time to first quote</dt>
                <dd className="mt-0.5 font-serif text-2xl text-nile-900">{hours(r.avg_hours)}</dd>
              </div>
              <div>
                <dt className="text-xs font-semibold uppercase tracking-wide text-stone-500">Quoted within 48 h</dt>
                <dd className="mt-0.5 text-stone-800">
                  {r.responded ? `${r.within_sla} of ${r.responded} quoted (${Math.round((r.within_sla / r.responded) * 100)}%)` : "No quotes yet"}
                </dd>
              </div>
              <div>
                <dt className="text-xs font-semibold uppercase tracking-wide text-stone-500">Inquiries answered</dt>
                <dd className="mt-0.5 text-stone-800">
                  {r.responded} of {r.total}
                </dd>
              </div>
              <div>
                <dt className="text-xs font-semibold uppercase tracking-wide text-stone-500">Win rate (won / decided)</dt>
                <dd className="mt-0.5 text-stone-800">
                  {r.won + r.lost ? `${Math.round((r.won / (r.won + r.lost)) * 100)}% (${r.won} won, ${r.lost} lost)` : "No decided inquiries yet"}
                </dd>
              </div>
            </dl>
          )}
          <p className="text-xs text-stone-500">Measured from when the inquiry arrived to the first quote saved in the CRM.</p>
        </section>
      </div>

      <section className="space-y-3">
        <div className="flex items-center justify-between">
          <h2 className="font-serif text-lg text-nile-900">Latest inquiries</h2>
          <Link href="/inquiries" className="text-sm text-nile-700 hover:underline">
            All inquiries →
          </Link>
        </div>
        <DataTable
          columns={recentColumns}
          rows={recent.rows}
          error={recent.error}
          empty="No inquiries yet."
          rowHref={(row) => `/inquiries/${String(row.id)}`}
        />
      </section>
    </div>
  );
}
