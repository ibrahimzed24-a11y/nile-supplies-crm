import type { ReactNode } from "react";
import Link from "next/link";
import { getRole, requireUser, signOut } from "@/auth";

export const dynamic = "force-dynamic";

const NAV = [
  { href: "/market/suppliers", label: "Mkt suppliers" },
  { href: "/market/buyers", label: "Mkt buyers" },
  { href: "/market/subscriptions", label: "Mkt subscriptions" },
  { href: "/market/listings", label: "Mkt listings" },
  { href: "/market/requests", label: "Mkt requests" },
  { href: "/market/revenue", label: "Mkt revenue" },
  { href: "/dashboard", label: "Overview" },
  { href: "/reports", label: "Reports" },
  { href: "/inquiries", label: "Inquiries" },
  { href: "/orders", label: "Orders" },
  { href: "/buyers", label: "Buyers" },
  { href: "/tasks", label: "Tasks" },
  { href: "/suppliers", label: "Suppliers" },
  { href: "/workflows", label: "Workflows" },
];

async function logout() {
  "use server";
  await signOut({ redirectTo: "/login" });
}

export default async function DashboardLayout({ children }: { children: ReactNode }) {
  const user = await requireUser();
  const role = await getRole(user.email);
  const nav = role === "admin" ? [...NAV, { href: "/admin/users", label: "Users" }] : NAV;

  return (
    <div className="min-h-screen md:flex">
      <aside className="bg-nile-900 text-white md:w-60 md:shrink-0">
        <div className="px-6 py-6">
          <p className="font-serif text-xl">Nile Supplies</p>
          <p className="text-xs uppercase tracking-[0.2em] text-gold">CRM</p>
        </div>
        <nav className="flex gap-1 overflow-x-auto px-3 pb-4 md:flex-col">
          {nav.map((item) => (
            <Link
              key={item.href}
              href={item.href}
              className="rounded-md px-3 py-2 text-sm text-white/80 hover:bg-white/10 hover:text-white"
            >
              {item.label}
            </Link>
          ))}
          <Link
            href="/account"
            className="rounded-md px-3 py-2 text-sm text-white/80 hover:bg-white/10 hover:text-white md:mt-auto"
          >
            Account
          </Link>
        </nav>
      </aside>
      <div className="min-w-0 flex-1">
        <header className="flex items-center justify-between gap-4 border-b border-stone-200 bg-white px-6 py-3">
          <p className="truncate text-sm text-stone-500">
            Signed in<span className="hidden sm:inline"> as <span className="font-medium text-stone-800">{user.email}</span></span>
          </p>
          <form action={logout}>
            <button
              type="submit"
              className="rounded-md border border-stone-300 px-3 py-1.5 text-sm text-stone-700 hover:bg-stone-50"
            >
              Sign out
            </button>
          </form>
        </header>
        <main className="p-6">{children}</main>
      </div>
    </div>
  );
}
