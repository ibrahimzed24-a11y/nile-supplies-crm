import type { Metadata } from "next";
import { redirect } from "next/navigation";
import { AuthError } from "next-auth";
import { auth, signIn } from "@/auth";
import { ALLOWED_EMAIL_DOMAIN } from "@/lib/access";

export const metadata: Metadata = { title: "Sign in" };

async function login(formData: FormData) {
  "use server";
  try {
    await signIn("credentials", {
      email: formData.get("email"),
      password: formData.get("password"),
      redirectTo: "/dashboard",
    });
  } catch (err) {
    if (err instanceof AuthError) redirect("/login?error=" + encodeURIComponent(err.type));
    throw err;
  }
}

export default async function LoginPage({ searchParams }: { searchParams: Promise<{ error?: string }> }) {
  const session = await auth();
  if (session?.user) redirect("/dashboard");
  const { error } = await searchParams;

  return (
    <main className="flex min-h-screen items-center justify-center px-4">
      <div className="w-full max-w-sm">
        <div className="mb-8 text-center">
          <p className="text-xs font-semibold uppercase tracking-[0.2em] text-gold">Internal access</p>
          <h1 className="mt-2 font-serif text-3xl text-nile-900">Nile Supplies CRM</h1>
          <p className="mt-2 text-sm text-stone-600">Sign in with your @{ALLOWED_EMAIL_DOMAIN} account.</p>
        </div>

        <form action={login} className="space-y-4 rounded-xl border border-stone-200 bg-white p-6 shadow-sm">
          {error ? (
            <p role="alert" className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">
              Sign-in failed. Use an existing @{ALLOWED_EMAIL_DOMAIN} account or ask an administrator for access.
            </p>
          ) : null}
          <label className="block text-sm">
            <span className="font-medium text-stone-700">Work email</span>
            <input
              name="email"
              type="email"
              required
              autoComplete="email"
              placeholder={"name@" + ALLOWED_EMAIL_DOMAIN}
              className="mt-1 block w-full rounded-md border border-stone-300 px-3 py-2 outline-none focus:border-nile-700 focus:ring-2 focus:ring-nile-100"
            />
          </label>
          <label className="block text-sm">
            <span className="font-medium text-stone-700">Password</span>
            <input
              name="password"
              type="password"
              required
              autoComplete="current-password"
              className="mt-1 block w-full rounded-md border border-stone-300 px-3 py-2 outline-none focus:border-nile-700 focus:ring-2 focus:ring-nile-100"
            />
          </label>
          <button
            type="submit"
            className="w-full rounded-md bg-nile-900 px-4 py-2 text-sm font-semibold text-white hover:bg-nile-700"
          >
            Sign in
          </button>
        </form>

        <p className="mt-6 text-center text-xs text-stone-500">
          Accounts are issued by an administrator. There is no public sign-up.
        </p>
      </div>
    </main>
  );
}
