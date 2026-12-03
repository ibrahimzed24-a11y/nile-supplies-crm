/* eslint-disable @typescript-eslint/no-explicit-any */
import { requireUser } from "@/auth";
import { market, fmtDate } from "@/lib/market";
import { Card, Empty, FilterBar, NameOrMuted, PageHead, StatusChip, matches } from "@/components/mk/ui";

export const dynamic = "force-dynamic";
export const metadata = { title: "Subscriptions" };

export default async function Page({ searchParams }: { searchParams: Promise<{ q?: string; status?: string }> }) {
  await requireUser();
  const { q, status } = await searchParams;
  const { buyers } = await market.subscriptions();
  const subs = buyers.filter((r: any) => r.subscription_status && r.subscription_status !== "none");
  const active = subs.filter((r: any) => r.subscription_status === "active");
  const lapsed = subs.length - active.length;
  const thisMonth = new Date().toISOString().slice(0, 7);
  const started = active.filter((r: any) => (r.subscription_since || "").startsWith(thisMonth));
  const rows = subs.filter((r: any) => (!status || r.subscription_status === status) && matches(q, r.company, r.email));
  const stats = [["Active", active.length], ["Started this month", started.length], ["Lapsed", lapsed]];
  return (
    <div>
      <PageHead title="Subscriptions" sub="Buyer subscriptions" />
      <div className="mb-5 grid grid-cols-3 gap-3">
        {stats.map(([l, v]) => (
          <Card key={String(l)}><p className="font-display text-2xl font-extrabold text-nile-900">{v}</p><p className="text-xs font-medium text-stone-500">{l}</p></Card>
        ))}
      </div>
      <FilterBar action="/market/subscriptions" q={q} status={status} statuses={["active", "past_due", "cancelled"]} placeholder="Search company or email" />
      <div className="space-y-3">
        {rows.map((r: any) => (
          <Card key={r.id}>
            <div className="flex flex-wrap items-center justify-between gap-2">
              <p className="font-display text-base font-extrabold text-nile-900"><NameOrMuted name={r.company || r.email} /></p>
              <StatusChip status={r.subscription_status} />
            </div>
            <p className="mt-1 text-sm text-stone-500">
              {r.subscription_since ? `Since ${fmtDate(r.subscription_since)}` : "Start date not recorded"}
              {r.subscription_plan ? ` · ${r.subscription_plan}` : ""} · PayPal {r.paypal_subscription_id || "id not recorded"}
            </p>
          </Card>
        ))}
        {!subs.length && <Empty title="No subscriptions yet" hint="Buyer subscriptions appear here once a buyer completes the PayPal step." />}
        {!!subs.length && !rows.length && <Empty title="No match" hint="Nothing fits this search." href="/market/subscriptions" cta="Clear filter" />}
      </div>
    </div>
  );
}
