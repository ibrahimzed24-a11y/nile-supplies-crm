import { createHash } from "node:crypto";
import { Resend } from "resend";
import { audit } from "@/lib/audit";
import { query } from "@/lib/db";
import { OPS_EMAIL, businessFrom, cleanEnv } from "@/lib/email";
import { RetryableError, withRetry } from "@/lib/retry";
import { suppressSend } from "@/lib/testmode";

// Buyer outreach with an attachment, as a service: app/api/outreach/send parses HTTP and checks
// access, this module owns the download, the send and the log. Every send first claims a row in
// email_dispatches by its idempotency key, so a double click, a client retry or a re-run of a batch
// never emails the same person twice; Resend gets the same key, so a retry after a dropped
// connection is also deduplicated on their side.

// The attachment is fetched here, server-side, from these hosts only: a 4.9 MB PDF does not fit
// in a request body to this function, and an open fetch would let the route read any URL.
export const ATTACHMENT_HOSTS = ["katteb.com", "nilesupplies.com", "public.blob.vercel-storage.com", "r2.dev"];
export const MAX_ATTACHMENT_BYTES = 25 * 1024 * 1024;
const ATTACHMENT_TTL_MS = 10 * 60 * 1000;
// A claim still pending after this long belongs to a send that crashed, and may be taken over.
const STALE_PENDING_MINUTES = 10;

export function allowedHost(url: URL) {
  return url.protocol === "https:" && ATTACHMENT_HOSTS.some((h) => url.hostname === h || url.hostname.endsWith("." + h));
}

// One key per (recipient, subject, file) unless the caller supplies its own: the same email to the
// same inbox is sent once. A caller that really means a second copy passes a new Idempotency-Key.
export function dispatchKey(to: string, subject: string, attachmentUrl: string, filename: string, callerKey: string) {
  const basis = callerKey ? "caller:" + callerKey : ["auto", to.toLowerCase(), subject, attachmentUrl, filename].join("\n");
  return "buyer_outreach:" + createHash("sha256").update(basis).digest("hex").slice(0, 40);
}

class AttachmentError extends Error {
  constructor(message: string, readonly status: number) {
    super(message);
  }
}

// Cache-aside for the attachment: a batch sends the same catalogue many times in a row, so a warm
// function instance downloads it once per TTL instead of once per email. One entry, keyed by URL.
let cachedAttachment: { url: string; content: Buffer; at: number } | null = null;

export async function loadAttachment(url: URL): Promise<Buffer> {
  const key = url.toString();
  if (cachedAttachment && cachedAttachment.url === key && Date.now() - cachedAttachment.at < ATTACHMENT_TTL_MS) {
    return cachedAttachment.content;
  }
  const content = await withRetry(
    async () => {
      const res = await fetch(url, { redirect: "follow" }).catch(() => {
        throw new RetryableError("network error");
      });
      if (res.status === 429 || res.status >= 500) throw new RetryableError(`HTTP ${res.status}`);
      if (!res.ok) throw new AttachmentError(`Could not download the attachment (${res.status}).`, 502);
      const declared = Number(res.headers.get("content-length") ?? 0);
      if (declared > MAX_ATTACHMENT_BYTES) throw new AttachmentError("The attachment is too large.", 413);
      return Buffer.from(await res.arrayBuffer());
    },
    { attempts: 3, baseMs: 500, maxMs: 3000 },
  ).catch((err) => {
    if (err instanceof AttachmentError) throw err;
    throw new AttachmentError(`Could not download the attachment (${err instanceof Error ? err.message : "network error"}).`, 502);
  });
  if (content.length === 0) throw new AttachmentError("The attachment is empty.", 502);
  if (content.length > MAX_ATTACHMENT_BYTES) throw new AttachmentError("The attachment is too large.", 413);
  cachedAttachment = { url: key, content, at: Date.now() };
  return content;
}

type ResendError = { name: string; message: string; statusCode?: number | null };

function transient(error: ResendError) {
  const code = error.statusCode ?? 0;
  return code === 429 || code >= 500 || ["rate_limit_exceeded", "application_error", "internal_server_error"].includes(error.name);
}

export type OutreachRequest = {
  to: string;
  subject: string;
  html: string;
  text: string;
  attachmentUrl: URL;
  filename: string;
  buyerId: string | null;
  callerKey: string;
  actor: string;
};

export type OutreachOutcome =
  | { ok: true; id: string | null; replayed: boolean; dispatchId: string; attachment: { filename: string; bytes: number } | null; logged: boolean }
  | { ok: false; status: number; error: string; dispatchId?: string };

type Claim = { id: string; status: string; provider_id: string | null; error: string | null; claimed: boolean };

