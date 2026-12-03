/* eslint-disable @typescript-eslint/no-explicit-any, @next/next/no-img-element */
import { requireUser } from "@/auth";
import { market, fmtDate } from "@/lib/market";

export const dynamic = "force-dynamic";
export const metadata = { title: "Market subscriptions" };

function Section({ title, rows, nameOf }: { title: string; rows: any[]; nameOf: (r: any) => string }) {
  const active = rows.filter((r) => r.subscription_status === "active");
  const lapsed = rows.filter((r) => r.subscription_status && r.subscription_status !== "active" && r.subscription_status !== "none");
  const thisMonth = new Date().toISOString().slice(0, 7);
  const started = active.filter((r) => (r.subscription_since || "").startsWith(thisMonth));
  return (
    <section className="mb-8">
      <h2 className="mb-2 font-semibold text-nile-900">{title}</h2>
      <p className="mb-3 text-sm text-stone-500">{active.length} active · {started.length} started this month · {lapsed.length} lapsed</p>
      <div className="space-y-2">
        {rows.filter((r) => r.subscription_status && r.subscription_status !== "none").map((r) => (
          <div key={r.id} className="rounded-lg border border-stone-200 bg-white p-3 text-sm">
            <b className="text-nile-700">{nameOf(r)}</b> — {r.subscription_status}
            {r.subscription_since ? ` · since ${fmtDate(r.subscription_since)}` : ""}
            {r.subscription_plan ? ` · plan ${r.subscription_plan}` : ""}
            <span className="text-stone-500"> · {r.paypal_subscription_id || "no PayPal id"}</span>
          </div>
        ))}
        {!rows.some((r) => r.subscription_status && r.subscription_status !== "none") && <p className="text-sm text-stone-500">No subscriptions yet.</p>}
      </div>
    </section>
  );
}

export default async function Page() {
  await requireUser();
  const { suppliers, buyers } = await market.subscriptions();
  return (
    <div className="p-4 md:p-6">
      <h1 className="mb-4 text-xl font-semibold text-nile-900">Subscriptions</h1>
      <Section title="Suppliers" rows={suppliers} nameOf={(r) => r.company_name || r.trade_name || r.email} />
      <Section title="Buyers" rows={buyers} nameOf={(r) => r.company || r.email} />
    </div>
  );
}
