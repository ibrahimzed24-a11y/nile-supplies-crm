/* eslint-disable @typescript-eslint/no-explicit-any, @next/next/no-img-element */
import Link from "next/link";
import { revalidatePath } from "next/cache";
import { requireUser } from "@/auth";
import { market, fileUrl, fmtDate } from "@/lib/market";
import ConfirmSubmit from "../confirm-submit";
import { BTN_DANGER, BTN_GHOST, BTN_PRIMARY, Card, Empty, FilterBar, PageHead, StatusChip, matches } from "@/components/mk/ui";

export const dynamic = "force-dynamic";
export const metadata = { title: "Listings" };

async function setStatus(formData: FormData) {
  "use server";
  await requireUser();
  await market.setProductStatus(String(formData.get("id")), String(formData.get("status")), String(formData.get("reason") || "") || undefined);
  revalidatePath("/market/listings");
}

export default async function Page({ searchParams }: { searchParams: Promise<{ q?: string; status?: string }> }) {
  await requireUser();
  const { q, status } = await searchParams;
  const { products } = await market.products();
  const pending = products.filter((p) => p.status === "pending");
  const order = (s: string) => (s === "pending" ? 0 : 1);
  const rows = products
    .filter((p) => (!status || p.status === status) && matches(q, p.title, p.company_name, p.trade_name, p.category))
    .sort((a, b) => order(a.status) - order(b.status));
  return (
    <div>
      <PageHead title="Listings" sub={`${pending.length} waiting for review · ${products.length} in total`} />
      <FilterBar action="/market/listings" q={q} status={status} statuses={["pending", "active", "rejected"]} placeholder="Search title, supplier or category" />
      <div className="space-y-3">
        {rows.map((p: any) => {
          const photos = p.photos ? JSON.parse(p.photos) : [];
          return (
            <Card key={p.id}>
              <div className="flex gap-3">
                {photos[0] ? (
                  <img src={fileUrl(photos[0])} alt="" width={96} height={96} className="h-20 w-20 shrink-0 rounded-xl object-cover" />
                ) : (
                  <span className="flex h-20 w-20 shrink-0 items-center justify-center rounded-xl bg-nile-50 text-xs text-stone-400">No photo</span>
                )}
                <div className="min-w-0 flex-1">
                  <Link href={`/market/listings/${p.id}`} className="font-display text-base font-extrabold text-nile-900 hover:underline">{p.title}</Link>
                  <div className="mt-1"><StatusChip status={p.status} /></div>
                  <p className="mt-1.5 text-sm text-stone-500">{p.trade_name || p.company_name || "Supplier name not set"} · {fmtDate(p.created_at)}</p>
                  {p.rejection_reason && <p className="mt-1 text-sm text-red-700">Reason: {p.rejection_reason}</p>}
                </div>
              </div>
              <div className="mt-3 flex flex-wrap items-center gap-2 border-t border-stone-100 pt-3">
                {p.status !== "active" && (
                  <form action={setStatus}><input type="hidden" name="id" value={p.id} /><input type="hidden" name="status" value="active" />
                    <button className={BTN_PRIMARY}>Approve</button></form>
                )}
                <Link href={`/market/listings/${p.id}`} className={BTN_GHOST}>Edit</Link>
                {p.status === "active" && (
                  <form action={setStatus}><input type="hidden" name="id" value={p.id} /><input type="hidden" name="status" value="pending" />
                    <ConfirmSubmit message="Hide this listing? It stops showing to buyers until you approve it again." className={BTN_GHOST}>Hide</ConfirmSubmit></form>
                )}
                <form action={setStatus} className="flex w-full items-center gap-2 sm:ml-auto sm:w-auto">
                  <input type="hidden" name="id" value={p.id} /><input type="hidden" name="status" value="rejected" />
                  <input name="reason" required placeholder="Reason to reject" className="min-w-0 flex-1 rounded-xl border border-stone-300 px-3 py-2 text-sm sm:w-40 sm:flex-none" />
                  <ConfirmSubmit message="Reject this listing? It stops showing to buyers and the supplier sees the reason." className={BTN_DANGER}>Reject</ConfirmSubmit>
                </form>
              </div>
            </Card>
          );
        })}
        {!products.length && <Empty title="No listings yet" hint="Products suppliers submit show up here for review before buyers see them." />}
        {!!products.length && !rows.length && <Empty title="No match" hint="Nothing fits this search." href="/market/listings" cta="Clear filter" />}
      </div>
    </div>
  );
}
