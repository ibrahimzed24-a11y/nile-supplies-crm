/* eslint-disable @typescript-eslint/no-explicit-any, @next/next/no-img-element */
import { requireUser } from "@/auth";
import { market } from "@/lib/market";

export const dynamic = "force-dynamic";
export const metadata = { title: "Market revenue" };

export default async function Page() {
  await requireUser();
  const { rows } = await market.revenue();
  const now = new Date();
  const thisMonth = now.toISOString().slice(0, 7);
  const lastMonth = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() - 1, 1)).toISOString().slice(0, 7);
  const sum = (side: string, month: string) => rows.filter((r) => r.side === side && r.month === month).reduce((a, r) => a + (Number(r.total) || 0), 0);
  const card = (label: string, value: string) => (
    <div className="rounded-lg border border-stone-200 bg-white p-4"><p className="text-sm text-stone-500">{label}</p><p className="text-2xl font-semibold text-nile-900">${value}</p></div>
  );
  return (
    <div className="p-4 md:p-6">
      <h1 className="mb-4 text-xl font-semibold text-nile-900">Marketplace revenue</h1>
      <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
        {card(`Suppliers · ${thisMonth}`, sum("supplier", thisMonth).toFixed(2))}
        {card(`Buyers · ${thisMonth}`, sum("buyer", thisMonth).toFixed(2))}
        {card(`Suppliers · ${lastMonth}`, sum("supplier", lastMonth).toFixed(2))}
        {card(`Buyers · ${lastMonth}`, sum("buyer", lastMonth).toFixed(2))}
      </div>
      <h2 className="mb-2 mt-8 font-semibold text-nile-900">Payments by month</h2>
      <div className="space-y-1 text-sm">
        {rows.map((r, i) => <p key={i}>{r.month} · {r.side} · {r.payments} payments · ${Number(r.total || 0).toFixed(2)}</p>)}
        {!rows.length && <p className="text-stone-500">No payments recorded yet. They appear here once PayPal subscriptions start charging.</p>}
      </div>
    </div>
  );
}
