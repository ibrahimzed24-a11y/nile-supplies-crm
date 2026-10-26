import { query } from "@/lib/db";

// Login throttling backed by the existing Postgres database, so it works on Vercel
// without another service. Two scopes are tracked per failed attempt: the email being
// attempted and the client IP. Both must be under their limit or the attempt is refused
// before bcrypt runs, which keeps a distributed flood cheap to reject.
//
// Fail-open on purpose: if the table is unreachable we log and allow the attempt, because
// a database blip must not lock staff out of the CRM. The bcrypt + domain + is_active
// checks still apply.

export const EMAIL_WINDOW_MINUTES = 15;
export const EMAIL_MAX_ATTEMPTS = 5;
export const IP_WINDOW_MINUTES = 15;
export const IP_MAX_ATTEMPTS = 20;

type Row = { n: string };

async function recent(scope: "email" | "ip", key: string, windowMinutes: number): Promise<number> {
  const rows = await query<Row>(
    "SELECT count(*)::text AS n FROM login_attempts WHERE scope = $1 AND key = $2 AND attempted_at > now() - ($3 || ' minutes')::interval",
    [scope, key, String(windowMinutes)],
  );
  return Number(rows[0]?.n ?? 0);
}

// Returns true when this login attempt must be refused. Throws nothing.
export async function loginBlocked(email: string, ip: string): Promise<boolean> {
  try {
    const [byEmail, byIp] = await Promise.all([
      recent("email", email, EMAIL_WINDOW_MINUTES),
      recent("ip", ip, IP_WINDOW_MINUTES),
    ]);
    if (byEmail >= EMAIL_MAX_ATTEMPTS || byIp >= IP_MAX_ATTEMPTS) {
      console.warn("login blocked by rate limit", JSON.stringify({ email, ip, byEmail, byIp }));
      return true;
    }
    return false;
  } catch (err) {
    console.error("rate-limit: lookup failed", err instanceof Error ? err.message : String(err));
    return false;
  }
}

// Records a failed attempt for both scopes and drops rows older than a day so the
// table stays tiny. Never throws.
export async function recordLoginFailure(email: string, ip: string): Promise<void> {
  try {
    await query("INSERT INTO login_attempts (scope, key) VALUES ('email', $1), ('ip', $2)", [email, ip]);
    await query("DELETE FROM login_attempts WHERE attempted_at < now() - interval '1 day'", []);
  } catch (err) {
    console.error("rate-limit: record failed", err instanceof Error ? err.message : String(err));
  }
}

// Clears the email scope after a successful sign-in so a person who mistyped their
// password is not throttled later. The IP scope is left alone: an attacker who gets
// one password right should not reset the IP counter. Never throws.
export async function clearLoginFailures(email: string): Promise<void> {
  try {
    await query("DELETE FROM login_attempts WHERE scope = 'email' AND key = $1", [email]);
  } catch (err) {
    console.error("rate-limit: clear failed", err instanceof Error ? err.message : String(err));
  }
}

// Fixed-window limit for API routes, per bucket (the route) and key (the signed-in user). Records
// the hit and returns false when the window is already full. Fails open like the login throttle:
// a database blip must not stop staff work, and the route's own checks still apply.
export async function allowHit(bucket: string, key: string, max: number, windowSeconds: number): Promise<boolean> {
  try {
    const rows = await query<Row>(
      "WITH c AS (SELECT count(*) AS n FROM rate_limit_hits WHERE bucket = $1 AND key = $2 AND hit_at > now() - ($3 || ' seconds')::interval), " +
        "ins AS (INSERT INTO rate_limit_hits (bucket, key) SELECT $1, $2 FROM c WHERE c.n < $4::bigint RETURNING 1) " +
        "SELECT n::text AS n FROM c",
      [bucket, key, String(windowSeconds), max],
    );
    if (Math.random() < 0.02) await query("DELETE FROM rate_limit_hits WHERE hit_at < now() - interval '1 day'", []);
    return Number(rows[0]?.n ?? 0) < max;
  } catch (err) {
    console.error("rate-limit: hit failed", err instanceof Error ? err.message : String(err));
    return true;
  }
}
