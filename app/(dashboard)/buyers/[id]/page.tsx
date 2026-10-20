import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { requireUser } from "@/auth";
import { safeQuery } from "@/lib/db";
import { DataTable, PageHeader, formatCell, type Column } from "@/components/DataTable";
import { BUYER_ERRORS, BuyerForm, FormError, type BuyerValues } from "@/components/BuyerForm";
import { Badge } from "@/components/Filters";
import { BUYER_STATUS_LABELS, ID, INQUIRY_STATUS_LABELS, dateOnly, param, utc, type SearchParams } from "@/lib/crm";
import { addBuyerTask, completeBuyerTask, saveBuyer, sendBuyerEmail1 } from "../actions";

export const metadata: Metadata = { title: "Buyer" };

type Buyer = BuyerValues & { id: string; created_at: Date; updated_at: Date | null };

const inquiryColumns: Column[] = [
  { key: "reference", label: "Reference", render: (row) => <span className="font-medium text-nile-700">{formatCell(row.reference ?? `#${String(row.id)}`)}</span> },
  { key: "category", label: "Category" },
  { key: "status", label: "Status", render: (row) => INQUIRY_STATUS_LABELS[String(row.status)] ?? formatCell(row.status) },
  { key: "created_at", label: "Received" },
];
const orderColumns: Column[] = [
  { key: "reference", label: "Order", render: (row) => <span className="font-medium text-nile-700">{formatCell(row.reference ?? `#${String(row.id)}`)}</span> },
  { key: "supplier", label: "Supplier" },
  { key: "shipment_stage", label: "Stage" },
  { key: "value_usd", label: "Value (USD)" },
  { key: "eta", label: "ETA", render: (row) => dateOnly(row.eta) || "—" },
];

function Field({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div>
      <dt className="text-xs font-semibold uppercase tracking-wide text-stone-500">{label}</dt>
      <dd className="mt-0.5 break-words text-sm text-stone-800">{children || "—"}</dd>
    </div>
  );
}

