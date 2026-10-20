import type { Metadata } from "next";
import { requireUser } from "@/auth";
import { safeQuery } from "@/lib/db";
import { DataTable, PageHeader, formatCell, type Column } from "@/components/DataTable";
import { FilterBar } from "@/components/Filters";
import {
  CLOSED_INQUIRY_STATUSES,
  INQUIRY_STATUSES,
  INQUIRY_STATUS_LABELS,
  PRODUCT_CATEGORIES,
  UNANSWERED_INQUIRY_STATUSES,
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

export default async function InquiriesPage({ searchParams }: { searchParams: Promise<SearchParams> }) {
  await requireUser();
  const sp = await searchParams;
  const q = param(sp, "q");
  const statusParam = param(sp, "status", 40);
  const status = statusParam === "open" || INQUIRY_STATUSES.includes(statusParam) ? statusParam : "";
  const categoryParam = param(sp, "category", 60);
  const category = PRODUCT_CATEGORIES.includes(categoryParam) || categoryParam === "Multiple Categories" ? categoryParam : "";
  const sla = param(sp, "sla", 20) === "breached" ? "breached" : "";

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
  if (sla) {
    values.push(UNANSWERED_INQUIRY_STATUSES);
    where.push(`i.status = ANY($${values.length}::text[]) AND i.sla_deadline < now() AND NOT EXISTS (SELECT 1 FROM quotes q WHERE q.inquiry_id = i.id)`);
  }

  const { rows, error } = await safeQuery(
    "SELECT i.id, i.reference, b.company_name AS buyer, i.category, i.status, i.sla_deadline, i.created_at, " +
      "EXISTS (SELECT 1 FROM quotes q WHERE q.inquiry_id = i.id) AS quoted " +
      "FROM inquiries i LEFT JOIN buyers b ON b.id = i.buyer_id " +
      (where.length ? "WHERE " + where.join(" AND ") + " " : "") +
      "ORDER BY i.created_at DESC LIMIT 200",
    values,
  );

  return (
    <div className="space-y-6">
      <PageHeader title="Inquiries" description="Buyer requests and their 48-hour response deadline. Click a row to open it." />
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
          { name: "sla", label: "SLA", value: sla, options: [{ value: "breached", label: "Past 48 h, no quote" }] },
        ]}
      />
      <DataTable
        columns={columns}
        rows={rows}
        error={error}
        empty="No inquiries match these filters."
        rowHref={(row) => `/inquiries/${String(row.id)}`}
      />
    </div>
  );
}
