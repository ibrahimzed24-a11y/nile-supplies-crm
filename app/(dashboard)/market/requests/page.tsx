/* eslint-disable @typescript-eslint/no-explicit-any */
import { requireUser } from "@/auth";
import { market, fmtDate } from "@/lib/market";
import { Card, Empty, FilterBar, PageHead, StatusChip, matches } from "@/components/mk/ui";

export const dynamic = "force-dynamic";
export const metadata = { title: "Requests" };

export default async function Page({ searchParams }: { searchParams: Promise<{ q?: string; status?: string }> }) {
  await requireUser();
  const { q, status } = await searchParams;
  const { requests } = await market.requests();
  const statuses = Array.from(new Set(requests.map((r: any) => String(r.status || "")).filter(Boolean)));
  const rows = requests.filter((r: any) => (!status || r.status === status) && matches(q, r.product, r.company, r.buyer_email, r.destination));
  return (
    <div>
      <PageHead title="Requests" sub={`${requests.length} sourcing requests`} />
      <FilterBar action="/market/requests" q={q} status={status} statuses={statuses} placeholder="Search product, buyer or destination" />
      <div className="space-y-3">
        {rows.map((r: any) => (
          <Card key={r.id}>
            <div className="flex flex-wrap items-center justify-between gap-2">
              <p className="font-display text-base font-extrabold text-nile-900">{r.product}</p>
              <StatusChip status={r.status} />
            </div>
            <p className="mt-1 text-sm text-stone-500">{r.quantity || "Quantity not set"} · {r.destination || "Destination not set"} · {fmtDate(r.created_at)}</p>
            <p className="text-sm text-stone-500">Buyer: {r.company || r.buyer_email}</p>
            {r.notes && <p className="mt-2 rounded-xl bg-nile-50 p-3 text-sm text-stone-700">{r.notes}</p>}
          </Card>
        ))}
        {!requests.length && <Empty title="No requests yet" hint="Sourcing requests from subscribed buyers appear here." />}
        {!!requests.length && !rows.length && <Empty title="No match" hint="Nothing fits this search." href="/market/requests" cta="Clear filter" />}
      </div>
    </div>
  );
}
