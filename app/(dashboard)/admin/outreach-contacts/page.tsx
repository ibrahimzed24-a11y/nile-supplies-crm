import { getAdmin } from "@/auth";
import { query } from "@/lib/db";
import { notFound } from "next/navigation";
import type { Metadata } from "next";

export const dynamic = "force-dynamic";
export const metadata: Metadata = {
  title: "Outreach Contacts | Nile Supplies CRM",
  robots: { index: false, follow: false },
};

type Contact = {
  id: string; role: "supplier" | "buyer"; email: string | null; phone: string | null;
  company: string | null; contact_name: string | null; country: string | null;
  delivery_status: "bounced" | "provider_rejected" | null;
};

export default async function OutreachContacts({ searchParams }: {
  searchParams: Promise<{ role?: string; q?: string }>;
}) {
  if (!(await getAdmin())) notFound();
  const params = await searchParams;
  const role = params.role === "supplier" || params.role === "buyer" ? params.role : "";
  const q = typeof params.q === "string" ? params.q.trim().slice(0, 160) : "";
  const rows = await query<Contact>(
    `SELECT id,role,email,phone,company,contact_name,country,delivery_status
       FROM public.outreach_contacts ORDER BY role,lower(coalesce(company,contact_name,email,phone)),id`,
  );
  const suppliers = rows.filter((r) => r.role === "supplier").length;
  const issues = rows.filter((r) => r.delivery_status !== null).length;
  const shown = rows.filter((r) => (!role || r.role === role) && (!q ||
    [r.company,r.contact_name,r.email,r.phone,r.country].some((v) => v?.toLowerCase().includes(q.toLowerCase()))));
  return <section className="mx-auto w-full max-w-7xl space-y-5 p-4 md:p-6">
    <header>
      <p className="text-xs font-semibold uppercase tracking-widest text-slate-500">Private CRM register</p>
      <h1 className="mt-1 text-2xl font-semibold tracking-tight">Outreach Contacts</h1>
      <p className="mt-2 text-sm text-slate-600">People and businesses Nile has contacted or heard from. They are not marketplace accounts.</p>
    </header>
    <dl className="grid grid-cols-1 gap-3 sm:grid-cols-3">
      {[["Supplier contacts",suppliers],["Buyer contacts",rows.length-suppliers],["Known delivery failures",issues]].map(([label,count]) =>
        <div key={label} className="rounded-lg border border-slate-200 bg-white px-4 py-3"><dt className="text-sm text-slate-600">{label}</dt><dd className="mt-1 text-2xl font-semibold tabular-nums">{count}</dd></div>)}
    </dl>
    <form action="/admin/outreach-contacts" className="flex flex-wrap items-end gap-3 rounded-lg border border-slate-200 bg-white p-4">
      <label className="grid min-w-0 flex-1 gap-1 text-sm">Find a contact<input name="q" defaultValue={q} maxLength={160} placeholder="Company, email, name or phone" className="rounded-md border border-slate-300 px-3 py-2" /></label>
      <label className="grid gap-1 text-sm">Role<select name="role" defaultValue={role} className="rounded-md border border-slate-300 px-3 py-2"><option value="">All contacts</option><option value="supplier">Suppliers</option><option value="buyer">Buyers</option></select></label>
      <button type="submit" className="rounded-md bg-slate-900 px-4 py-2 text-sm font-medium text-white">Filter</button>
    </form>
    <p className="text-sm text-slate-600">Showing {shown.length} of {rows.length} contacts.</p>
    <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
      <table className="w-full min-w-[640px] text-left text-sm"><thead className="border-b border-slate-200 bg-slate-50 text-slate-600"><tr>{["Company / name","Role","Contact","Country","Delivery"].map((label) => <th key={label} scope="col" className="px-4 py-3 font-medium">{label}</th>)}</tr></thead>
      <tbody className="divide-y divide-slate-100">{shown.map((r) => <tr key={r.id}>
        <td className="px-4 py-3 font-medium">{r.company ?? r.contact_name ?? "Not recorded"}{r.company && r.contact_name && <span className="block font-normal text-slate-500">{r.contact_name}</span>}</td>
        <td className="px-4 py-3 capitalize">{r.role}</td>
        <td className="px-4 py-3">{r.email && <span className="block break-all">{r.email}</span>}{r.phone && <span className="block whitespace-nowrap text-slate-600">{r.phone}</span>}</td>
        <td className="px-4 py-3">{r.country ?? "Not recorded"}</td>
        <td className="px-4 py-3">{r.delivery_status ? <span className="font-medium text-red-800">{r.delivery_status === "bounced" ? "Bounced" : "Provider rejected"}</span> : <span className="text-slate-600">No failure recorded</span>}</td>
      </tr>)}</tbody></table>
      {shown.length === 0 && <p className="px-4 py-5 text-sm text-slate-600">No contacts match this filter.</p>}
    </div>
  </section>;
}
