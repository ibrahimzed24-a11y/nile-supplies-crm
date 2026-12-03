/* eslint-disable @typescript-eslint/no-explicit-any, @next/next/no-img-element */
import { revalidatePath } from "next/cache";
import { requireUser } from "@/auth";
import ConfirmSubmit from "../../confirm-submit";
import { market, fileUrl, fmtDate } from "@/lib/market";
import Link from "next/link";
import { Avatar, Card, Chip, Empty, StatusChip } from "@/components/mk/ui";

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
  const cert = (() => { try { return s.certs ? JSON.parse(s.certs).join(", ") : ""; } catch { return ""; } })();
  const row = (k: string, v?: string | null) => (
    <div className="flex justify-between gap-4 py-2 text-sm"><dt className="text-stone-500">{k}</dt><dd className="min-w-0 break-words text-right font-medium text-stone-800">{v || <span className="font-normal text-stone-400">Not set</span>}</dd></div>
  );
  const btn = "rounded-xl px-3.5 py-2 text-sm font-semibold";
  return (
    <div className="space-y-4">
      <Link href="/market/suppliers" className="text-sm font-semibold text-nile-700">← Suppliers</Link>
      <Card>
        <div className="flex items-start gap-3">
          <Avatar label={s.company_name || s.email} />
          <div className="min-w-0 flex-1">
            <h1 className="font-display text-2xl font-extrabold text-nile-900">
              {s.company_name || <span className="font-normal italic text-stone-400">Name not set</span>}
            </h1>
            <p className="break-all text-sm text-stone-500">{s.email}</p>
            <div className="mt-2 flex flex-wrap gap-1.5">
              <StatusChip status={s.status} />
              <Chip tone={s.subscription_status === "active" ? "green" : "grey"}>Subscription: {s.subscription_status || "none"}</Chip>
            </div>
          </div>
        </div>
        <div className="mt-4 flex flex-wrap gap-2 border-t border-stone-100 pt-4">
          <form action={setStatus}><input type="hidden" name="id" value={s.id} /><input type="hidden" name="status" value="approved" /><button className={`${btn} bg-nile-700 text-white hover:bg-nile-900`}>Approve</button></form>
          <form action={setStatus}><input type="hidden" name="id" value={s.id} /><input type="hidden" name="status" value="suspended" /><ConfirmSubmit message="Suspend this supplier? Their listings stop showing to buyers." className={`${btn} border border-red-300 bg-white text-red-700 hover:bg-red-50`}>Suspend</ConfirmSubmit></form>
          <form action={setStatus}><input type="hidden" name="id" value={s.id} /><input type="hidden" name="status" value="rejected" /><ConfirmSubmit message="Reject this supplier? This is recorded on their account." className={`${btn} border border-stone-300 bg-white text-stone-700 hover:bg-stone-50`}>Reject</ConfirmSubmit></form>
        </div>
      </Card>
      <div className="grid gap-4 md:grid-cols-2">
        <Card>
          <h2 className="mb-1 font-display text-lg font-extrabold text-nile-900">Company</h2>
          <dl className="divide-y divide-stone-100">
            {row("Type", s.company_type)}
            {row("Location", [s.city, s.country].filter(Boolean).join(", "))}
            {row("Exports", s.exports)}
            {row("Port", s.port)}
            {row("Certificates", cert)}
            {row("Website", s.website)}
            {row("Subscription since", s.subscription_since ? fmtDate(s.subscription_since) : "")}
            {row("PayPal", s.paypal_subscription_id)}
          </dl>
        </Card>
        <Card>
          <h2 className="mb-1 font-display text-lg font-extrabold text-nile-900">Contact</h2>
          <dl className="divide-y divide-stone-100">
            {row("Person", [s.contact_name, s.job_title].filter(Boolean).join(", "))}
            {row("WhatsApp", contacts.whatsapp)}
            {row("Phone", contacts.phone)}
            {row("Email", contacts.email)}
            {row("WeChat", contacts.wechat)}
          </dl>
        </Card>
      </div>
      <Card>
        <h2 className="mb-3 font-display text-lg font-extrabold text-nile-900">Documents ({documents.length})</h2>
        {documents.length ? (
          <ul className="divide-y divide-stone-100">
            {documents.map((d) => (
              <li key={d.id} className="flex flex-wrap items-center justify-between gap-2 py-2.5 text-sm">
                <span><b className="capitalize">{d.kind}</b> · <a className="font-medium text-nile-700 underline" href={fileUrl(d.kv_key)} target="_blank" rel="noopener">{d.filename}</a></span>
                <span className="flex items-center gap-2 text-stone-500">{fmtDate(d.created_at)} <StatusChip status={d.status} /></span>
              </li>
            ))}
          </ul>
        ) : <Empty title="No documents" hint="Certificates and licences the supplier uploads appear here." />}
      </Card>
      <Card>
        <h2 className="mb-3 font-display text-lg font-extrabold text-nile-900">Products ({products.length})</h2>
        {products.length ? (
          <ul className="divide-y divide-stone-100">
            {products.map((p) => (
              <li key={p.id} className="flex items-center justify-between gap-2 py-2.5 text-sm">
                <Link href={`/market/listings/${p.id}`} className="font-medium text-nile-700 hover:underline">{p.title}</Link>
                <StatusChip status={p.status} />
              </li>
            ))}
          </ul>
        ) : <Empty title="No products" hint="Listings this supplier submits appear here." />}
      </Card>
    </div>
  );
}
