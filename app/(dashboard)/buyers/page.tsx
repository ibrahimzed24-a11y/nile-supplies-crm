import type { Metadata } from "next";
import { requireUser } from "@/auth";
import { safeQuery } from "@/lib/db";
import { DataTable, PageHeader, formatCell, type Column } from "@/components/DataTable";
import { ButtonLink, FilterBar } from "@/components/Filters";
import { OUTREACH_STATUSES } from "@/components/BuyerForm";
import { AlertBar, FlowMap, LedgerSection, PulseGrid, share } from "@/components/PageHierarchy";
import { ALERT_TEXT, BUYER_LAPSED, BUYER_OPEN_INQUIRY, BUYER_ORDERED, BUYER_OUTREACH, BUYER_REPEAT, LAPSED_DAYS, loadBuyerPulse } from "@/lib/entity-pulse";
import { BUYER_STATUSES, BUYER_STATUS_LABELS, BUYER_TYPES, dateOnly, likePattern, param, type SearchParams } from "@/lib/crm";

export const metadata: Metadata = { title: "Buyers" };

const contactColumns: Column[] = [
  { key: "company_name", label: "Company", render: (row) => <span className="font-medium text-nile-700">{formatCell(row.company_name)}</span> },
  { key: "contact_name", label: "Contact", render: (row) => formatCell(row.contact_name) },
  { key: "email", label: "Email" },
  { key: "phone", label: "Phone" },
  { key: "property_type", label: "Buyer type" },
  { key: "status", label: "Status", render: (row) => BUYER_STATUS_LABELS[String(row.status)] ?? formatCell(row.status) },
  { key: "outreach_status", label: "Outreach" },
  { key: "last_contact_date", label: "Last contact", render: (row) => dateOnly(row.last_contact_date) || "—" },
  { key: "inquiries", label: "Inquiries" },
];

const companyColumns: Column[] = [
  { key: "company_name", label: "Company", render: (row) => <span className="font-medium text-nile-700">{formatCell(row.company_name)}</span> },
  { key: "contacts", label: "Contacts" },
  { key: "names", label: "Contact names" },
  { key: "property_type", label: "Buyer type" },
  { key: "status", label: "Status", render: (row) => BUYER_STATUS_LABELS[String(row.status)] ?? formatCell(row.status) },
  { key: "inquiries", label: "Inquiries" },
];

const ACTIVITY: Record<string, { label: string; where: string }> = {
  lapsed: { label: `No order in ${LAPSED_DAYS} days`, where: BUYER_LAPSED },
  ordered: { label: "Has placed an order", where: BUYER_ORDERED },
  repeat: { label: "Two or more orders", where: BUYER_REPEAT },
  open_inquiry: { label: "Has an open inquiry", where: BUYER_OPEN_INQUIRY },
  outreach: { label: "Outreach started", where: BUYER_OUTREACH },
};

const FLOW = ["prospect", "contacted", "qualified", "active"];