async function claim(req: OutreachRequest, key: string): Promise<Claim> {
  const rows = await query<Claim>(
    "WITH ins AS (INSERT INTO email_dispatches (kind, entity_type, entity_id, period, recipient, idempotency_key, created_by) " +
      "VALUES ('buyer_outreach', 'buyer', $1, $2, $3, $2, $4) " +
      "ON CONFLICT (idempotency_key) WHERE idempotency_key IS NOT NULL DO UPDATE SET status = 'pending', error = NULL, " +
      "attempts = email_dispatches.attempts + 1, created_by = EXCLUDED.created_by, updated_at = now() " +
      "WHERE email_dispatches.status = 'failed' OR (email_dispatches.status = 'pending' AND email_dispatches.updated_at < now() - ($5 || ' minutes')::interval) " +
      "RETURNING id::text, status, provider_id, error, true AS claimed) " +
      "SELECT * FROM ins UNION ALL SELECT id::text, status, provider_id, error, false FROM email_dispatches WHERE idempotency_key = $2 AND NOT EXISTS (SELECT 1 FROM ins)",
    [req.buyerId ?? "0", key, req.to, req.actor, String(STALE_PENDING_MINUTES)],
  );
  return rows[0];
}

async function finish(dispatchId: string, status: "sent" | "failed" | "suppressed", providerId: string | null, error: string | null) {
  await query("UPDATE email_dispatches SET status = $2, provider_id = $3, error = $4, updated_at = now() WHERE id = $1", [
    dispatchId,
    status,
    providerId,
    error,
  ]);
}

export async function sendOutreach(req: OutreachRequest): Promise<OutreachOutcome> {
  const key = dispatchKey(req.to, req.subject, req.attachmentUrl.toString(), req.filename, req.callerKey);
  const resendKey = cleanEnv(process.env.RESEND_API_KEY);
  if (!resendKey) return { ok: false, status: 500, error: "RESEND_API_KEY is not set" };

  const slot = await claim(req, key);
  const base = { actor: req.actor, action: "outreach.send", entityType: "buyer", entityId: req.buyerId };
  if (!slot.claimed) {
    if (slot.status === "sent" || slot.status === "suppressed") {
      await audit({ ...base, outcome: "refused", detail: { reason: "duplicate", dispatch: slot.id, recipient: req.to } });
      return { ok: true, id: slot.provider_id, replayed: true, dispatchId: slot.id, attachment: null, logged: true };
    }
    return { ok: false, status: 409, error: "This email is already being sent; try again in a few minutes.", dispatchId: slot.id };
  }

  let content: Buffer;
  try {
    content = await loadAttachment(req.attachmentUrl);
  } catch (err) {
    const status = err instanceof AttachmentError ? err.status : 502;
    const message = err instanceof Error ? err.message : String(err);
    await finish(slot.id, "failed", null, message.slice(0, 300)).catch(() => undefined);
    await audit({ ...base, outcome: "error", detail: { stage: "attachment", error: message, dispatch: slot.id } });
    return { ok: false, status, error: message, dispatchId: slot.id };
  }

  let providerId: string | null = null;
  let error: string | null = null;
  const suppressed = suppressSend(req.to, req.subject);
  if (suppressed) {
    providerId = suppressed.id;
  } else {
    const resend = new Resend(resendKey);
    try {
      providerId = await withRetry(
        async () => {
          const { data, error: sendError } = await resend.emails.send(
            {
              from: businessFrom(),
              to: req.to,
              replyTo: OPS_EMAIL,
              subject: req.subject,
              html: req.html,
              text: req.text,
              attachments: [{ filename: req.filename, content }],
            },
            { idempotencyKey: key },
          );
          if (sendError) {
            const message = `${sendError.name} ${sendError.message}`.slice(0, 300);
            throw transient(sendError as ResendError) ? new RetryableError(message) : new Error(message);
          }
          if (!data?.id) throw new Error("Resend returned no message id");
          return data.id;
        },
        { attempts: 3, baseMs: 800, maxMs: 5000, retryable: (err) => err instanceof RetryableError || (err instanceof TypeError) },
      );
    } catch (err) {
      error = (err instanceof Error ? err.message : String(err)).slice(0, 300);
    }
  }

  const status = error ? "failed" : providerId?.startsWith("suppressed:") ? "suppressed" : "sent";
  // The log must not turn a sent email into a reported failure.
  let logged = true;
  try {
    await finish(slot.id, status, providerId, error);
    if (status === "sent" && req.buyerId) {
      await query("INSERT INTO activities (entity_type, entity_id, note, created_by) VALUES ('buyer', $1, $2, $3)", [
        req.buyerId,
        `Email with attachment ${req.filename} sent to ${req.to} via Resend (${providerId}): "${req.subject}"`.slice(0, 1000),
        req.actor,
      ]);
    }
  } catch (err) {
    logged = false;
    console.error("buyer_outreach log failed", err instanceof Error ? err.message : err);
  }
  await audit({ ...base, outcome: error ? "error" : "ok", detail: { status, dispatch: slot.id, recipient: req.to, bytes: content.length, error } });

  if (error) return { ok: false, status: 502, error, dispatchId: slot.id };
  return { ok: true, id: providerId, replayed: false, dispatchId: slot.id, attachment: { filename: req.filename, bytes: content.length }, logged };
}
