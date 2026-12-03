/* eslint-disable @typescript-eslint/no-explicit-any, @next/next/no-img-element */
import { requireUser } from "@/auth";
import { market, fmtDate } from "@/lib/market";

export const dynamic = "force-dynamic";
export const metadata = { title: "Market requests" };

export default async function Page() {
  await requireUser();
  const { requests } = await market.requests();
  return (
    <div className="p-4 md:p-6">
      <h1 className="mb-4 text-xl font-semibold text-nile-900">Sourcing requests ({requests.length})</h1>
      <div className="space-y-3">
        {requests.map((r) => (
          <div key={r.id} className="rounded-lg border border-stone-200 bg-white p-4">
            <div className="flex flex-wrap items-center gap-2">
              <span className="font-medium text-nile-700">{r.product}</span>
              <span className="rounded-full bg-stone-200 px-2 py-0.5 text-xs font-medium text-stone-600">{r.status}</span>
            </div>
            <p className="mt-1 text-sm text-stone-500">{r.quantity || "—"} · {r.destination || "—"} · {fmtDate(r.created_at)} · buyer: {r.company || r.buyer_email}</p>
            {r.notes && <p className="mt-1 text-sm text-stone-500">{r.notes}</p>}
          </div>
        ))}
        {!requests.length && <p className="text-sm text-stone-500">No requests yet.</p>}
      </div>
    </div>
  );
}
