import { NextResponse } from "next/server";
import { getUser } from "@/auth";
import { audit } from "@/lib/audit";
import { allowedHost, sendOutreach } from "@/lib/outreach-send";
import { allowHit } from "@/lib/rate-limit";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";
export const maxDuration = 60;

const EMAIL = /^[^ @]+@[^ @]+[.][^ @]+$/;
const IDEMPOTENCY_KEY = /^[A-Za-z0-9:._-]{8,200}$/;
// Resend allows a few requests a second per key; 60 a minute per staff member keeps a batch well
// inside that and stops a runaway script.
const SENDS_PER_MINUTE = 60;

function fail(error: string, status = 400) {
  return NextResponse.json({ ok: false, error }, { status });
}

// Sends one buyer outreach email with a file attached, through the CRM's own Resend key.
// JSON body: { to, subject, html, text, attachment_url, filename, buyer_id? }. Signed-in staff only.
// Optional Idempotency-Key header (or idempotency_key in the body): a repeat with the same key, or
// the same email to the same inbox without a key, returns the first result with replayed: true.
export async function POST(request: Request) {
  const user = await getUser();
  if (!user) return fail("Sign in first.", 401);

  const origin = request.headers.get("origin");
  if (origin && origin !== new URL(request.url).origin) return fail("Forbidden", 403);

  if (!(await allowHit("outreach_send", user.email.toLowerCase(), SENDS_PER_MINUTE, 60))) {
    await audit({ actor: user.email, action: "outreach.send", outcome: "refused", detail: { reason: "rate_limited" } });
    return NextResponse.json({ ok: false, error: "Too many sends this minute; wait and try again." }, { status: 429, headers: { "Retry-After": "60" } });
  }

  let body: Record<string, unknown>;
  try {
    body = await request.json();
  } catch {
    return fail("Expected a JSON body.");
  }
  const to = String(body.to ?? "").trim().toLowerCase();
  const subject = String(body.subject ?? "").trim();
  const html = String(body.html ?? "");
  const text = String(body.text ?? "");
  const filename = String(body.filename ?? "").trim().replace(/[^A-Za-z0-9._ -]+/g, "_");
  const buyerId = body.buyer_id == null ? "" : String(body.buyer_id);
  const callerKey = (request.headers.get("idempotency-key") ?? String(body.idempotency_key ?? "")).trim();
  if (!EMAIL.test(to)) return fail("Invalid recipient.");
  if (!subject || !html || !text) return fail("subject, html and text are all required.");
  if (!filename) return fail("filename is required.");
  if (buyerId && !/^[0-9]{1,18}$/.test(buyerId)) return fail("Invalid buyer_id.");
  if (callerKey && !IDEMPOTENCY_KEY.test(callerKey)) return fail("Invalid Idempotency-Key (8-200 of A-Z a-z 0-9 : . _ -).");

  let source: URL;
  try {
    source = new URL(String(body.attachment_url ?? ""));
  } catch {
    return fail("Invalid attachment_url.");
  }
  if (!allowedHost(source)) return fail("attachment_url host is not allowed.");

  try {
    const outcome = await sendOutreach({ to, subject, html, text, attachmentUrl: source, filename, buyerId: buyerId || null, callerKey, actor: user.email });
    if (!outcome.ok) return NextResponse.json({ ok: false, error: outcome.error, dispatch_id: outcome.dispatchId ?? null }, { status: outcome.status });
    return NextResponse.json({
      ok: true,
      id: outcome.id,
      replayed: outcome.replayed,
      dispatch_id: outcome.dispatchId,
      attachment: outcome.attachment,
      logged: outcome.logged,
    });
  } catch (err) {
    // The database was unreachable before anything was sent: safe to retry with the same key.
    console.error("outreach send failed", err instanceof Error ? err.message : String(err));
    await audit({ actor: user.email, action: "outreach.send", outcome: "error", detail: { stage: "claim" } });
    return fail("The send could not be started; nothing was sent. Try again.", 503);
  }
}
