/* eslint-disable @typescript-eslint/no-explicit-any, @next/next/no-img-element */
import Link from "next/link";
import { revalidatePath } from "next/cache";
import { requireUser } from "@/auth";
import { market, fileUrl, fmtDate } from "@/lib/market";
import ConfirmSubmit from "../confirm-submit";

export const dynamic = "force-dynamic";
export const metadata = { title: "Market listings" };

async function setStatus(formData: FormData) {
  "use server";
  await requireUser();
  await market.setProductStatus(String(formData.get("id")), String(formData.get("status")), String(formData.get("reason") || "") || undefined);
  revalidatePath("/market/listings");
}

export default async function Page() {
  await requireUser();
  const { products } = await market.products();
  const pending = products.filter((p) => p.status === "pending");
  return (
    <div className="p-4 md:p-6">
      <h1 className="mb-1 text-xl font-semibold text-nile-900">Listing approval</h1>
      <p className="mb-4 text-sm text-stone-500">{pending.length} waiting review · {products.length} total</p>
      <div className="space-y-3">
        {products.map((p) => {
          const photos = p.photos ? JSON.parse(p.photos) : [];
          return (
            <div key={p.id} className="rounded-lg border border-stone-200 bg-white p-4">
              <div className="flex gap-3">
                {photos[0] && <img src={fileUrl(photos[0])} alt="" width={96} height={72} className="h-18 w-24 rounded-md object-cover" />}
                <div className="min-w-0 flex-1">
                  <div className="flex flex-wrap items-center gap-2">
                    <Link href={`/market/listings/${p.id}`} className="font-medium text-nile-700 underline">{p.title}</Link>
                    <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${p.status === "active" ? "bg-green-100 text-green-800" : p.status === "pending" ? "bg-amber-100 text-amber-800" : "bg-red-100 text-red-700"}`}>{p.status}</span>
                  </div>
                  <p className="mt-1 text-sm text-stone-500">{p.trade_name || p.company_name} · {fmtDate(p.created_at)}{p.rejection_reason ? ` · reason: ${p.rejection_reason}` : ""}</p>
                </div>
              </div>
              <div className="mt-2 flex flex-wrap items-center gap-2">
                {p.status !== "active" && (
                  <form action={setStatus}><input type="hidden" name="id" value={p.id} /><input type="hidden" name="status" value="active" />
                    <button className="rounded-md bg-nile-700 px-3 py-1.5 text-sm text-white">Approve</button></form>
                )}
                <form action={setStatus} className="flex items-center gap-1">
                  <input type="hidden" name="id" value={p.id} /><input type="hidden" name="status" value="rejected" />
                  <input name="reason" required placeholder="reason" className="w-36 rounded-md border border-stone-300 px-2 py-1.5 text-sm" />
                  <ConfirmSubmit message="Reject this listing? It stops showing to buyers and the supplier sees the reason." className="rounded-md border border-red-300 px-3 py-1.5 text-sm text-red-700">Reject</ConfirmSubmit>
                </form>
                {p.status === "active" && (
                  <form action={setStatus}><input type="hidden" name="id" value={p.id} /><input type="hidden" name="status" value="pending" />
                    <ConfirmSubmit message="Hide this listing? It stops showing to buyers until you approve it again." className="rounded-md border border-stone-300 px-3 py-1.5 text-sm text-stone-600">Hide</ConfirmSubmit></form>
                )}
                <Link href={`/market/listings/${p.id}`} className="rounded-md border border-stone-300 px-3 py-1.5 text-sm text-stone-600">Edit</Link>
              </div>
            </div>
          );
        })}
        {!products.length && <p className="text-sm text-stone-500">No listings yet.</p>}
      </div>
    </div>
  );
}
