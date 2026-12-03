/* eslint-disable @typescript-eslint/no-explicit-any */
import Link from "next/link";
import { revalidatePath } from "next/cache";
import { requireUser } from "@/auth";
import ConfirmSubmit from "../confirm-submit";
import { market, fmtDate } from "@/lib/market";
import Summary from "@/components/mk/Summary";
import { Avatar, BTN_DANGER, BTN_PRIMARY, Card, Chip, Empty, FilterBar, NameOrMuted, PageHead, StatusChip, matches } from "@/components/mk/ui";

export const dynamic = "force-dynamic";
export const metadata = { title: "Suppliers" };

async function setStatus(formData: FormData) {
  "use server";
  await requireUser();
  const id = String(formData.get("id"));
  const status = String(formData.get("status"));
  await market.setSupplierStatus(id, status);
  revalidatePath("/market/suppliers");
}

export default async function Page({ searchParams }: { searchParams: Promise<{ q?: string; status?: string }> }) {
  await requireUser();
  const { q, status } = await searchParams;
  const { suppliers } = await market.suppliers();
  const pending = suppliers.filter((s) => s.status === "pending");
  const rows = suppliers.filter((s) => (!status || s.status === status) && matches(q, s.company_name, s.email, s.city, s.country));
  return (
    <div>
      <PageHead title="Suppliers" sub={`${pending.length} waiting for approval · ${suppliers.length} in total`} />
      <Summary />
      <FilterBar action="/market/suppliers" q={q} status={status} statuses={["pending", "approved", "suspended", "rejected"]} placeholder="Search name, email or country" />
      <div className="space-y-3">
        {rows.map((s: any) => (
          <Card key={s.id}>
            <div className="flex items-start gap-3">
              <Avatar label={s.company_name || s.email} />
              <div className="min-w-0 flex-1">
                <Link href={`/market/suppliers/${s.id}`} className="font-display text-base font-extrabold text-nile-900 hover:underline">
                  <NameOrMuted name={s.company_name} />
                </Link>
                <p className="truncate text-sm text-stone-500">{s.email}</p>
                <div className="mt-2 flex flex-wrap items-center gap-1.5">
                  <StatusChip status={s.status} />
                  <Chip tone={s.subscription_status === "active" ? "green" : "grey"}>Subscription: {s.subscription_status || "none"}</Chip>
                </div>
                <p className="mt-2 text-sm text-stone-500">
                  {[s.city, s.country].filter(Boolean).join(", ") || "Location not set"} · {s.product_count} products · {s.doc_count} docs
                  {s.last_activity_at ? ` · active ${fmtDate(s.last_activity_at)}` : ""}
                </p>
              </div>
            </div>
            <div className="mt-3 flex flex-wrap gap-2 border-t border-stone-100 pt-3">
              {s.status !== "approved" && (
                <form action={setStatus}><input type="hidden" name="id" value={s.id} /><input type="hidden" name="status" value="approved" />
                  <button className={BTN_PRIMARY}>Approve</button></form>
              )}
              {s.status !== "suspended" && (
                <form action={setStatus}><input type="hidden" name="id" value={s.id} /><input type="hidden" name="status" value="suspended" />
                  <ConfirmSubmit message="Suspend this supplier? Their listings stop showing to buyers." className={BTN_DANGER}>Suspend</ConfirmSubmit></form>
              )}
              <Link href={`/market/suppliers/${s.id}`} className="ml-auto self-center text-sm font-semibold text-nile-700">Details →</Link>
            </div>
          </Card>
        ))}
        {!suppliers.length && <Empty title="No suppliers yet" hint="New supplier sign-ups from the marketplace appear here for approval." />}
        {!!suppliers.length && !rows.length && <Empty title="No match" hint="Nothing fits this search. Clear the filter to see everyone." href="/market/suppliers" cta="Clear filter" />}
      </div>
    </div>
  );
}
