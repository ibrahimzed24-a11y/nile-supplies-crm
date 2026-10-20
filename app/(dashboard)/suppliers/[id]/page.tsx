import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { requireUser } from "@/auth";
import { safeQuery } from "@/lib/db";
import { DataTable, PageHeader, formatCell, type Column } from "@/components/DataTable";
import { FormError } from "@/components/BuyerForm";
import { Badge } from "@/components/Filters";
import { SUPPLIER_ERRORS, SupplierForm, type SupplierValues } from "@/components/SupplierForm";
import {
  CERTIFICATION_SUGGESTIONS,
  CERT_WARNING_DAYS,
  ID,
  SUPPLIER_STATUS_LABELS,
  dateOnly,
  daysFromToday,
  hours,
  leadTimeLabel,
  param,
  utc,
  type SearchParams,
} from "@/lib/crm";
import { addCertification, saveSupplier } from "../actions";

export const metadata: Metadata = { title: "Supplier" };

type Supplier = SupplierValues & { id: string; category: string | null; certifications: string[] | null; created_at: Date };
type Score = {
  links_sent: number;
  links_answered: number;
  link_median_hours: number | null;
  email_quotes: number;
  orders: number;
  delivered: number;
  on_time: number;
  with_eta: number;
};

const input = "w-full rounded-md border border-stone-300 bg-white px-2 py-1.5 text-sm";
const label = "mb-1 block text-xs font-semibold uppercase tracking-wide text-stone-500";

const certColumns: Column[] = [
  { key: "name", label: "Certification" },
  { key: "certificate_number", label: "Number" },
  { key: "issued_by", label: "Issued by" },
  { key: "issued_on", label: "Issued", render: (row) => dateOnly(row.issued_on) || "—" },
  {
    key: "expires_on",
    label: "Expires",
    render: (row) => {
      const d = daysFromToday(row.expires_on) ?? 0;
      return (
        <span className="flex items-center gap-2">
          {dateOnly(row.expires_on)}
          {d < 0 ? <Badge tone="red">Expired</Badge> : d <= CERT_WARNING_DAYS ? <Badge tone="amber">{`${d} days left`}</Badge> : <Badge tone="green">Valid</Badge>}
        </span>
      );
    },
  },
];
const orderColumns: Column[] = [
  { key: "reference", label: "Order", render: (row) => <span className="font-medium text-nile-700">{formatCell(row.reference ?? `#${String(row.id)}`)}</span> },
  { key: "buyer", label: "Buyer" },
  { key: "shipment_stage", label: "Stage" },
  { key: "eta", label: "ETA", render: (row) => dateOnly(row.eta) || "—" },
  { key: "delivered_at", label: "Delivered" },
];

function Field({ label: name, children }: { label: string; children: React.ReactNode }) {
  return (
    <div>
      <dt className="text-xs font-semibold uppercase tracking-wide text-stone-500">{name}</dt>
      <dd className="mt-0.5 break-words text-sm text-stone-800">{children || "—"}</dd>
    </div>
  );
}

