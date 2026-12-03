/* eslint-disable @typescript-eslint/no-explicit-any, @next/next/no-img-element */
import Link from "next/link";
import { revalidatePath } from "next/cache";
import { requireUser } from "@/auth";
import ConfirmSubmit from "../confirm-submit";
import { market, fmtDate } from "@/lib/market";

export const dynamic = "force-dynamic";
export const metadata = { title: "Market suppliers" };

async function setStatus(formData: FormData) {
  "use server";
  await requireUser();
  const id = String(formData.get("id"));
  const status = String(formData.get("status"));
  await market.setSupplierStatus(id, status);
  revalidatePath("/market/suppliers");
}

const badge = (v: string, ok: string) => (
  <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${v === ok ? "bg-green-100 text-green-800" : v === "pending" ? "bg-amber-100 text-amber-800" : "bg-stone-200 text-stone-600"}`}>{v}</span>
);

export default async function Page() {
  await requireUser();
  const { suppliers } = await market.suppliers();
  const pending = suppliers.filter((s) => s.status === "pending");
  return (
    <div className="p-4 md:p-6">
      <h1 className="mb-1 text-xl font-semibold text-nile-900">Marketplace suppliers</h1>
      <p className="mb-4 text-sm text-stone-500">{pending.length} pending approval · {suppliers.length} total</p>
      <div className="space-y-3">
        {suppliers.map((s) => (
          <div key={s.id} className="rounded-lg border border-stone-200 bg-white p-4">
            <div className="flex flex-wrap items-center gap-2">
              <Link href={`/market/suppliers/${s.id}`} className="font-medium text-nile-700 underline">{s.company_name || "(no name)"}</Link>
              {badge(s.status, "approved")}
              {badge(`sub: ${s.subscription_status || "none"}`, "sub: active")}
            </div>
            <p className="mt-1 text-sm text-stone-500">
              {s.email} · {s.city || "—"}, {s.country || "—"} · {s.product_count} products · {s.doc_count} docs
              {s.last_activity_at ? ` · active ${fmtDate(s.last_activity_at)}` : ""}
            </p>
            <div className="mt-2 flex gap-2">
              {s.status !== "approved" && (
                <form action={setStatus}><input type="hidden" name="id" value={s.id} /><input type="hidden" name="status" value="approved" />
                  <button className="rounded-md bg-nile-700 px-3 py-1.5 text-sm text-white">Approve</button></form>
              )}
              {s.status !== "suspended" && (
                <form action={setStatus}><input type="hidden" name="id" value={s.id} /><input type="hidden" name="status" value="suspended" />
                  <ConfirmSubmit message="Suspend this supplier? Their listings stop showing to buyers." className="rounded-md border border-red-300 px-3 py-1.5 text-sm text-red-700">Suspend</ConfirmSubmit></form>
              )}
            </div>
          </div>
        ))}
        {!suppliers.length && <p className="text-sm text-stone-500">No suppliers yet.</p>}
      </div>
    </div>
  );
}