export default async function BuyersPage({ searchParams }: { searchParams: Promise<SearchParams> }) {
  await requireUser();
  const sp = await searchParams;
  const q = param(sp, "q");
  const statusParam = param(sp, "status", 20);
  const status = BUYER_STATUSES.includes(statusParam) ? statusParam : "";
  const typeParam = param(sp, "type", 80);
  const type = BUYER_TYPES.includes(typeParam) ? typeParam : "";
  const view = param(sp, "view", 20) === "company" ? "company" : "";
  const outreachParam = param(sp, "outreach", 60);
  const outreach = outreachParam === "none" || OUTREACH_STATUSES.includes(outreachParam) ? outreachParam : "";
  const activityParam = param(sp, "activity", 20);
  const activity = ACTIVITY[activityParam] ? activityParam : "";
  const live = param(sp, "live", 2) === "1" ? "1" : "";
  const countryRows = await safeQuery<{ country: string }>("SELECT DISTINCT country FROM buyers WHERE country IS NOT NULL AND btrim(country) <> '' ORDER BY country LIMIT 100");
  const countries = countryRows.rows.map((r) => r.country);
  const countryParam = param(sp, "country", 80);
  const country = countries.includes(countryParam) ? countryParam : "";

  const where: string[] = [];
  const values: unknown[] = [];
  if (q) {
    values.push(likePattern(q));
    const n = values.length;
    where.push(`(b.company_name ILIKE $${n} OR b.contact_name ILIKE $${n} OR b.email ILIKE $${n} OR b.phone ILIKE $${n} OR b.notes ILIKE $${n})`);
  }
  if (status) {
    values.push(status);
    where.push(`b.status = $${values.length}`);
  }
  if (type) {
    values.push(type);
    where.push(`b.property_type = $${values.length}`);
  }
  if (country) {
    values.push(country);
    where.push(`b.country = $${values.length}`);
  }
  if (outreach === "none") {
    where.push("b.outreach_status IS NULL");
  } else if (outreach) {
    values.push(outreach);
    where.push(`b.outreach_status = $${values.length}`);
  }
  if (activity) where.push(ACTIVITY[activity].where);
  if (live) where.push("NOT b.is_test");
  const filter = where.length ? "WHERE " + where.join(" AND ") + " " : "";
  const inquiryCount = "(SELECT count(*) FROM inquiries i WHERE i.buyer_id = b.id)";

  const [{ rows, error }, pulse] = await Promise.all([
    view
      ? safeQuery(
          "SELECT min(b.id)::text AS id, min(btrim(b.company_name)) AS company_name, count(*)::int AS contacts, " +
            "string_agg(COALESCE(b.contact_name, '—'), ', ' ORDER BY b.id) AS names, " +
            "string_agg(DISTINCT b.property_type, ', ') AS property_type, string_agg(DISTINCT b.status, ', ') AS status, " +
            `sum(${inquiryCount})::int AS inquiries FROM buyers b ${filter}` +
            "GROUP BY lower(btrim(b.company_name)) ORDER BY min(btrim(b.company_name)) LIMIT 300",
          values,
        )
      : safeQuery(
          "SELECT b.id, b.company_name, b.contact_name, b.email, b.phone, b.property_type, b.status, b.outreach_status, b.last_contact_date, " +
            `${inquiryCount}::int AS inquiries FROM buyers b ${filter}ORDER BY b.created_at DESC LIMIT 300`,
          values,
        ),
    loadBuyerPulse(),
  ]);
  const p = pulse.pulse;

  return (
    <div className="space-y-6">
      <PageHeader
        title="Buyers"
        description="Importers, resorts and their contacts across all markets. Each row is one contact; group by company to see accounts."
        actions={<ButtonLink href="/buyers/new">Add buyer</ButtonLink>}
      />
      <AlertBar count={p ? p.lapsed : null} text={ALERT_TEXT.buyers(p?.lapsed ?? 0)} href="/buyers?activity=lapsed&live=1" error={pulse.error} />
      <PulseGrid
        label="Buyer pulse"
        items={[
          {
            label: "Buyer accounts",
            value: p ? String(p.companies) : null,
            sub: p ? `${p.contacts} contacts on file` : "Could not read buyers",
            href: "/buyers?view=company&live=1",
          },
          {
            label: "Buyers with orders",
            value: p && p.contacts > 0 ? String(p.ordered) : null,
            sub: p && p.contacts > 0 ? `${share(p.ordered, p.contacts)} of contacts have placed an order` : "No buyers yet",
            href: "/buyers?activity=ordered&live=1",
          },
          {
            label: "Repeat-order rate",
            value: p ? share(p.repeat, p.ordered) : null,
            sub: p && p.ordered > 0 ? `${p.repeat} of ${p.ordered} ordering buyers ordered again` : "Needs at least one buyer with an order",
            href: "/buyers?activity=repeat&live=1",
          },
          {
            label: "Buyers with open inquiries",
            value: p ? String(p.open_inquiry) : null,
            sub: p ? `${p.outreach} contacts have outreach started` : "Could not read buyers",
            href: "/buyers?activity=open_inquiry&live=1",
          },
        ]}
      />
      <FlowMap
        id="buyer-flow"
        title="Flow"
        subtitle="Live buyer contacts at each lifecycle stage. Click a stage to open its buyers."
        error={pulse.stagesError}
        steps={FLOW.map((s) => ({
          label: BUYER_STATUS_LABELS[s],
          count: pulse.stages.get(s) ?? 0,
          href: `/buyers?status=${s}&live=1`,
          tone: s === "active" ? "done" : undefined,
        }))}
        exits={["dormant", "lost"].map((s) => ({ label: BUYER_STATUS_LABELS[s], count: pulse.stages.get(s) ?? 0, href: `/buyers?status=${s}&live=1` }))}
      />
      <LedgerSection subtitle="Search and filter every buyer contact. Click a row to open it.">
        <FilterBar
          action="/buyers"
          q={q}
          placeholder="Company, contact, email, phone or notes"
          count={error ? undefined : rows.length}
          selects={[
            { name: "status", label: "Status", value: status, options: BUYER_STATUSES.map((s) => ({ value: s, label: BUYER_STATUS_LABELS[s] })) },
            { name: "type", label: "Buyer type", value: type, options: BUYER_TYPES.map((t) => ({ value: t, label: t })) },
            { name: "country", label: "Country", value: country, options: countries.map((c) => ({ value: c, label: c })) },
            {
              name: "outreach",
              label: "Outreach",
              value: outreach,
              options: [{ value: "none", label: "Not started" }, ...OUTREACH_STATUSES.map((s) => ({ value: s, label: s }))],
            },
            { name: "activity", label: "Activity", value: activity, options: Object.entries(ACTIVITY).map(([value, o]) => ({ value, label: o.label })) },
            { name: "view", label: "View", value: view, options: [{ value: "company", label: "Group by company" }] },
            { name: "live", label: "Records", value: live, options: [{ value: "1", label: "Live only (no test records)" }] },
          ]}
        />
        <DataTable
          columns={view ? companyColumns : contactColumns}
          rows={rows}
          error={error}
          empty="No buyers match these filters."
          rowHref={(row) => `/buyers/${String(row.id)}`}
        />
      </LedgerSection>
    </div>
  );
}
