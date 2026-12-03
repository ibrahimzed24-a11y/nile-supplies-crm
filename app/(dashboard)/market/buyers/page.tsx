/* eslint-disable @typescript-eslint/no-explicit-any, @next/next/no-img-element */
import { requireUser } from "@/auth";
import { market, fmtDate } from "@/lib/market";

export const dynamic = "force-dynamic";
export const metadata = { title: "Market buyers" };

export default async function Page() {
  await requireUser();
  const { buyers } = await market.buyers();
  return (
    <div className="p-4 md:p-6">
      <h1 className="mb-4 text-xl font-semibold text-nile-900">Marketplace buyers ({buyers.length})</h1>
      <div className="space-y-3">
        {buyers.map((b) => (
          <div key={b.id} className="rounded-lg border border-stone-200 bg-white p-4">
            <div className="flex flex-wrap items-center gap-2">
              <span className="font-medium text-nile-700">{b.company || b.email}</span>
              <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${b.subscription_status === "active" ? "bg-green-100 text-green-800" : "bg-stone-200 text-stone-600"}`}>sub: {b.subscription_status || "none"}</span>
            </div>
            <p className="mt-1 text-sm text-stone-500">{b.email} · {b.city || "—"}, {b.country || "—"} · {b.request_count} requests · joined {fmtDate(b.created_at)}</p>
          </div>
        ))}
        {!buyers.length && <p className="text-sm text-stone-500">No buyers yet.</p>}
      </div>
    </div>
  );
}
