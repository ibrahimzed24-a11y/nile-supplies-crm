/* eslint-disable @typescript-eslint/no-explicit-any */
import { requireUser } from "@/auth";
import { market, fmtDate } from "@/lib/market";
import { Avatar, Card, Chip, Empty, FilterBar, NameOrMuted, PageHead, matches } from "@/components/mk/ui";

export const dynamic = "force-dynamic";
export const metadata = { title: "Buyers" };

export default async function Page({ searchParams }: { searchParams: Promise<{ q?: string; status?: string }> }) {
  await requireUser();
  const { q, status } = await searchParams;
  const { buyers } = await market.buyers();
  const rows = buyers.filter((b: any) => (!status || (b.subscription_status || "none") === status) && matches(q, b.company, b.email, b.country, b.city));
  return (
    <div>
      <PageHead title="Buyers" sub={`${buyers.length} in total`} />
      <FilterBar action="/market/buyers" q={q} status={status} statuses={["active", "none", "past_due", "cancelled"]} placeholder="Search company, email or country" />
      <div className="space-y-3">
        {rows.map((b: any) => (
          <Card key={b.id}>
            <div className="flex items-start gap-3">
              <Avatar label={b.company || b.email} />
              <div className="min-w-0 flex-1">
                <p className="font-display text-base font-extrabold text-nile-900"><NameOrMuted name={b.company} empty="Company not set" /></p>
                <p className="truncate text-sm text-stone-500">{b.email}</p>
                <div className="mt-2 flex flex-wrap items-center gap-1.5">
                  <Chip tone={b.subscription_status === "active" ? "green" : "grey"}>Subscription: {b.subscription_status || "none"}</Chip>
                </div>
                <p className="mt-2 text-sm text-stone-500">{[b.city, b.country].filter(Boolean).join(", ") || "Location not set"} · {b.request_count} requests · joined {fmtDate(b.created_at)}</p>
              </div>
            </div>
          </Card>
        ))}
        {!buyers.length && <Empty title="No buyers yet" hint="Buyers who register on the marketplace appear here." />}
        {!!buyers.length && !rows.length && <Empty title="No match" hint="Nothing fits this search." href="/market/buyers" cta="Clear filter" />}
      </div>
    </div>
  );
}
