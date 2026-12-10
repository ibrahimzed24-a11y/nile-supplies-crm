import type { ReactNode } from "react";
import { getRole, requireUser, signOut } from "@/auth";
import Shell from "@/components/mk/Shell";
import { getCounts } from "@/components/mk/Summary";

export const dynamic = "force-dynamic";

async function logout() {
  "use server";
  await signOut({ redirectTo: "/login" });
}

export default async function DashboardLayout({ children }: { children: ReactNode }) {
  const user = await requireUser();
  const role = await getRole(user.email);
  const c = await getCounts();
  const items = [
    { href: "/market/suppliers", label: "Suppliers", icon: "suppliers", badge: c.pendingSuppliers },
    { href: "/market/buyers", label: "Buyers", icon: "buyers" },
    { href: "/market/subscriptions", label: "Subscriptions", icon: "subscriptions" },
    { href: "/market/listings", label: "Listings", icon: "listings", badge: c.pendingListings },
    { href: "/market/requests", label: "Requests", icon: "requests" },
    { href: "/market/revenue", label: "Revenue", icon: "revenue" },
    ...(role === "admin" ? [
      { href: "/admin/users", label: "Users", icon: "users" },
      { href: "/admin/outreach-contacts", label: "Outreach Contacts", icon: "buyers" },
    ] : []),
    { href: "/account", label: "Account", icon: "account" },
  ];
  return (
    <Shell items={items} email={user.email ?? ""} logout={logout}>
      {children}
    </Shell>
  );
}
