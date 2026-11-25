import { NextResponse } from "next/server";
import { sendBatch } from "@/lib/buyer-outreach";
import { tokenOk } from "@/lib/outreach-token";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";
export const maxDuration = 60;

// Token-protected batch send for the outreach agent. Authorization: Bearer OUTREACH_API_TOKEN.
// Body: { crm_ids: number[] (max 40), campaign: string, subject, text (blank lines between paragraphs; {{greeting}} {{first_name}} {{resort}} allowed),
//         html? , execute?: boolean (default false = dry run), include_contacted?: boolean (default false), stage?: string }
// Skips test/duplicate rows and anyone marked bounced, complained, stop or replied. One send per buyer per campaign.
export async function POST(request: Request) {
  if (!tokenOk(request)) return NextResponse.json({ ok: false, error: "Unauthorized" }, { status: 401 });
  let b: Record<string, unknown>;
  try { b = await request.json(); } catch { return NextResponse.json({ ok: false, error: "Expected JSON" }, { status: 400 }); }
  const ids = Array.isArray(b.crm_ids) ? [...new Set(b.crm_ids.map(Number).filter((n) => Number.isInteger(n) && n > 0))] : [];
  const campaign = String(b.campaign ?? "").trim();
  const subject = String(b.subject ?? "").trim();
  const text = String(b.text ?? "").trim();
  if (!ids.length || ids.length > 40) return NextResponse.json({ ok: false, error: "crm_ids: 1 to 40 ids." }, { status: 400 });
  if (!/^[A-Za-z0-9._-]{3,60}$/.test(campaign)) return NextResponse.json({ ok: false, error: "campaign: 3-60 chars of A-Z a-z 0-9 . _ -" }, { status: 400 });
  if (!subject || !text) return NextResponse.json({ ok: false, error: "subject and text are required." }, { status: 400 });
  try {
    const out = await sendBatch({
      ids, campaign, subject, text, html: b.html ? String(b.html) : undefined, execute: b.execute === true,
      includeContacted: b.include_contacted === true, stage: String(b.stage ?? "Outreach - Email 1 Sent").slice(0, 80), actor: "outreach-agent",
    });
    return NextResponse.json({ ok: true, ...out });
  } catch (err) {
    console.error("outreach batch failed", err instanceof Error ? err.message : String(err));
    return NextResponse.json({ ok: false, error: "Batch failed; check results before retrying (sends are idempotent per campaign)." }, { status: 500 });
  }
}
