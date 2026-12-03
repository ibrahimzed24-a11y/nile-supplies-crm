/* eslint-disable @typescript-eslint/no-explicit-any */
import Link from "next/link";
import { market } from "@/lib/market";

const DONE = ["closed", "fulfilled", "cancelled", "canceled", "expired", "answered"];

export async function getCounts() {
  const [s, b, p, r] = await Promise.allSettled([market.suppliers(), market.buyers(), market.products(), market.requests()]);
  const suppliers = s.status === "fulfilled" ? s.value.suppliers : [];
  const buyers = b.status === "fulfilled" ? b.value.buyers : [];
  const products = p.status === "fulfilled" ? p.value.products : [];
  const requests = r.status === "fulfilled" ? r.value.requests : [];
  return {
    pendingSuppliers: suppliers.filter((x: any) => x.status === "pending").length,
    pendingListings: products.filter((x: any) => x.status === "pending").length,
    suppliers: suppliers.length,
    buyers: buyers.length,
    activeSubs: buyers.filter((x: any) => x.subscription_status === "active").length,
    openRequests: requests.filter((x: any) => !DONE.includes(String(x.status || "").toLowerCase())).length,
  };
}

export default async function Summary() {
  const c = await getCounts();
  const items = [
    { label: "Pending approvals", value: c.pendingSuppliers + c.pendingListings, href: c.pendingListings ? "/market/listings?status=pending" : "/market/suppliers?status=pending", hot: true },
    { label: "Suppliers", value: c.suppliers, href: "/market/suppliers" },
    { label: "Buyers", value: c.buyers, href: "/market/buyers" },
    { label: "Active subscriptions", value: c.activeSubs, href: "/market/subscriptions" },
    { label: "Open requests", value: c.openRequests, href: "/market/requests" },
  ];
  return (
    <div className="mb-5 grid grid-cols-2 gap-2.5 lg:grid-cols-5">
      {items.map((i, n) => (
        <Link
          key={i.label}
          href={i.href}
          className={`rounded-2xl border p-3.5 shadow-[0_1px_2px_rgba(15,74,42,0.05)] transition hover:-translate-y-0.5 hover:shadow-md ${
            i.hot && i.value > 0 ? "border-orange-200 bg-orange-50" : "border-stone-200/80 bg-white"
          } ${n === 0 ? "col-span-2 lg:col-span-1" : ""}`}
        >
          <p className={`font-display text-2xl font-extrabold ${i.hot && i.value > 0 ? "text-orange-700" : "text-nile-900"}`}>{i.value}</p>
          <p className="mt-0.5 text-xs font-medium text-stone-500">{i.label}</p>
        </Link>
      ))}
    </div>
  );
}
