import { Resend } from "resend";
import { cleanEnv } from "@/lib/email";
import { markEmailStatus } from "@/lib/buyer-outreach";
import { processInboundEmail } from "@/lib/inbound";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";
export const maxDuration = 60;

type WebhookEvent = { type?: string; data?: { email_id?: unknown; to?: unknown } };

const reply = (status: number, body: Record<string, unknown>) =>
  Response.json(body, { status, headers: { "Cache-Control": "no-store" } });

// Resend email.received webhook. The signature is verified on the raw body before anything is read
// or stored; the email itself is then fetched from Resend by id, never trusted from the payload.
export async function POST(request: Request) {
  const secret = cleanEnv(process.env.RESEND_WEBHOOK_SECRET);
  const key = cleanEnv(process.env.RESEND_API_KEY);
  if (!secret || !key) {
    console.error("inbound: RESEND_WEBHOOK_SECRET or RESEND_API_KEY is not set");
    return reply(503, { ok: false, error: "Inbound email is not configured." });
  }

  const payload = await request.text();
  const id = request.headers.get("svix-id");
  const timestamp = request.headers.get("svix-timestamp");
  const signature = request.headers.get("svix-signature");
  if (!id || !timestamp || !signature) return reply(400, { ok: false, error: "Missing webhook signature." });

  const resend = new Resend(key);
  let event: WebhookEvent;
  try {
    event = (await resend.webhooks.verify({ payload, headers: { id, timestamp, signature }, webhookSecret: secret })) as unknown as WebhookEvent;
  } catch {
    return reply(401, { ok: false, error: "Invalid webhook signature." });
  }

  if (event?.type === "email.bounced" || event?.type === "email.complained") {
    const to = Array.isArray(event.data?.to) ? (event.data?.to as unknown[]) : [];
    let n = 0;
    for (const t of to) n += await markEmailStatus(String(t).match(/<([^>]+)>/)?.[1] ?? String(t), event.type === "email.bounced" ? "bounced" : "complained", `Resend event ${event.type}`);
    return reply(200, { ok: true, marked: n });
  }
  if (event?.type !== "email.received") return reply(200, { ok: true, ignored: String(event?.type ?? "unknown") });
  const emailId = typeof event.data?.email_id === "string" ? event.data.email_id.trim() : "";
  if (!/^[0-9a-zA-Z_-]{8,64}$/.test(emailId)) return reply(400, { ok: false, error: "Missing email_id." });

  try {
    const outcome = await processInboundEmail(resend, emailId, id);
    return reply(200, { ok: true, status: outcome.status });
  } catch (err) {
    // A 5xx makes Resend retry; the claim in inbound_emails and the dispatch slot keep retries from sending twice.
    console.error("inbound: processing failed", err instanceof Error ? err.message : String(err));
    return reply(500, { ok: false, error: "Processing failed; it will be retried." });
  }
}
