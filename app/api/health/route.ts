import { query } from "@/lib/db";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

type Check = "ok" | "error" | "not_configured" | "missing";

// Lightweight health check for uptime monitoring: confirms the database answers, the tables the
// security controls depend on exist, and reports which integrations are configured (booleans
// only, never a secret value) plus failure counts for the last 24 hours. Returns 503 when the
// database cannot be reached or a security table is missing.
export async function GET() {
  const checks: Record<string, Check> = {};
  const last24h: Record<string, number> = {};
  let ok = true;

  try {
    const rows = await query<{ login: boolean; limits: boolean; audit: boolean; failed: string; errors: string }>(
      "SELECT to_regclass('public.login_attempts') IS NOT NULL AS login, to_regclass('public.rate_limit_hits') IS NOT NULL AS limits, " +
        "to_regclass('public.audit_log') IS NOT NULL AS audit, " +
        "(SELECT count(*) FROM email_dispatches WHERE status = 'failed' AND updated_at > now() - interval '24 hours')::text AS failed, " +
        "(CASE WHEN to_regclass('public.audit_log') IS NULL THEN 0 ELSE 1 END)::text AS errors",
    );
    checks.database = "ok";
    const r = rows[0];
    checks.login_throttle = r?.login ? "ok" : "missing";
    checks.rate_limits = r?.limits ? "ok" : "missing";
    checks.audit_log = r?.audit ? "ok" : "missing";
    last24h.failed_emails = Number(r?.failed ?? 0);
    if (r?.audit) {
      const e = await query<{ n: string }>("SELECT count(*)::text AS n FROM audit_log WHERE outcome = 'error' AND created_at > now() - interval '24 hours'");
      last24h.audited_errors = Number(e[0]?.n ?? 0);
    }
    if (!r?.login || !r?.limits || !r?.audit) ok = false;
  } catch (err) {
    ok = false;
    checks.database = "error";
    console.error("health: database unreachable", err instanceof Error ? err.message : String(err));
  }

  checks.blob_storage = process.env.BLOB_READ_WRITE_TOKEN ? "ok" : "not_configured";
  checks.email = process.env.RESEND_API_KEY ? "ok" : "not_configured";
  checks.inbound_webhook = process.env.RESEND_WEBHOOK_SECRET ? "ok" : "not_configured";
  checks.auth = process.env.AUTH_SECRET ? "ok" : "not_configured";
  checks.cron = process.env.CRON_SECRET ? "ok" : "not_configured";

  return Response.json(
    { ok, checks, last24h, now: new Date().toISOString() },
    { status: ok ? 200 : 503, headers: { "Cache-Control": "no-store" } },
  );
}
