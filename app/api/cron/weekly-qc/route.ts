import { NextResponse } from "next/server";
import { cronUnauthorized } from "@/lib/cron";
import { emailConfigured } from "@/lib/email";
import { runWeeklyQc } from "@/lib/automation";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";
export const maxDuration = 60;

// Vercel Cron, Mondays 08:00 UTC (vercel.json). SOP-03 weekly supplier QC emails.
export async function GET(request: Request) {
  const denied = cronUnauthorized(request);
  if (denied) return denied;
  if (!emailConfigured()) {
    return NextResponse.json({ ok: false, error: "RESEND_API_KEY is not configured; nothing was sent." }, { status: 503 });
  }
  try {
    const summary = await runWeeklyQc();
    return NextResponse.json({ ok: summary.failed === 0, ...summary });
  } catch (err) {
    console.error("cron weekly-qc failed", err instanceof Error ? err.message : String(err));
    return NextResponse.json({ ok: false, error: "Weekly QC run failed." }, { status: 500 });
  }
}
