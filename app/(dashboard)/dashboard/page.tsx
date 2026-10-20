import type { Metadata } from "next";
import Link from "next/link";
import { SlaBanner } from "@/components/SlaBanner";
import { requireUser } from "@/auth";
import { safeQuery } from "@/lib/db";
import { DataTable, PageHeader, formatCell, type Column } from "@/components/DataTable";
import { Badge } from "@/components/Filters";
import { LedgerSection, NOT_ENOUGH_DATA, PulseGrid, ViewRecords, share } from "@/components/PageHierarchy";
import { ALERT_TEXT, loadAttention, loadBuyerPulse, loadInquiryPulse, loadOrderPulse, loadSupplierPulse } from "@/lib/entity-pulse";
import { INQUIRY_STATUS_LABELS, dateOnly, hours } from "@/lib/crm";
import { formatMoney } from "@/lib/quote";

export const metadata: Metadata = { title: "Management Cockpit" };

const recentColumns: Column[] = [
  { key: "reference", label: "Reference", render: (row) => formatCell(row.reference ?? `#${String(row.id)}`) },
  { key: "buyer", label: "Buyer" },
  { key: "category", label: "Category" },
  { key: "status", label: "Status", render: (row) => INQUIRY_STATUS_LABELS[String(row.status)] ?? formatCell(row.status) },
  { key: "sla_deadline", label: "SLA deadline", render: (row) => formatCell(row.sla_deadline) },
];

const attentionColumns: Column[] = [
  { key: "type", label: "Area" },
  { key: "record", label: "Record" },
  { key: "party", label: "Buyer / detail" },
  { key: "issue", label: "Issue", render: (row) => <span className="font-medium text-[#B3261E]">{formatCell(row.issue)}</span> },
  { key: "due", label: "Due / last", render: (row) => dateOnly(row.due) || "—" },
];

type Mini = { title: string; page: string; alert: number | null; alertText: string; alertHref: string; stats: { label: string; value: string | null }[] };

function MiniPulse({ title, page, alert, alertText, alertHref, stats }: Mini) {
  const on = (alert ?? 0) > 0;
  return (
    <article className="flex flex-col rounded-2xl border border-gray-200 bg-white p-4 shadow-sm">
      <div className="flex items-center justify-between gap-2">
        <h3 className="text-base font-semibold text-gray-900">
          <Link href={page} className="hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#1E3A8A]">
            {title}
          </Link>
        </h3>
        <Badge tone={alert === null ? "stone" : on ? "red" : "green"}>{alert === null ? NOT_ENOUGH_DATA : on ? String(alert) + " to act on" : "Clear"}</Badge>
      </div>
      <p className={"mt-2 text-sm " + (on ? "text-[#6B2D0C]" : "text-gray-600")}>{alert === null ? "This alert could not be calculated." : alertText}</p>
      <dl className="mt-3 grid grid-cols-2 gap-3">
        {stats.map((s) => (
          <div key={s.label}>
            <dt className="text-xs font-semibold uppercase tracking-wide text-gray-600">{s.label}</dt>
            <dd className={s.value === null ? "mt-0.5 text-sm font-medium text-gray-500" : "mt-0.5 text-xl font-bold tabular-nums text-gray-950"}>
              {s.value ?? NOT_ENOUGH_DATA}
            </dd>
          </div>
        ))}
      </dl>
      <ViewRecords href={alertHref} label={title + " alert"} className="mt-auto pt-3" />
    </article>
  );
}

