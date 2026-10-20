import type { Metadata } from "next";
import Link from "next/link";
import { requireUser } from "@/auth";
import { safeQuery } from "@/lib/db";
import { DataTable, PageHeader, formatCell, type Column } from "@/components/DataTable";
import { Badge, ButtonLink, FilterBar } from "@/components/Filters";
import {
  MIN_SUPPLIERS_PER_CATEGORY,
  PRODUCT_CATEGORIES,
  SUPPLIER_STATUSES,
  SUPPLIER_STATUS_LABELS,
  dateOnly,
  daysFromToday,
  leadTimeLabel,
  likePattern,
  param,
  type SearchParams,
} from "@/lib/crm";

export const metadata: Metadata = { title: "Suppliers" };

const columns: Column[] = [
  { key: "company_name", label: "Supplier", render: (row) => <span className="font-medium text-nile-700">{formatCell(row.company_name)}</span> },
  { key: "categories", label: "Categories", render: (row) => (Array.isArray(row.categories) ? row.categories.join(", ") : formatCell(row.category)) },
  { key: "contact", label: "Contact", render: (row) => [row.contact_name, row.email, row.phone].filter(Boolean).join(" · ") || "—" },
  { key: "governorate", label: "Governorate" },
  {
    key: "certs",
    label: "Certifications",
    render: (row) => {
      const count = Number(row.cert_count ?? 0);
      if (!count) return <span className="text-stone-500">None recorded</span>;
      const expired = Number(row.cert_expired ?? 0);
      const days = daysFromToday(row.next_expiry);
      return (
        <span className={expired || (days !== null && days <= 60) ? "text-red-700" : undefined}>
          {count} · {expired ? `${expired} expired` : `next expiry ${dateOnly(row.next_expiry)}`}
        </span>
      );
    },
  },
  { key: "lead", label: "Lead time", render: (row) => leadTimeLabel(row.lead_time_min_days as number | null, row.lead_time_max_days as number | null) || "—" },
  { key: "status", label: "Status", render: (row) => SUPPLIER_STATUS_LABELS[String(row.status)] ?? formatCell(row.status) },
];

export default async function SuppliersPage({ searchParams }: { searchParams: Promise<SearchParams> }) {
  await requireUser();
  const sp = await searchParams;
  const q = param(sp, "q");
  const statusParam = param(sp, "status", 20);
  const status = SUPPLIER_STATUSES.includes(statusParam) ? statusParam : "";
  const categoryParam = param(sp, "category", 80);
  const category = PRODUCT_CATEGORIES.includes(categoryParam) ? categoryParam : "";

  const where: string[] = [];
  const values: unknown[] = [];
  if (q) {
    values.push(likePattern(q));
    const n = values.length;
    where.push(`(s.company_name ILIKE $${n} OR s.contact_name ILIKE $${n} OR s.email ILIKE $${n} OR s.governorate ILIKE $${n} OR s.notes ILIKE $${n})`);
  }
  if (status) {
    values.push(status);
    where.push(`s.status = $${values.length}`);
  }
  if (category) {
    values.push(category);
    where.push(`$${values.length} = ANY(s.categories)`);
  }

  const [list, coverage] = await Promise.all([
    safeQuery(
      "SELECT s.id, s.company_name, s.contact_name, s.email, s.phone, s.category, s.categories, s.governorate, s.status, " +
        "s.lead_time_min_days, s.lead_time_max_days, c.cert_count, c.cert_expired, c.next_expiry FROM suppliers s " +
        "LEFT JOIN LATERAL (SELECT count(*)::int AS cert_count, count(*) FILTER (WHERE expires_on < current_date)::int AS cert_expired, " +
        "min(expires_on) FILTER (WHERE expires_on >= current_date) AS next_expiry FROM supplier_certifications x WHERE x.supplier_id = s.id) c ON true " +
        (where.length ? "WHERE " + where.join(" AND ") + " " : "") +
        "ORDER BY s.company_name LIMIT 300",
      values,
    ),
    safeQuery<{ category: string; active: number; total: number }>(
      "SELECT c.category, (SELECT count(*) FROM suppliers s WHERE s.status = 'active' AND c.category = ANY(s.categories))::int AS active, " +
        "(SELECT count(*) FROM suppliers s WHERE c.category = ANY(s.categories))::int AS total FROM unnest($1::text[]) AS c(category)",
      [PRODUCT_CATEGORIES],
    ),
  ]);

  return (
    <div className="space-y-6">
      <PageHeader
        title="Suppliers"
        description="Egyptian producers, their categories, certifications and lead times."
        actions={<ButtonLink href="/suppliers/new">Add supplier</ButtonLink>}
      />
      {coverage.error ? null : (
        <section aria-label="Category coverage" className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          {coverage.rows.map((c) => {
            const thin = c.active < MIN_SUPPLIERS_PER_CATEGORY;
            return (
              <Link
                key={c.category}
                href={`/suppliers?category=${encodeURIComponent(c.category)}`}
                className={`block rounded-xl border bg-white p-4 shadow-sm hover:border-nile-700 ${thin ? "border-red-300" : "border-stone-200"}`}
              >
                <p className="text-xs font-semibold uppercase tracking-wide text-stone-500">{c.category}</p>
                <p className="mt-1 flex items-center gap-2 font-serif text-2xl text-nile-900">
                  {c.active}
                  <Badge tone={thin ? "red" : "green"}>{thin ? `Below ${MIN_SUPPLIERS_PER_CATEGORY} active` : "Covered"}</Badge>
                </p>
                <p className="mt-1 text-xs text-stone-500">{`${c.total} on file, ${c.active} active`}</p>
              </Link>
            );
          })}
        </section>
      )}
      <FilterBar
        action="/suppliers"
        q={q}
        placeholder="Supplier, contact, email, governorate or notes"
        count={list.error ? undefined : list.rows.length}
        selects={[
          { name: "status", label: "Status", value: status, options: SUPPLIER_STATUSES.map((s) => ({ value: s, label: SUPPLIER_STATUS_LABELS[s] })) },
          { name: "category", label: "Category", value: category, options: PRODUCT_CATEGORIES.map((c) => ({ value: c, label: c })) },
        ]}
      />
      <DataTable columns={columns} rows={list.rows} error={list.error} empty="No suppliers match these filters." rowHref={(row) => `/suppliers/${String(row.id)}`} />
    </div>
  );
}