export default async function BuyerPage({ params, searchParams }: { params: Promise<{ id: string }>; searchParams: Promise<SearchParams> }) {
  await requireUser();
  const { id } = await params;
  if (!ID.test(id)) notFound();
  const sp = await searchParams;

  const [buyerResult, colleagues, inquiries, orders, activity, tasks] = await Promise.all([
    safeQuery<Buyer>("SELECT * FROM buyers WHERE id = $1", [id]),
    safeQuery(
      "SELECT o.id, o.contact_name, o.job_title, o.email, o.phone, o.status FROM buyers o, buyers b WHERE b.id = $1 AND o.id <> b.id " +
        "AND lower(btrim(o.company_name)) = lower(btrim(b.company_name)) ORDER BY o.id",
      [id],
    ),
    safeQuery("SELECT id, reference, category, status, created_at FROM inquiries WHERE buyer_id = $1 ORDER BY created_at DESC", [id]),
    safeQuery(
      "SELECT o.id, o.reference, s.company_name AS supplier, o.shipment_stage, o.value_usd, o.eta FROM orders o " +
        "LEFT JOIN suppliers s ON s.id = o.supplier_id WHERE o.buyer_id = $1 ORDER BY o.created_at DESC",
      [id],
    ),
    safeQuery<{ note: string; created_by: string | null; created_at: Date }>(
      "SELECT note, created_by, created_at FROM activities WHERE entity_type = 'buyer' AND entity_id = $1 ORDER BY created_at DESC LIMIT 20",
      [id],
    ),
    safeQuery<{ id: string; title: string; due_date: Date; status: string; created_by: string | null }>(
      "SELECT id, title, due_date, status, created_by FROM buyer_tasks WHERE buyer_id = $1 ORDER BY status = 'done', due_date, id",
      [id],
    ),
  ]);
  if (buyerResult.error) return <p className="text-sm text-red-700">{buyerResult.error}</p>;
  const b = buyerResult.rows[0];
  if (!b) notFound();
  const error = param(sp, "error", 20);
  const email1 = param(sp, "email1", 20);
  const today = new Date().toISOString().slice(0, 10);
  const inThreeDays = new Date(Date.now() + 3 * 86400000).toISOString().slice(0, 10);

  return (
    <div className="space-y-6">
      <Link href="/buyers" className="text-sm text-nile-700 hover:underline">
        ← Buyers
      </Link>
      <PageHeader title={b.company_name ?? "Buyer"} description={[b.contact_name, b.property_type].filter(Boolean).join(" · ") || "Buyer contact"} />
      {param(sp, "saved", 2) ? <p className="rounded-md border border-green-200 bg-green-50 px-3 py-2 text-sm text-green-800">Saved.</p> : null}
      <FormError code={error} messages={BUYER_ERRORS} />
      {email1 === "sent" ? <p className="rounded-md border border-green-200 bg-green-50 px-3 py-2 text-sm text-green-800">Email 1 sent. Record updated and follow-up task added.</p> : null}
      {email1 === "failed" ? <p role="alert" className="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800">Email 1 was not sent. The reason is in Activity below.</p> : null}
      {email1 === "sync_failed" ? <p role="alert" className="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800">Email 1 may have been sent but the record could not be fully updated. Check Activity and the Resend log.</p> : null}
      {b.email && !b.outreach_status ? (
        <form action={sendBuyerEmail1}>
          <input type="hidden" name="buyer_id" value={b.id} />
          <button type="submit" className="rounded-md bg-nile-900 px-4 py-2 text-sm font-medium text-white hover:bg-nile-700">
            Send Email 1 (outreach)
          </button>
        </form>
      ) : null}

      <div className="grid gap-6 lg:grid-cols-2">
        <section className="rounded-xl border border-stone-200 bg-white p-5 shadow-sm">
          <h2 className="mb-3 font-serif text-lg text-nile-900">Contact</h2>
          <dl className="grid gap-3 sm:grid-cols-2">
            <Field label="Name">{b.contact_name}</Field>
            <Field label="Job title">{b.job_title}</Field>
            <Field label="Email">{b.email ? <a className="text-nile-700 hover:underline" href={`mailto:${b.email}`}>{b.email}</a> : null}</Field>
            <Field label="Phone">{b.phone ? <a className="text-nile-700 hover:underline" href={`tel:${b.phone.replace(/[^+0-9]/g, "")}`}>{b.phone}</a> : null}</Field>
          </dl>
        </section>
        <section className="rounded-xl border border-stone-200 bg-white p-5 shadow-sm">
          <h2 className="mb-3 font-serif text-lg text-nile-900">Company</h2>
          <dl className="grid gap-3 sm:grid-cols-2">
            <Field label="Company">{b.company_name}</Field>
            <Field label="Buyer type">{b.property_type}</Field>
            <Field label="Lifecycle status">
              <Badge tone={b.status === "active" ? "green" : b.status === "lost" || b.status === "dormant" ? "stone" : "amber"}>
                {BUYER_STATUS_LABELS[b.status ?? ""] ?? String(b.status ?? "")}
              </Badge>
            </Field>
            <Field label="Location">{[b.atoll, b.country].filter(Boolean).join(", ")}</Field>
            <Field label="Outreach status">{b.outreach_status}</Field>
            <Field label="Last contact date">{dateOnly(b.last_contact_date)}</Field>
            <Field label="Created">{utc(b.created_at)}</Field>
            <Field label="Notes">{b.notes}</Field>
          </dl>
        </section>
      </div>

      <section id="tasks" className="space-y-3">
        <h2 className="font-serif text-lg text-nile-900">Tasks</h2>
        {error === "task" ? <p role="alert" className="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800">A task needs a title and a due date.</p> : null}
        {tasks.error ? <p className="text-sm text-red-700">{tasks.error}</p> : null}
        {tasks.rows.length ? (
          <ul className="divide-y divide-stone-100 rounded-xl border border-stone-200 bg-white text-sm">
            {tasks.rows.map((t) => {
              const due = dateOnly(t.due_date);
              return (
                <li key={t.id} className="flex items-center justify-between gap-4 px-4 py-2">
                  <span className={t.status === "done" ? "text-stone-400 line-through" : "text-stone-800"}>
                    {t.title} <span className="text-xs text-stone-500">· due {due}</span>{" "}
                    {t.status === "open" && due < today ? <Badge tone="amber">Overdue</Badge> : null}
                  </span>
                  {t.status === "open" ? (
                    <form action={completeBuyerTask}>
                      <input type="hidden" name="task_id" value={t.id} />
                      <button type="submit" className="rounded-md border border-stone-300 px-2 py-1 text-xs text-stone-700 hover:bg-stone-50">
                        Mark done
                      </button>
                    </form>
                  ) : null}
                </li>
              );
            })}
          </ul>
        ) : (
          <p className="text-sm text-stone-500">No tasks for this contact.</p>
        )}
        <form action={addBuyerTask} className="flex flex-wrap items-end gap-2">
          <input type="hidden" name="buyer_id" value={b.id} />
          <label className="min-w-64 flex-1 text-sm">
            <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-stone-500">New task</span>
            <input name="title" required maxLength={200} placeholder="Follow up" className="w-full rounded-md border border-stone-300 bg-white px-2 py-1.5 text-sm" />
          </label>
          <label className="text-sm">
            <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-stone-500">Due</span>
            <input type="date" name="due_date" required defaultValue={inThreeDays} className="rounded-md border border-stone-300 bg-white px-2 py-1.5 text-sm" />
          </label>
          <button type="submit" className="rounded-md bg-nile-900 px-4 py-2 text-sm font-medium text-white hover:bg-nile-700">
            Add task
          </button>
        </form>
      </section>

      <section className="space-y-3">
        <h2 className="font-serif text-lg text-nile-900">Other contacts at this company</h2>
        <DataTable
          columns={[
            { key: "contact_name", label: "Name" },
            { key: "job_title", label: "Job title" },
            { key: "email", label: "Email" },
            { key: "phone", label: "Phone" },
            { key: "status", label: "Status", render: (row) => BUYER_STATUS_LABELS[String(row.status)] ?? formatCell(row.status) },
          ]}
          rows={colleagues.rows}
          error={colleagues.error}
          empty="No other contacts with this company name."
          rowHref={(row) => `/buyers/${String(row.id)}`}
        />
      </section>

      <section className="space-y-3">
        <h2 className="font-serif text-lg text-nile-900">Inquiries</h2>
        <DataTable columns={inquiryColumns} rows={inquiries.rows} error={inquiries.error} empty="No inquiries from this contact." rowHref={(row) => `/inquiries/${String(row.id)}`} />
      </section>
      <section className="space-y-3">
        <h2 className="font-serif text-lg text-nile-900">Orders</h2>
        <DataTable columns={orderColumns} rows={orders.rows} error={orders.error} empty="No orders for this contact." rowHref={(row) => `/orders/${String(row.id)}`} />
      </section>

      <details id="edit" open={Boolean(error)} className="rounded-xl border border-stone-200 bg-white p-5 shadow-sm">
        <summary className="cursor-pointer font-serif text-lg text-nile-900">Edit buyer</summary>
        <div className="mt-4">
          <BuyerForm action={saveBuyer} buyer={b} submitLabel="Save changes" />
        </div>
      </details>

      <section className="space-y-2">
        <h2 className="font-serif text-lg text-nile-900">Activity</h2>
        {activity.rows.length ? (
          <ul className="divide-y divide-stone-100 rounded-xl border border-stone-200 bg-white text-sm">
            {activity.rows.map((a, i) => (
              <li key={i} className="px-4 py-2">
                <span className="text-stone-800">{a.note}</span>{" "}
                <span className="text-xs text-stone-500">
                  {utc(a.created_at)}
                  {a.created_by ? ` · ${a.created_by}` : ""}
                </span>
              </li>
            ))}
          </ul>
        ) : (
          <p className="text-sm text-stone-500">No activity logged yet.</p>
        )}
      </section>
    </div>
  );
}
