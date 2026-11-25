import { NextResponse } from "next/server";
import { ensureOutreachSchema } from "@/lib/buyer-outreach";
import { query } from "@/lib/db";
import { tokenOk } from "@/lib/outreach-token";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

// Token-protected read of buyer replies and email status counts. GET ?since=ISO-time&limit=50
export async function GET(request: Request) {
  if (!tokenOk(request)) return NextResponse.json({ ok: false, error: "Unauthorized" }, { status: 401 });
  await ensureOutreachSchema();
  const url = new URL(request.url);
  const since = url.searchParams.get("since");
  const limit = Math.min(200, Math.max(1, Number(url.searchParams.get("limit") ?? 50) || 50));
  const sinceTs = since && !Number.isNaN(Date.parse(since)) ? new Date(since).toISOString() : "1970-01-01T00:00:00Z";
  const replies = await query(
    "SELECT r.id::text, r.buyer_id::text AS crm_id, b.company_name, b.contact_name, r.from_address, r.subject, r.body, r.is_stop, r.received_at FROM buyer_replies r LEFT JOIN buyers b ON b.id = r.buyer_id WHERE r.received_at > $1 ORDER BY r.received_at DESC LIMIT $2",
    [sinceTs, limit],
  );
  const status = await query("SELECT coalesce(email_status,'none') AS email_status, count(*)::int AS n FROM buyers GROUP BY 1 ORDER BY 1");
  return NextResponse.json({ ok: true, replies, status_counts: status }, { headers: { "Cache-Control": "no-store" } });
}
