import NextAuth from "next-auth";
import Credentials from "next-auth/providers/credentials";
import bcrypt from "bcryptjs";
import { headers } from "next/headers";
import { redirect } from "next/navigation";
import { query } from "@/lib/db";
import { isAllowedEmail, normalizeEmail } from "@/lib/access";
import { clearLoginFailures, loginBlocked, recordLoginFailure } from "@/lib/rate-limit";

type UserRow = {
  id: number;
  email: string;
  name: string | null;
  password_hash: string | null;
};

// First client IP behind Vercel's proxy, reduced to a stable key: the throttle never
// needs the raw address, only something consistent per client.
async function clientIp(): Promise<string> {
  const h = await headers();
  const raw = (h.get("x-forwarded-for") ?? "").split(",")[0].trim() || (h.get("x-real-ip") ?? "").trim();
  return raw || "unknown";
}

// Re-checks the account on every guarded request, so setting is_active = false (or
// deleting the row) revokes access immediately instead of at JWT expiry (8 hours).
export async function isActiveStaff(email: string): Promise<boolean> {
  const rows = await query<{ is_active: boolean }>(
    "SELECT is_active FROM crm_users WHERE lower(email) = $1 LIMIT 1",
    [email.toLowerCase()],
  );
  return rows[0]?.is_active === true;
}

// There is no sign-up route. Accounts are created by an administrator in the
// crm_users table, and only active @nilesupplies.com users can sign in.
export const { handlers, auth, signIn, signOut } = NextAuth({
  session: { strategy: "jwt", maxAge: 60 * 60 * 8 },
  pages: { signIn: "/login", error: "/login" },
  providers: [
    Credentials({
      credentials: {
        email: { label: "Work email", type: "email" },
        password: { label: "Password", type: "password" },
      },
      async authorize(credentials) {
        const email = normalizeEmail(credentials?.email);
        const password = typeof credentials?.password === "string" ? credentials.password : "";
        if (!isAllowedEmail(email) || !password) return null;

        const ip = await clientIp();
        // Refused before bcrypt runs, so a flood is cheap to reject.
        if (await loginBlocked(email, ip)) return null;

        try {
          const rows = await query<UserRow>(
            "SELECT id, email, name, password_hash FROM crm_users WHERE lower(email) = $1 AND is_active = true LIMIT 1",
            [email],
          );
          const user = rows[0];
          if (!user?.password_hash) {
            await recordLoginFailure(email, ip);
            return null;
          }

          const valid = await bcrypt.compare(password, user.password_hash);
          if (!valid) {
            await recordLoginFailure(email, ip);
            return null;
          }

          await clearLoginFailures(email);
          await query("UPDATE crm_users SET last_login_at = now() WHERE id = $1", [user.id]);
          return { id: String(user.id), email: user.email, name: user.name };
        } catch (err) {
          console.error("auth: user lookup failed", err instanceof Error ? err.message : err);
          return null;
        }
      },
    }),
  ],
  callbacks: {
    signIn({ user }) {
      return isAllowedEmail(user.email);
    },
  },
});

export async function requireUser() {
  const session = await auth();
  const email = session?.user?.email;
  if (!email || !isAllowedEmail(email) || !(await isActiveStaff(email))) redirect("/login");
  return { email, name: session?.user?.name ?? null };
}

// For API routes: returns null instead of redirecting, so the route can answer 401.
export async function getUser() {
  const session = await auth();
  const email = session?.user?.email;
  if (!email || !isAllowedEmail(email) || !(await isActiveStaff(email))) return null;
  return { email, name: session?.user?.name ?? null };
}

// Admin-only actions: the signed-in user must be an active admin in crm_users. Redirects to the
// login page when signed out and returns null for staff.
export async function getAdmin() {
  const user = await requireUser();
  const rows = await query<{ role: string | null }>(
    "SELECT role FROM crm_users WHERE lower(email) = $1 AND is_active = true LIMIT 1",
    [user.email.toLowerCase()],
  );
  return rows[0]?.role === "admin" ? user : null;
}

// The caller's role, for navigation and page-level UI choices. Null when unknown.
export async function getRole(email: string): Promise<string | null> {
  const rows = await query<{ role: string | null }>("SELECT role FROM crm_users WHERE lower(email) = $1 LIMIT 1", [email.toLowerCase()]);
  return rows[0]?.role ?? null;
}
