import type { Metadata } from "next";
import { requireUser } from "@/auth";
import { safeQuery } from "@/lib/db";
import { DataTable, PageHeader, formatCell, type Column } from "@/components/DataTable";
import { FilterBar } from "@/components/Filters";
import { AlertBar, FlowMap, LedgerSection, PulseGrid, share } from "@/components/PageHierarchy";
import {
  ALERT_TEXT,
  INQUIRY_FIRST_RESPONSE_BREACHED,
  INQUIRY_ORDERED,
  INQUIRY_QUOTED,
  INQUIRY_RESPONDED,
  loadInquiryPulse,
} from "@/lib/entity-pulse";
import {
  CLOSED_INQUIRY_STATUSES,
  INQUIRY_STATUSES,
  INQUIRY_STATUS_LABELS,
  PRODUCT_CATEGORIES,
  UNANSWERED_INQUIRY_STATUSES,
  hours,
  likePattern,
  param,
  utc,
  type SearchParams,
} from "@/lib/crm";

export const metadata: Metadata = { title: "Inquiries" };

const columns: Column[] = [
  { key: "reference", label: "Reference", render: (row) => <span className="font-medium text-nile-700">{formatCell(row.reference ?? `#${String(row.id)}`)}</span> },
  { key: "buyer", label: "Buyer" },
  { key: "category", label: "Category" },
  { key: "status", label: "Status", render: (row) => INQUIRY_STATUS_LABELS[String(row.status)] ?? formatCell(row.status) },
  {
    key: "sla_deadline",
    label: "SLA deadline",
    render: (row) => {
      const deadline = row.sla_deadline;
      if (!(deadline instanceof Date)) return formatCell(deadline);
      const overdue = deadline.getTime() < Date.now() && !CLOSED_INQUIRY_STATUSES.includes(String(row.status)) && !row.quoted;
      return <span className={overdue ? "font-medium text-red-700" : undefined}>{utc(deadline) + (overdue ? " · overdue" : "")}</span>;
    },
  },
  { key: "created_at", label: "Received" },
];

const PROGRESS: Record<string, { label: string; where: string }> = {
  responded: { label: "First response recorded", where: INQUIRY_RESPONDED },
  quoted: { label: "Buyer quote recorded", where: INQUIRY_QUOTED },
  ordered: { label: "Became an order", where: INQUIRY_ORDERED },
};

const FLOW = ["new", "awaiting_supplier_pricing", "quoting", "quoted", "Marked Up & Ready", "won"];

