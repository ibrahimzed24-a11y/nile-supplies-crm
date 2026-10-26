import { NextResponse } from "next/server";
import { Resend } from "resend";
import { getUser } from "@/auth";
import { query } from "@/lib/db";
import { OPS_EMAIL, businessFrom, cleanEnv } from "@/lib/email";
import { suppressSend } from "@/lib/testmode";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";
export const maxDuration = 60;

// The attachment is fetched here, server-side, from these hosts only: a 4.9 MB PDF does not fit
// in a request body to this function, and an open fetch would let the route read any URL.
const ATTACHMENT_HOSTS = ["katteb.com", "nilesupplies.com", "public.blob.vercel-storage.com", "r2.dev"];
const MAX_ATTACHMENT_BYTES = 25 * 1024 * 1024;
const EMAIL = /^[^ @]+@[^ @]+[.][^ @]+$/;

function allowedHost(url: URL) {
  return url.protocol === "https:" && ATTACHMENT_HOSTS.some((h) => url.hostname === h || url.hostname.endsWith("." + h));
}

function fail(error: string, status = 400) {
  return NextResponse.json({ ok: false, error }, { status });
}

// Sends one buyer outreach email with a file attached, through the CRM's own Resend key.
// JSON body: { to, subject, html, text, attachment_url, filename, buyer_id? }. Signed-in staff only.
export async function POST(request: Request) {
  const user = await getUser();
  if (!user) return fail("Sign in first.", 401);

  const origin = request.headers.get("origin");
  if (origin && origin !== new URL(request.url).origin) return fail("Forbidden", 403);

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
  if (!EMAIL.test(to)) return fail("Invalid recipient.");
  if (!subject || !html || !text) return fail("subject, html and text are all required.");
  if (!filename) return fail("filename is required.");
  if (buyerId && !/^[0-9]{1,18}$/.test(buyerId)) return fail("Invalid buyer_id.");

  let source: URL;
  try {
    source = new URL(String(body.attachment_url ?? ""));
  } catch {
    return fail("Invalid attachment_url.");
  }
  if (!allowedHost(source)) return fail("attachment_url host is not allowed.");

  const key = cleanEnv(process.env.RESEND_API_KEY);
  if (!key) return fail("RESEND_API_KEY is not set", 500);

  const file = await fetch(source, { redirect: "follow" }).catch(() => null);
  if (!file || !file.ok) return fail("Could not download the attachment (" + (file?.status ?? "network error") + ").", 502);
  const content = Buffer.from(await file.arrayBuffer());
  if (content.length === 0) return fail("The attachment is empty.", 502);
  if (content.length > MAX_ATTACHMENT_BYTES) return fail("The attachment is too large.", 413);

  let result: { id: string | null; error: string | null };
  const suppressed = suppressSend(to, subject);
  if (suppressed) {
    result = suppressed;
  } else {
    try {
      const { data, error } = await new Resend(key).emails.send({
        from: businessFrom(),
        to,
        replyTo: OPS_EMAIL,
        subject,
        html,
        text,
        attachments: [{ filename, content }],
      });
      result = error
        ? { id: null, error: (error.name + " " + error.message).slice(0, 300) }
        : { id: data?.id ?? null, error: data?.id ? null : "Resend returned no message id" };
    } catch (err) {
      result = { id: null, error: (err instanceof Error ? err.message : String(err)).slice(0, 300) };
    }
  }

  // The log must not turn a sent email into a reported failure.
  let logged = true;
  try {
    await query(
      "INSERT INTO email_dispatches (kind, entity_type, entity_id, period, recipient, status, provider_id, error) VALUES ($1, $2, $3, $4, $5, $6, $7, $8)",
      [
        "buyer_outreach",
        "buyer",
        buyerId || "0",
        new Date().toISOString(),
        to,
        result.error ? "failed" : result.id?.startsWith("suppressed:") ? "suppressed" : "sent",
        result.id,
        result.error,
      ],
    );
  } catch (err) {
    logged = false;
    console.error("buyer_outreach log failed", err instanceof Error ? err.message : err);
  }

  if (result.error) return NextResponse.json({ ok: false, error: result.error, logged }, { status: 502 });
  return NextResponse.json({ ok: true, id: result.id, attachment: { filename, bytes: content.length }, logged });
}
