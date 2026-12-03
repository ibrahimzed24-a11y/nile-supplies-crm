import type { Metadata } from "next";
import { requireUser } from "@/auth";
import { Card, Notice } from "@/components/Attachments";
import { ActionButton } from "@/components/ActionButton";
import { PageHeader } from "@/components/DataTable";
import { changePassword } from "./actions";

export const metadata: Metadata = { title: "Account" };
export const dynamic = "force-dynamic";

const BUTTON = "rounded-xl bg-nile-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-nile-900";
const INPUT =
  "mt-1 block w-full rounded-xl border border-stone-300 px-3 py-2 outline-none focus:border-nile-700 focus:ring-2 focus:ring-nile-100";

const MESSAGES: Record<string, string> = {
  current: "Enter your current password. (If your account has no password yet, ask an administrator to set one from Users.)",
  length: "The new password must be between 12 and 72 characters.",
  match: "The two new passwords do not match.",
  failed: "The password could not be changed. Please try again.",
};

export default async function AccountPage({ searchParams }: { searchParams: Promise<{ error?: string; changed?: string }> }) {
  const user = await requireUser();
  const { error, changed } = await searchParams;
  const message = error ? (MESSAGES[error] ?? MESSAGES.failed) : null;

  return (
    <div className="max-w-lg space-y-6">
      <PageHeader title="Your account" description={`Signed in as ${user.email}.`} />
      {changed ? <Notice tone="success">Password changed. Use it the next time you sign in.</Notice> : null}
      {message ? <Notice tone="error">{message}</Notice> : null}

      <Card title="Change password">
        <form action={changePassword} className="space-y-4">
          <label className="block text-sm">
            <span className="font-medium text-stone-700">Current password</span>
            <input name="current" type="password" required autoComplete="current-password" className={INPUT} />
          </label>
          <label className="block text-sm">
            <span className="font-medium text-stone-700">New password</span>
            <input name="next" type="password" required minLength={12} maxLength={72} autoComplete="new-password" className={INPUT} />
            <span className="mt-1 block text-xs text-stone-500">At least 12 characters.</span>
          </label>
          <label className="block text-sm">
            <span className="font-medium text-stone-700">Confirm new password</span>
            <input name="confirm" type="password" required minLength={12} maxLength={72} autoComplete="new-password" className={INPUT} />
          </label>
          <ActionButton className={BUTTON} pendingText="Saving…">
            Change password
          </ActionButton>
        </form>
      </Card>
    </div>
  );
}
