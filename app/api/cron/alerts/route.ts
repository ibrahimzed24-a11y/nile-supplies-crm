import { NextResponse } from "next/server";
import { cronUnauthorized } from "@/lib/cron";
import { opsAlert } from "@/lib/ops";
import { logWorkflow, refreshAlerts } from "@/lib/workflows";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

// Daily: recomputes the SLA, certification, supplier-coverage and logistics alerts shown on the
// dashboard. It stores alerts only and sends no email.
export async function GET(request: Request) {
  const denied = cronUnauthorized(request);
  if (denied) return denied;
  try {
    const result = await refreshAlerts("cron");
    return NextResponse.json({ ok: true, ...result });
  } catch (err) {
    const message = err instanceof Error ? err.message : "alert refresh failed";
    await logWorkflow("sla_tracking", "failed", "Cron alert refresh: " + message);
    await opsAlert("[CRM] Alert refresh cron crashed", [message]);
    return NextResponse.json({ ok: false, error: "alert refresh failed" }, { status: 500 });
  }
}