export default async function DashboardPage() {
  const user = await requireUser();
  const [inq, ord, buy, sup, attention, recent] = await Promise.all([
    loadInquiryPulse(),
    loadOrderPulse(),
    loadBuyerPulse(),
    loadSupplierPulse(),
    loadAttention(),
    safeQuery(
      "SELECT i.id, i.reference, b.company_name AS buyer, i.category, i.status, i.sla_deadline " +
        "FROM inquiries i LEFT JOIN buyers b ON b.id = i.buyer_id ORDER BY i.created_at DESC LIMIT 8",
    ),
  ]);
  const i = inq.pulse;
  const o = ord.pulse;
  const b = buy.pulse;
  const s = sup.pulse;

  return (
    <div className="space-y-8">
      <PageHeader
        title="Management Cockpit"
        description={"Welcome" + (user.name ? ", " + user.name : "") + ". The live state of sourcing, orders, buyers and suppliers; every number opens its records."}
      />

      <SlaBanner />

      <PulseGrid
        label="Global pulse"
        items={[
          {
            label: "Open inquiries",
            value: i ? String(i.open) : null,
            sub: i ? `${i.first_breached} past the 24h first response · ${i.quote_breached} past the 48 h quote` : "Could not read inquiries",
            href: "/inquiries?status=open&live=1",
            tone: i && i.first_breached + i.quote_breached > 0 ? "alert" : "neutral",
          },
          {
            label: "Active orders",
            value: o ? String(o.active) : null,
            sub: o ? `${o.eta_issues} overdue or missing an ETA` : "Could not read orders",
            href: "/orders?stage=active&live=1",
            tone: o && o.eta_issues > 0 ? "alert" : "neutral",
          },
          {
            label: "Open order value (USD)",
            value: o && o.open_valued > 0 && o.open_value !== null ? "$" + formatMoney(o.open_value) : null,
            sub: o ? `${o.open_valued} of ${o.active} active orders have a value recorded` : "Could not read orders",
            href: "/orders?stage=active&live=1",
          },
          {
            label: "Inquiry → order",
            value: i ? share(i.ordered, i.total) : null,
            sub: i && i.total > 0 ? `${i.ordered} of ${i.total} inquiries became an order` : "No inquiries yet",
            href: "/inquiries?progress=ordered&live=1",
          },
        ]}
      />

      <section aria-labelledby="mini-pulses" className="space-y-3">
        <h2 id="mini-pulses" className="text-lg font-semibold text-gray-900">By area</h2>
        <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
          <MiniPulse
            title="Inquiries"
            page="/inquiries"
            alert={i ? i.first_breached : null}
            alertText={ALERT_TEXT.inquiries(i?.first_breached ?? 0)}
            alertHref="/inquiries?sla=first_response&live=1"
            stats={[
              { label: "First response", value: i && i.responded > 0 ? hours(i.median_first_hours) : null },
              { label: "Time to quote", value: i && i.quoted > 0 ? hours(i.median_quote_hours) : null },
            ]}
          />
          <MiniPulse
            title="Orders"
            page="/orders"
            alert={o ? o.eta_issues : null}
            alertText={ALERT_TEXT.orders(o?.eta_issues ?? 0)}
            alertHref="/orders?issue=eta&live=1"
            stats={[
              { label: "Active", value: o ? String(o.active) : null },
              { label: "On time", value: o ? share(o.on_time, o.delivered_timed) : null },
            ]}
          />
          <MiniPulse
            title="Buyers"
            page="/buyers"
            alert={b ? b.lapsed : null}
            alertText={ALERT_TEXT.buyers(b?.lapsed ?? 0)}
            alertHref="/buyers?activity=lapsed&live=1"
            stats={[
              { label: "Accounts", value: b ? String(b.companies) : null },
              { label: "Repeat rate", value: b ? share(b.repeat, b.ordered) : null },
            ]}
          />
          <MiniPulse
            title="Suppliers"
            page="/suppliers"
            alert={s ? s.certs_expiring : null}
            alertText={ALERT_TEXT.suppliers(s?.certs_expiring ?? 0)}
            alertHref="/suppliers?focus=cert_expiring&live=1"
            stats={[
              { label: "Active", value: s ? String(s.active) : null },
              { label: "Certified", value: s ? share(s.active_certified, s.active) : null },
            ]}
          />
        </div>
      </section>

      <LedgerSection
        title="Needs attention"
        subtitle={
          attention.error
            ? "Could not be loaded."
            : `${attention.rows.length} open ${attention.rows.length === 1 ? "issue" : "issues"} from live records, soonest first. Click a row to open the record.`
        }
      >
        <DataTable
          columns={attentionColumns}
          rows={attention.rows}
          error={attention.error}
          empty="Nothing needs attention: no SLA breach, late order, lapsed customer or expiring certification."
          rowHref={(row) => String(row.href)}
        />
      </LedgerSection>

      <LedgerSection title="Latest inquiries" subtitle="The eight most recent inquiries.">
        <div className="flex justify-end">
          <Link href="/inquiries" className="text-sm font-medium text-[#1E3A8A] hover:underline">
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
      </LedgerSection>
    </div>
  );
}
