/* eslint-disable @typescript-eslint/no-explicit-any, @next/next/no-img-element */
import { revalidatePath } from "next/cache";
import { requireUser } from "@/auth";
import ConfirmSubmit from "../../confirm-submit";
import { market, fileUrl, fmtDate } from "@/lib/market";

export const dynamic = "force-dynamic";

async function setStatus(formData: FormData) {
  "use server";
  await requireUser();
  await market.setSupplierStatus(String(formData.get("id")), String(formData.get("status")));
  revalidatePath(`/market/suppliers/${String(formData.get("id"))}`);
}

export default async function Page({ params }: { params: Promise<{ id: string }> }) {
  await requireUser();
  const { id } = await params;
  const { supplier: s, documents, products } = await market.supplier(id);
  const contacts = s.contacts ? JSON.parse(s.contacts) : {};
  return (
    <div className="p-4 md:p-6">
      <h1 className="mb-1 text-xl font-semibold text-nile-900">{s.company_name || "(no name)"}</h1>
      <p className="mb-4 text-sm text-stone-500">{s.email} · {s.company_type || "—"} · {s.city || "—"}, {s.country || "—"} · exports: {s.exports || "—"} · port: {s.port || "—"}</p>
      <p className="mb-2 text-sm">Status: <b>{s.status}</b> · Subscription: <b>{s.subscription_status || "none"}</b> {s.subscription_since ? `since ${fmtDate(s.subscription_since)}` : ""}</p>
      <p className="mb-2 text-sm text-stone-500">Contact person: {s.contact_name || "—"} {s.job_title || ""} · WhatsApp {contacts.whatsapp || "—"} · phone {contacts.phone || "—"} · email {contacts.email || "—"} · wechat {contacts.wechat || "—"}</p>
      <p className="mb-4 text-sm text-stone-500">Certs: {s.certs ? JSON.parse(s.certs).join(", ") || "—" : "—"} · website: {s.website || "—"} · PayPal: {s.paypal_subscription_id || "—"}</p>
      <div className="mb-6 flex gap-2">
        <form action={setStatus}><input type="hidden" name="id" value={s.id} /><input type="hidden" name="status" value="approved" /><button className="rounded-md bg-nile-700 px-3 py-1.5 text-sm text-white">Approve</button></form>
        <form action={setStatus}><input type="hidden" name="id" value={s.id} /><input type="hidden" name="status" value="suspended" /><ConfirmSubmit message="Suspend this supplier? Their listings stop showing to buyers." className="rounded-md border border-red-300 px-3 py-1.5 text-sm text-red-700">Suspend</ConfirmSubmit></form>
        <form action={setStatus}><input type="hidden" name="id" value={s.id} /><input type="hidden" name="status" value="rejected" /><ConfirmSubmit message="Reject this supplier? This is recorded on their account." className="rounded-md border border-stone-300 px-3 py-1.5 text-sm text-stone-600">Reject</ConfirmSubmit></form>
      </div>
      <h2 className="mb-2 font-semibold text-nile-900">Documents ({documents.length})</h2>
      <ul className="mb-6 space-y-1 text-sm">
        {documents.map((d) => (
          <li key={d.id}>{d.kind} — <a className="text-nile-700 underline" href={fileUrl(d.kv_key)} target="_blank" rel="noopener">{d.filename}</a> <span className="text-stone-500">({d.status}, {fmtDate(d.created_at)})</span></li>
        ))}
        {!documents.length && <li className="text-stone-500">None uploaded.</li>}
      </ul>
      <h2 className="mb-2 font-semibold text-nile-900">Products ({products.length})</h2>
      <ul className="space-y-1 text-sm">
        {products.map((p) => <li key={p.id}>{p.title} <span className="text-stone-500">({p.status})</span></li>)}
        {!products.length && <li className="text-stone-500">None.</li>}
      </ul>
    </div>
  );
}
