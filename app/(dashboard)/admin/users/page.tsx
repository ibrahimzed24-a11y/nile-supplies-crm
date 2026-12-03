import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { getAdmin } from "@/auth";
import { safeQuery } from "@/lib/db";
import { Card, Notice } from "@/components/Attachments";
import { ActionButton } from "@/components/ActionButton";
import { DbNotice, PageHeader } from "@/components/DataTable";
import { Badge } from "@/components/Filters";
import { createUser, setUserActive, setUserRole } from "./actions";

export const metadata: Metadata = { title: "Users" };
export const dynamic = "force-dynamic";

const BUTTON = "rounded-xl bg-nile-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-nile-900";
const BUTTON_LIGHT = "rounded-xl border border-stone-300 bg-white px-3.5 py-2 text-sm font-medium text-stone-700 hover:border-nile-700";
const INPUT =
  "mt-1 block w-full rounded-xl border border-stone-300 px-3 py-2 outline-none focus:border-nile-700 focus:ring-2 focus:ring-nile-100";

type UserRow = {
  id: string;
  email: string;
  name: string | null;
  role: string;
  is_active: boolean;
  last_login_at: string | null;
};

const MESSAGES: Record<string, string> = {
  name: "Enter a name (up to 100 characters).",
  email: "Use an exact @nilesupplies.com address.",
  password: "The password must be between 12 and 72 characters.",
  role: "Choose a role.",
  taken: "That email address already has an account.",
  failed: "The change could not be saved. Please try again.",
  denied: "Only administrators can manage users.",
  self: "You cannot deactivate or demote your own account.",
  id: "Unknown account.",
  created: "Account created. Share the password with the person directly.",
  activated: "Access restored. The person can sign in again.",
  deactivated: "Access revoked. The person is signed out on their next request.",
  role_saved: "Role updated.",
};

export default async function UsersPage({ searchParams }: { searchParams: Promise<Record<string, string | undefined>> }) {
  const admin = await getAdmin();
  if (!admin) notFound();
  const sp = await searchParams;

  const notice = sp.created ?? sp.activated ?? sp.deactivated ?? sp.role_saved;
  const error = sp.error ? (MESSAGES[sp.error] ?? MESSAGES.failed) : null;

  const users = await safeQuery<UserRow>(
    "SELECT id::text AS id, email, name, role, is_active, last_login_at::text AS last_login_at FROM crm_users ORDER BY is_active DESC, role, lower(email)",
  );

  return (
    <div className="max-w-4xl space-y-6">
      <PageHeader title="Users" description="Staff accounts that can sign in to the CRM. Deactivating someone revokes access on their next request." />
      {notice && MESSAGES[notice] ? <Notice tone="success">{MESSAGES[notice]}</Notice> : null}
      {error ? <Notice tone="error">{error}</Notice> : null}
      {users.error ? <DbNotice error={users.error} /> : null}

      <Card title="Staff accounts">
        <div className="space-y-3">
          {(users.rows ?? []).map((u) => {
            const self = u.email.toLowerCase() === admin.email.toLowerCase();
            return (
              <div key={u.id} className="rounded-xl border border-stone-200 p-4">
                <div className="flex flex-wrap items-center gap-2">
                  <p className="font-display text-base font-extrabold text-nile-900">
                    {u.name || <span className="font-normal italic text-stone-400">Name not set</span>}
                    {self ? <span className="ml-2 text-xs font-normal text-stone-500">(you)</span> : null}
                  </p>
                  <Badge tone={u.role === "admin" ? "green" : "stone"}>{u.role}</Badge>
                  <Badge tone={u.is_active ? "green" : "red"}>{u.is_active ? "active" : "disabled"}</Badge>
                </div>
                <p className="mt-1 break-all text-sm text-stone-500">{u.email}</p>
                <p className="text-sm text-stone-500">Last sign-in: {u.last_login_at ? u.last_login_at.slice(0, 16).replace("T", " ") + " UTC" : "never"}</p>
                {self ? null : (
                  <div className="mt-3 flex flex-wrap gap-2 border-t border-stone-100 pt-3">
                    <form action={setUserActive}>
                      <input type="hidden" name="id" value={u.id} />
                      <input type="hidden" name="active" value={u.is_active ? "0" : "1"} />
                      <button className={BUTTON_LIGHT}>{u.is_active ? "Deactivate" : "Restore"}</button>
                    </form>
                    <form action={setUserRole}>
                      <input type="hidden" name="id" value={u.id} />
                      <input type="hidden" name="role" value={u.role === "admin" ? "staff" : "admin"} />
                      <button className={BUTTON_LIGHT}>{u.role === "admin" ? "Make staff" : "Make admin"}</button>
                    </form>
                  </div>
                )}
              </div>
            );
          })}
        </div>
      </Card>

      <Card title="Add a person">
        <form action={createUser} className="grid gap-4 sm:grid-cols-2">
          <label className="block text-sm">
            <span className="font-medium text-stone-700">Name</span>
            <input name="name" type="text" required maxLength={100} autoComplete="name" className={INPUT} />
          </label>
          <label className="block text-sm">
            <span className="font-medium text-stone-700">Work email</span>
            <input name="email" type="email" required autoComplete="off" placeholder="name@nilesupplies.com" className={INPUT} />
          </label>
          <label className="block text-sm">
            <span className="font-medium text-stone-700">Initial password</span>
            <input name="password" type="password" required minLength={12} maxLength={72} autoComplete="new-password" className={INPUT} />
            <span className="mt-1 block text-xs text-stone-500">At least 12 characters. Tell the person to change it after signing in.</span>
          </label>
          <label className="block text-sm">
            <span className="font-medium text-stone-700">Role</span>
            <select name="role" defaultValue="staff" className={INPUT}>
              <option value="staff">Staff</option>
              <option value="admin">Admin</option>
            </select>
          </label>
          <div className="sm:col-span-2">
            <ActionButton className={BUTTON} pendingText="Creating…">
              Create account
            </ActionButton>
          </div>
        </form>
      </Card>
    </div>
  );
}
