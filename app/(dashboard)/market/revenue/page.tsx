/* eslint-disable @typescript-eslint/no-explicit-any */
import { requireUser } from "@/auth";
import { market } from "@/lib/market";
import Summary from "@/components/mk/Summary";
import { Card, Empty, PageHead } from "@/components/mk/ui";

export const dynamic = "force-dynamic";
export const metadata = { title: "Revenue" };

export default async function Page() {
  await requireUser();
  const { rows } = await market.revenue();
  const now = new Date();
  const thisMonth = now.toISOString().slice(0, 7);
  const lastMonth = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() - 1, 1)).toISOString().slice(0, 7);
  const sum = (side: string, month: string) => rows.filter((r) => r.side === side && r.month === month).reduce((a, r) => a + (Number(r.total) || 0), 0);
  const card = (label: string, value: string) => (
    <Card><p className="text-xs font-medium text-stone-500">{label}</p><p className="mt-1 font-display text-2xl font-extrabold text-nile-900">${value}</p></Card>
  );
  return (
    <div>
      <PageHead title="Revenue" sub="Payments recorded from PayPal" />
      <Summary />
      <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
        {card(`Suppliers · ${thisMonth}`, sum("supplier", thisMonth).toFixed(2))}
        {card(`Buyers · ${thisMonth}`, sum("buyer", thisMonth).toFixed(2))}
        {card(`Suppliers · ${lastMonth}`, sum("supplier", lastMonth).toFixed(2))}
        {card(`Buyers · ${lastMonth}`, sum("buyer", lastMonth).toFixed(2))}
      </div>
      <h2 className="mb-3 mt-8 font-display text-lg font-extrabold text-nile-900">Payments by month</h2>
      {rows.length ? (
        <Card className="divide-y divide-stone-100 !p-0">
          {rows.map((r: any, i: number) => (
            <div key={i} className="flex items-center justify-between px-4 py-3 text-sm">
              <span>{r.month} · <span className="capitalize">{r.side}</span> · {r.payments} payments</span>
              <b className="text-nile-900">${Number(r.total || 0).toFixed(2)}</b>
            </div>
          ))}
        </Card>
      ) : (
        <Empty title="No payments yet" hint="They appear here once PayPal subscriptions start charging." />
      )}
    </div>
  );
}
