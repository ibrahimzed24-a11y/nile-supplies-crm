import type { Metadata } from "next";
import { requireUser } from "@/auth";
import { safeQuery } from "@/lib/db";
import { DataTable, PageHeader, formatCell, type Column } from "@/components/DataTable";
import { ButtonLink, FilterBar } from "@/components/Filters";
import { BUYER_STATUSES, BUYER_STATUS_LABELS, BUYER_TYPES, likePattern, param, type SearchParams } from "@/lib/crm";

export const metadata: Metadata = { title: "Buyers" };

const contactColumns: Column[] = [
  { key: "company_name", label: "Company", render: (row) => <span className="font-medium text-nile-700">{formatCell(row.company_name)}</span> },
  { key: "contact_name", label: "Contact", render: (row) => formatCell(row.contact_name) },
  { key: "email", label: "Email" },
  { key: "phone", label: "Phone" },
  { key: "property_type", label: "Buyer type" },
  { key: "status", label: "Status", render: (row) => BUYER_STATUS_LABELS[String(row.status)] ?? formatCell(row.status) },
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

export default async function BuyersPage({ searchParams }: { searchParams: Promise<SearchParams> }) {
  await requireUser();
  const sp = await searchParams;
  const q = param(sp, "q");
  const statusParam = param(sp, "status", 20);
  const status = BUYER_STATUSES.includes(statusParam) ? statusParam : "";
  const typeParam = param(sp, "type", 80);
  const type = BUYER_TYPES.includes(typeParam) ? typeParam : "";
  const view = param(sp, "view", 20) === "company" ? "company" : "";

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
  const filter = where.length ? "WHERE " + where.join(" AND ") + " " : "";
  const inquiryCount = "(SELECT count(*) FROM inquiries i WHERE i.buyer_id = b.id)";

  const { rows, error } = view
    ? await safeQuery(
        "SELECT min(b.id)::text AS id, min(btrim(b.company_name)) AS company_name, count(*)::int AS contacts, " +
          "string_agg(COALESCE(b.contact_name, '—'), ', ' ORDER BY b.id) AS names, " +
          "string_agg(DISTINCT b.property_type, ', ') AS property_type, string_agg(DISTINCT b.status, ', ') AS status, " +
          `sum(${inquiryCount})::int AS inquiries FROM buyers b ${filter}` +
          "GROUP BY lower(btrim(b.company_name)) ORDER BY min(btrim(b.company_name)) LIMIT 300",
        values,
      )
    : await safeQuery(
        "SELECT b.id, b.company_name, b.contact_name, b.email, b.phone, b.property_type, b.status, " +
          `${inquiryCount}::int AS inquiries FROM buyers b ${filter}ORDER BY b.created_at DESC LIMIT 300`,
        values,
      );

  return (
    <div className="space-y-6">
      <PageHeader
        title="Buyers"
        description="Maldives resorts and their contacts. Each row is one contact; group by company to see accounts."
        actions={<ButtonLink href="/buyers/new">Add buyer</ButtonLink>}
      />
      <FilterBar
        action="/buyers"
        q={q}
        placeholder="Company, contact, email, phone or notes"
        count={error ? undefined : rows.length}
        selects={[
          { name: "status", label: "Status", value: status, options: BUYER_STATUSES.map((s) => ({ value: s, label: BUYER_STATUS_LABELS[s] })) },
          { name: "type", label: "Buyer type", value: type, options: BUYER_TYPES.map((t) => ({ value: t, label: t })) },
          { name: "view", label: "View", value: view, options: [{ value: "company", label: "Group by company" }] },
        ]}
      />
      <DataTable
        columns={view ? companyColumns : contactColumns}
        rows={rows}
        error={error}
        empty="No buyers match these filters."
        rowHref={(row) => `/buyers/${String(row.id)}`}
      />
    </div>
  );
}