export default async function InquiriesPage({ searchParams }: { searchParams: Promise<SearchParams> }) {
  await requireUser();
  const sp = await searchParams;
  const q = param(sp, "q");
  const statusParam = param(sp, "status", 40);
  const status = statusParam === "open" || INQUIRY_STATUSES.includes(statusParam) ? statusParam : "";
  const categoryParam = param(sp, "category", 60);
  const category = PRODUCT_CATEGORIES.includes(categoryParam) || categoryParam === "Multiple Categories" ? categoryParam : "";
  const slaParam = param(sp, "sla", 20);
  const sla = slaParam === "breached" || slaParam === "first_response" ? slaParam : "";
  const progressParam = param(sp, "progress", 20);
  const progress = PROGRESS[progressParam] ? progressParam : "";
  const live = param(sp, "live", 2) === "1" ? "1" : "";

  const where: string[] = [];
  const values: unknown[] = [];
  if (q) {
    values.push(likePattern(q));
    const n = values.length;
    where.push(`(i.reference ILIKE $${n} OR b.company_name ILIKE $${n} OR b.contact_name ILIKE $${n} OR b.email ILIKE $${n} OR i.category ILIKE $${n} OR i.details ILIKE $${n})`);
  }
  if (status === "open") {
    values.push(CLOSED_INQUIRY_STATUSES);
    where.push(`i.status <> ALL($${values.length}::text[])`);
  } else if (status) {
    values.push(status);
    where.push(`i.status = $${values.length}`);
  }
  if (category) {
    values.push(category);
    where.push(`i.category = $${values.length}`);
  }
  if (sla === "breached") {
    values.push(UNANSWERED_INQUIRY_STATUSES);
    where.push(`i.status = ANY($${values.length}::text[]) AND i.sla_deadline < now() AND NOT EXISTS (SELECT 1 FROM quotes q WHERE q.inquiry_id = i.id)`);
  } else if (sla === "first_response") {
    where.push(INQUIRY_FIRST_RESPONSE_BREACHED);
  }
  if (progress) where.push(PROGRESS[progress].where);
  if (live) where.push("NOT i.is_test");

  const [{ rows, error }, pulse] = await Promise.all([
    safeQuery(
      "SELECT i.id, i.reference, b.company_name AS buyer, i.category, i.status, i.sla_deadline, i.created_at, " +
        "EXISTS (SELECT 1 FROM quotes q WHERE q.inquiry_id = i.id) AS quoted " +
        "FROM inquiries i LEFT JOIN buyers b ON b.id = i.buyer_id " +
        (where.length ? "WHERE " + where.join(" AND ") + " " : "") +
        "ORDER BY i.created_at DESC LIMIT 200",
      values,
    ),
    loadInquiryPulse(),
  ]);
  const p = pulse.pulse;

  return (
    <div className="space-y-6">
      <PageHeader title="Inquiries" description="Buyer requests, their 24-hour first response and 48-hour quote deadlines." />
      <AlertBar
        count={p ? p.first_breached : null}
        text={ALERT_TEXT.inquiries(p?.first_breached ?? 0)}
        href="/inquiries?sla=first_response&live=1"
        error={pulse.error}
      />
      <PulseGrid
        label="Inquiry pulse"
        items={[
          {
            label: "Open inquiries",
            value: p ? String(p.open) : null,
            sub: p ? `${p.quote_breached} past the 48 h quote SLA with no quote` : "Could not read inquiries",
            href: "/inquiries?status=open&live=1",
            tone: p && p.quote_breached > 0 ? "alert" : "neutral",
          },
          {
            label: "Median first response",
            value: p && p.responded > 0 ? hours(p.median_first_hours) : null,
            sub: p && p.responded > 0 ? `${p.responded_in_24} of ${p.responded} answered within 24 h` : "No first response has been recorded yet",
            href: "/inquiries?progress=responded&live=1",
          },
          {
            label: "Median time to quote",
            value: p && p.quoted > 0 ? hours(p.median_quote_hours) : null,
            sub: p && p.quoted > 0 ? `${p.quoted_in_48} of ${p.quoted} quoted within 48 h` : "No buyer quote has been recorded yet",
            href: "/inquiries?progress=quoted&live=1",
          },
          {
            label: "Inquiry → order",
            value: p ? share(p.ordered, p.total) : null,
            sub: p && p.total > 0 ? `${p.ordered} of ${p.total} inquiries became an order` : "No inquiries yet",
            href: "/inquiries?progress=ordered&live=1",
          },
        ]}
      />
      <FlowMap
        id="inquiry-flow"
        title="Flow"
        subtitle="Where every live inquiry stands now. Click a stage to open its inquiries."
        error={pulse.stagesError}
        steps={FLOW.map((s) => ({
          label: INQUIRY_STATUS_LABELS[s],
          count: pulse.stages.get(s) ?? 0,
          href: `/inquiries?status=${encodeURIComponent(s)}&live=1`,
          tone: s === "won" ? "done" : s === "new" ? "alert" : undefined,
        }))}
        exits={["lost", "closed"].map((s) => ({
          label: INQUIRY_STATUS_LABELS[s],
          count: pulse.stages.get(s) ?? 0,
          href: `/inquiries?status=${s}&live=1`,
        }))}
      />
      <LedgerSection subtitle="Search and filter every inquiry. Click a row to open it.">
        <FilterBar
          action="/inquiries"
          q={q}
          placeholder="Reference, buyer, contact, email or details"
          count={error ? undefined : rows.length}
          selects={[
            {
              name: "status",
              label: "Status",
              value: status,
              options: [{ value: "open", label: "All open" }, ...INQUIRY_STATUSES.map((s) => ({ value: s, label: INQUIRY_STATUS_LABELS[s] }))],
            },
            {
              name: "category",
              label: "Category",
              value: category,
              options: [...PRODUCT_CATEGORIES, "Multiple Categories"].map((c) => ({ value: c, label: c })),
            },
            {
              name: "sla",
              label: "SLA",
              value: sla,
              options: [
                { value: "first_response", label: "Past 24 h, no first response" },
                { value: "breached", label: "Past 48 h, no quote" },
              ],
            },
            { name: "progress", label: "Progress", value: progress, options: Object.entries(PROGRESS).map(([value, o]) => ({ value, label: o.label })) },
            { name: "live", label: "Records", value: live, options: [{ value: "1", label: "Live only (no test records)" }] },
          ]}
        />
        <DataTable
          columns={columns}
          rows={rows}
          error={error}
          empty="No inquiries match these filters."
          rowHref={(row) => `/inquiries/${String(row.id)}`}
        />
      </LedgerSection>
    </div>
  );
}
