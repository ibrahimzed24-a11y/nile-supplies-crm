import { NextResponse } from "next/server";
import { cronUnauthorized } from "@/lib/cron";
import { opsAlert } from "@/lib/ops";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

// Daily: asks the marketplace to run its reminders and renewal sweep (access end dates, renewal emails).
// The marketplace admin secret stays on the server in MARKET_ADMIN_SECRET.
export async function GET(request: Request) {
  const denied = cronUnauthorized(request);
  if (denied) return denied;
  const base = process.env.MARKET_API_BASE || "https://nile-market.pages.dev";
  try {
    const r = await fetch(`${base}/api/cron/reminders`, {
      method: "POST",
      headers: { authorization: `Bearer ${process.env.MARKET_ADMIN_SECRET ?? ""}` },
      cache: "no-store",
    });
    if (!r.ok) throw new Error(`marketplace reminders: ${r.status}`);
    return NextResponse.json({ ok: true, status: r.status });
  } catch (err) {
    const message = err instanceof Error ? err.message : "reminders call failed";
    await opsAlert("[CRM] Marketplace reminders cron failed", [message]);
    return NextResponse.json({ ok: false, error: "reminders call failed" }, { status: 500 });
  }
}
