import { query } from "@/lib/db";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

// Lightweight health check for uptime monitoring: confirms the database answers and
// reports which integrations are configured (booleans only — never a secret value).
// Returns 503 when the database cannot be reached.
export async function GET() {
  const checks: Record<string, "ok" | "error" | "not_configured"> = {};
  let ok = true;

  try {
    await query("SELECT 1");
    checks.database = "ok";
  } catch (err) {
    ok = false;
    checks.database = "error";
    console.error("health: database unreachable", err instanceof Error ? err.message : String(err));
  }

  checks.blob_storage = process.env.BLOB_READ_WRITE_TOKEN ? "ok" : "not_configured";
  checks.email = process.env.RESEND_API_KEY ? "ok" : "not_configured";
  checks.auth = process.env.AUTH_SECRET ? "ok" : "not_configured";

  return Response.json(
    { ok, checks, now: new Date().toISOString() },
    { status: ok ? 200 : 503, headers: { "Cache-Control": "no-store" } },
  );
}
