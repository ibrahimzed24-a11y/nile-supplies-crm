import { NextResponse } from "next/server";
import { cronUnauthorized } from "@/lib/cron";
import { emailConfigured } from "@/lib/email";
import { opsAlert } from "@/lib/ops";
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
    // Failed sends are retried by hand from the order page; the ops mailbox hears about them now.
    if (summary.failed > 0) {
      await opsAlert(`[CRM] Weekly QC: ${summary.failed} email(s) could not be sent`, summary.errors.slice(0, 10));
    }
    return NextResponse.json({ ok: summary.failed === 0, ...summary });
  } catch (err) {
    const message = err instanceof Error ? err.message : String(err);
    console.error("cron weekly-qc failed", message);
    await opsAlert("[CRM] Weekly QC cron crashed", [message]);
    return NextResponse.json({ ok: false, error: "Weekly QC run failed." }, { status: 500 });
  }
}