export default async function SupplierPage({ params, searchParams }: { params: Promise<{ id: string }>; searchParams: Promise<SearchParams> }) {
  await requireUser();
  const { id } = await params;
  if (!ID.test(id)) notFound();
  const sp = await searchParams;

  const [result, certs, score, avl, orders] = await Promise.all([
    safeQuery<Supplier>("SELECT * FROM suppliers WHERE id = $1", [id]),
    safeQuery("SELECT * FROM supplier_certifications WHERE supplier_id = $1 ORDER BY expires_on", [id]),
    // Scorecard: computed only from what the CRM recorded; nothing is estimated.
    safeQuery<Score>(
      "SELECT (SELECT count(*) FROM supplier_quote_links l WHERE l.supplier_id = $1)::int AS links_sent, " +
        "(SELECT count(*) FROM supplier_quote_links l WHERE l.supplier_id = $1 AND l.used_at IS NOT NULL)::int AS links_answered, " +
        "(SELECT percentile_cont(0.5) WITHIN GROUP (ORDER BY extract(epoch FROM l.used_at - l.created_at) / 3600) " +
        "  FROM supplier_quote_links l WHERE l.supplier_id = $1 AND l.used_at IS NOT NULL)::float AS link_median_hours, " +
        "(SELECT count(*) FROM quotes q WHERE q.supplier_id = $1)::int AS email_quotes, " +
        "(SELECT count(*) FROM orders o WHERE o.supplier_id = $1)::int AS orders, " +
        "(SELECT count(*) FROM orders o WHERE o.supplier_id = $1 AND o.delivered_at IS NOT NULL)::int AS delivered, " +
        "(SELECT count(*) FROM orders o WHERE o.supplier_id = $1 AND o.delivered_at IS NOT NULL AND o.eta IS NOT NULL AND o.delivered_at::date <= o.eta)::int AS on_time, " +
        "(SELECT count(*) FROM orders o WHERE o.supplier_id = $1 AND o.delivered_at IS NOT NULL AND o.eta IS NOT NULL)::int AS with_eta",
      [id],
    ),
    safeQuery("SELECT a.category, a.email, a.is_active FROM suppliers_avl a, suppliers s WHERE s.id = $1 AND (a.supplier_id = s.id OR (s.email IS NOT NULL AND lower(a.email) = lower(s.email))) ORDER BY a.category", [id]),
    safeQuery(
      "SELECT o.id, o.reference, b.company_name AS buyer, o.shipment_stage, o.eta, o.delivered_at FROM orders o " +
        "LEFT JOIN buyers b ON b.id = o.buyer_id WHERE o.supplier_id = $1 ORDER BY o.created_at DESC LIMIT 20",
      [id],
    ),
  ]);
  if (result.error) return <p className="text-sm text-red-700">{result.error}</p>;
  const s = result.rows[0];
  if (!s) notFound();
  const sc = score.rows[0];
  const error = param(sp, "error", 20);
  const categories = s.categories?.length ? s.categories : s.category ? [s.category] : [];

  return (
    <div className="space-y-6">
      <Link href="/suppliers" className="text-sm text-nile-700 hover:underline">
        ← Suppliers
      </Link>
      <PageHeader title={s.company_name ?? "Supplier"} description={categories.join(" · ") || "Supplier"} />
      {param(sp, "saved", 2) ? <p className="rounded-md border border-green-200 bg-green-50 px-3 py-2 text-sm text-green-800">Saved.</p> : null}
      {param(sp, "cert", 2) ? <p className="rounded-md border border-green-200 bg-green-50 px-3 py-2 text-sm text-green-800">Certification added.</p> : null}
      <FormError code={error} messages={SUPPLIER_ERRORS} />

      <div className="grid gap-6 lg:grid-cols-2">
        <section className="rounded-xl border border-stone-200 bg-white p-5 shadow-sm">
          <h2 className="mb-3 font-serif text-lg text-nile-900">Profile</h2>
          <dl className="grid gap-3 sm:grid-cols-2">
            <Field label="Status">{SUPPLIER_STATUS_LABELS[s.status ?? ""] ?? s.status}</Field>
            <Field label="Governorate">{s.governorate}</Field>
            <Field label="Categories">{categories.join(", ")}</Field>
            <Field label="Capacity">{s.capacity}</Field>
            <Field label="Lead time">{leadTimeLabel(s.lead_time_min_days, s.lead_time_max_days)}</Field>
            <Field label="Contact">{s.contact_name}</Field>
            <Field label="Email">{s.email ? <a className="text-nile-700 hover:underline" href={`mailto:${s.email}`}>{s.email}</a> : null}</Field>
            <Field label="Phone">{s.phone ? <a className="text-nile-700 hover:underline" href={`tel:${s.phone.replace(/[^+0-9]/g, "")}`}>{s.phone}</a> : null}</Field>
            <Field label="Notes">{s.notes}</Field>
            <Field label="Added">{utc(s.created_at)}</Field>
          </dl>
        </section>
        <section className="rounded-xl border border-stone-200 bg-white p-5 shadow-sm">
          <h2 className="mb-3 font-serif text-lg text-nile-900">Scorecard</h2>
          {score.error || !sc ? (
            <p className="text-sm text-stone-500">Scorecard unavailable.</p>
          ) : (
            <dl className="grid gap-3 sm:grid-cols-2">
              <Field label="Quote links answered">{`${sc.links_answered} of ${sc.links_sent}`}</Field>
              <Field label="Median quote response">{sc.links_answered ? hours(sc.link_median_hours) : "No answers yet"}</Field>
              <Field label="Quotes received by email">{String(sc.email_quotes)}</Field>
              <Field label="Orders">{`${sc.orders} (${sc.delivered} delivered)`}</Field>
              <Field label="Delivered on or before ETA">{sc.with_eta ? `${sc.on_time} of ${sc.with_eta}` : "No delivered orders with an ETA yet"}</Field>
            </dl>
          )}
          <p className="mt-3 text-xs text-stone-500">Counts come from quote links, quotes and orders recorded in the CRM.</p>
        </section>
      </div>

      <section id="certifications" className="space-y-3">
        <h2 className="font-serif text-lg text-nile-900">Certifications</h2>
        <DataTable columns={certColumns} rows={certs.rows} error={certs.error} empty="No certifications recorded. Add them from the supplier's certificates." />
        {s.certifications?.length ? (
          <p className="text-sm text-stone-600">Listed in the old free-text field (no expiry recorded): {s.certifications.join(", ")}</p>
        ) : null}
        <details open={error.startsWith("cert")} className="rounded-xl border border-stone-200 bg-white p-5 shadow-sm">
          <summary className="cursor-pointer text-sm font-semibold text-nile-900">Add certification</summary>
          <form action={addCertification} className="mt-4 grid gap-4 sm:grid-cols-2">
            <input type="hidden" name="supplier_id" value={s.id} />
            <label className="text-sm">
              <span className={label}>Name *</span>
              <input name="name" required maxLength={120} list="cert-names" className={input} />
              <datalist id="cert-names">
                {CERTIFICATION_SUGGESTIONS.map((c) => (
                  <option key={c} value={c} />
                ))}
              </datalist>
            </label>
            <label className="text-sm">
              <span className={label}>Certificate number</span>
              <input name="certificate_number" maxLength={120} className={input} />
            </label>
            <label className="text-sm">
              <span className={label}>Issued by</span>
              <input name="issued_by" maxLength={200} className={input} />
            </label>
            <label className="text-sm">
              <span className={label}>Issued on</span>
              <input type="date" name="issued_on" className={input} />
            </label>
            <label className="text-sm">
              <span className={label}>Expires on *</span>
              <input type="date" name="expires_on" required className={input} />
            </label>
            <label className="text-sm">
              <span className={label}>Notes</span>
              <input name="notes" maxLength={1000} className={input} />
            </label>
            <div className="sm:col-span-2">
              <button type="submit" className="rounded-md bg-nile-900 px-4 py-2 text-sm font-medium text-white hover:bg-nile-700">
                Add certification
              </button>
            </div>
          </form>
        </details>
      </section>

      <section className="space-y-3">
        <h2 className="font-serif text-lg text-nile-900">RFQ email list entries</h2>
        <DataTable
          columns={[
            { key: "category", label: "Category" },
            { key: "email", label: "Email" },
            { key: "is_active", label: "Active", render: (row) => (row.is_active ? "Yes" : "No") },
          ]}
          rows={avl.rows}
          error={avl.error}
          empty="Not on the RFQ email list (suppliers_avl). Changing categories here does not change who receives RFQs."
        />
      </section>

      <section className="space-y-3">
        <h2 className="font-serif text-lg text-nile-900">Orders</h2>
        <DataTable columns={orderColumns} rows={orders.rows} error={orders.error} empty="No orders with this supplier yet." rowHref={(row) => `/orders/${String(row.id)}`} />
      </section>

      <details id="edit" open={Boolean(error) && !error.startsWith("cert")} className="rounded-xl border border-stone-200 bg-white p-5 shadow-sm">
        <summary className="cursor-pointer font-serif text-lg text-nile-900">Edit supplier</summary>
        <div className="mt-4">
          <SupplierForm action={saveSupplier} supplier={{ ...s, categories }} submitLabel="Save changes" />
        </div>
      </details>
    </div>
  );
}
