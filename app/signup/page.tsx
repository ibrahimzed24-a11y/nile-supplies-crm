import type { Metadata } from "next";
import { ALLOWED_EMAIL_DOMAIN } from "@/lib/access";
import { createAdminAccount } from "./actions";

export const metadata: Metadata = { title: "Create admin account" };

const MESSAGES: Record<string, string> = {
  invalid_name: "Enter your name (up to 100 characters).",
  invalid_email: "Use your @" + ALLOWED_EMAIL_DOMAIN + " work email.",
  weak_password: "The password must be between 12 and 72 characters.",
  invalid_invitation: "This invitation code is invalid or has already been used.",
  email_taken: "An account with this email already exists. Sign in instead.",
  unavailable: "Admin sign-up is not available right now.",
  failed: "The account could not be created. Please try again.",
};

const inputClass =
  "mt-1 block w-full rounded-md border border-stone-300 px-3 py-2 outline-none focus:border-nile-700 focus:ring-2 focus:ring-nile-100";

export default async function SignupPage({ searchParams }: { searchParams: Promise<{ error?: string }> }) {
  const { error } = await searchParams;
  const message = error ? (MESSAGES[error] ?? MESSAGES.failed) : null;

  return (
    <main className="flex min-h-screen items-center justify-center px-4 py-10">
      <div className="w-full max-w-sm">
        <div className="mb-8 text-center">
          <p className="text-xs font-semibold uppercase tracking-[0.2em] text-gold">Invitation only</p>
          <h1 className="mt-2 font-serif text-3xl text-nile-900">Create admin account</h1>
          <p className="mt-2 text-sm text-stone-600">For @{ALLOWED_EMAIL_DOMAIN} staff with a valid invitation code.</p>
        </div>

        <form action={createAdminAccount} className="space-y-4 rounded-xl border border-stone-200 bg-white p-6 shadow-sm">
          {message ? (
            <p role="alert" className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">
              {message}
            </p>
          ) : null}
          <label className="block text-sm">
            <span className="font-medium text-stone-700">Name</span>
            <input name="name" type="text" required maxLength={100} autoComplete="name" className={inputClass} />
          </label>
          <label className="block text-sm">
            <span className="font-medium text-stone-700">Email</span>
            <input
              name="email"
              type="email"
              required
              autoComplete="email"
              placeholder={"name@" + ALLOWED_EMAIL_DOMAIN}
              className={inputClass}
            />
          </label>
          <label className="block text-sm">
            <span className="font-medium text-stone-700">Password</span>
            <input
              name="password"
              type="password"
              required
              minLength={12}
              maxLength={72}
              autoComplete="new-password"
              className={inputClass}
            />
            <span className="mt-1 block text-xs text-stone-500">At least 12 characters.</span>
          </label>
          <label className="block text-sm">
            <span className="font-medium text-stone-700">Invitation code</span>
            <input name="invitation" type="password" required autoComplete="off" className={inputClass} />
          </label>
          <button
            type="submit"
            className="w-full rounded-md bg-nile-900 px-4 py-2 text-sm font-semibold text-white hover:bg-nile-700"
          >
            Create Admin Account
          </button>
        </form>

        <p className="mt-6 text-center text-xs text-stone-500">
          Already have an account?{" "}
          <a href="/login" className="font-medium text-nile-700 hover:underline">
            Sign in
          </a>
        </p>
      </div>
    </main>
  );
}
