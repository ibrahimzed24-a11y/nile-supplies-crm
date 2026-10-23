import { NextResponse } from "next/server";
import { cronUnauthorized } from "@/lib/cron";
import { emailConfigured } from "@/lib/email";
import { opsAlert } from "@/lib/ops";
import { runPostDeliveryChecks } from "@/lib/automation";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";
export const maxDuration = 60;

// Vercel Cron, daily 10:00 UTC (vercel.json). SOP-07 post-delivery check, once per order.
export async function GET(request: Request) {
  const denied = cronUnauthorized(request);
  if (denied) return denied;
  if (!emailConfigured()) {
    return NextResponse.json({ ok: false, error: "RESEND_API_KEY is not configured; nothing was sent." }, { status: 503 });
  }
  try {
    const summary = await runPostDeliveryChecks();
    if (summary.failed > 0) {
      await opsAlert(`[CRM] Post-delivery: ${summary.failed} email(s) could not be sent`, summary.errors.slice(0, 10));
    }
    return NextResponse.json({ ok: summary.failed === 0, ...summary });
  } catch (err) {
    const message = err instanceof Error ? err.message : String(err);
    console.error("cron post-delivery failed", message);
    await opsAlert("[CRM] Post-delivery cron crashed", [message]);
    return NextResponse.json({ ok: false, error: "Post-delivery run failed." }, { status: 500 });
  }
}
