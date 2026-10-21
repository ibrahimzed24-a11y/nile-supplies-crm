import { Resend } from "resend";
import { query } from "@/lib/db";
import { suppressSend } from "@/lib/testmode";

export const OPS_EMAIL = "contact@nilesupplies.com";
// Every buyer and supplier email is sent from, and answered at, this one mailbox. nilesupplies.com
// must be verified in Resend. RESEND_FROM_EMAIL may only change the display name.
export const BUSINESS_FROM = "Nile Supplies <contact@nilesupplies.com>";
export const DEFAULT_FROM = BUSINESS_FROM;
// The business phones shown in supplier emails, with their Arabic labels.
export const BUSINESS_PHONES: [string, string][] = [
  ["هاتف مصر", "+20 120 345 5111"],
  ["هاتف المالديف", "+960 923 0264"],
];

export type DispatchKind = "weekly_qc" | "post_delivery" | "supplier_rfq" | "supplier_quote_link" | "quote_pi" | "supplier_po" | "inbound_quote";
export type SendResult = { id: string | null; error: string | null };
export type EmailAttachment = { filename: string; content: Buffer };
export type EmailOptions = {
  from?: string;
  attachments?: EmailAttachment[];
  // A call-to-action link shown as a button (HTML) and as a plain line (text).
  button?: { label: string; url: string };
  // "ar": right to left, with an Arabic footer carrying the business phones (supplier emails).
  lang?: "ar";
};
type Block = string | string[];

// Env values pasted into Vercel often carry a trailing newline, spaces or quotes.
export function cleanEnv(value: string | undefined) {
  return (value ?? "").trim().replace(/^["']+|["']+$/g, "").trim();
}

export function emailConfigured() {
  return cleanEnv(process.env.RESEND_API_KEY).length > 0;
}

// A sender whose address is not OPS_EMAIL is ignored, so no other mailbox can be used.
function senderOrDefault(value: string | undefined) {
  const from = cleanEnv(value);
  const address = (from.match(/<([^>]+)>/)?.[1] ?? from).trim().toLowerCase();
  return address === OPS_EMAIL ? from : BUSINESS_FROM;
}

export function businessFrom() {
  return senderOrDefault(process.env.RESEND_FROM_EMAIL);
}

const HTML_ENTITIES: Record<string, string> = { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" };

export function escapeHtml(s: string) {
  return s.replace(/[&<>"']/g, (c) => HTML_ENTITIES[c]);
}

export async function sendEmail(
  to: string,
  subject: string,
  heading: string,
  blocks: Block[],
  options: EmailOptions = {},
): Promise<SendResult> {
  const suppressed = suppressSend(to, subject);
  if (suppressed) return suppressed;
  const key = cleanEnv(process.env.RESEND_API_KEY);
  if (!key) return { id: null, error: "RESEND_API_KEY is not set" };
  const from = senderOrDefault(options.from || process.env.RESEND_FROM_EMAIL);
  const ar = options.lang === "ar";
  // \u2066...\u2069 keeps the address and the numbers in their own order inside Arabic text.
  const footer = ar
    ? [`نايل سبلايز · البريد الإلكتروني: \u2066${OPS_EMAIL}\u2069`, ...BUSINESS_PHONES.map(([label, number]) => `${label}: \u2066${number}\u2069`)].join("\n")
    : `Nile Supplies · ${OPS_EMAIL}`;
  const button = options.button
    ? `<p style="margin:20px 0"><a href="${escapeHtml(options.button.url)}" style="display:inline-block;background:#143d24;color:#ffffff;padding:10px 18px;border-radius:6px;text-decoration:none;font-weight:bold">${escapeHtml(options.button.label)}</a></p>`
    : "";
  const html = `<div${ar ? ' dir="rtl" lang="ar"' : ""} style="font-family:${ar ? "Tahoma," : ""}Arial,sans-serif;font-size:14px;line-height:1.6;color:#1f2a1f${ar ? ";text-align:right" : ""}">
<h2 style="font-family:${ar ? "Tahoma,Arial,sans-serif" : "Georgia,serif"};color:#143d24">${escapeHtml(heading)}</h2>
${blocks
  .map((b) =>
    Array.isArray(b)
      ? `<ul>${b.map((item) => `<li>${escapeHtml(item)}</li>`).join("")}</ul>`
      : `<p style="white-space:pre-wrap">${escapeHtml(b)}</p>`,
  )
  .join("\n")}
${button}
<p style="color:#6b6b6b;font-size:12px;white-space:pre-wrap">${escapeHtml(footer)}</p>
</div>`;
  const text = [
    heading,
    ...blocks.map((b) => (Array.isArray(b) ? b.map((item) => `- ${item}`).join("\n") : b)),
    ...(options.button ? [`${options.button.label}: ${options.button.url}`] : []),
    footer,
  ].join("\n\n");
  try {
    const { data, error } = await new Resend(key).emails.send({
      from,
      to,
      replyTo: OPS_EMAIL,
      subject,
      html,
      text,
      ...(options.attachments?.length ? { attachments: options.attachments } : {}),
    });
    if (error) return { id: null, error: `${error.name} ${error.message}`.slice(0, 300) };
    if (!data?.id) return { id: null, error: "Resend returned no message id" };
    return { id: data.id, error: null };
  } catch (err) {
    return { id: null, error: (err instanceof Error ? err.message : String(err)).slice(0, 300) };
  }
}

// Claims the (kind, record, period) slot BEFORE sending. Returns null when the email was already
// sent or is being sent by another run; only a previously failed send can be claimed again.
export async function claimDispatch(
  kind: DispatchKind,
  entityType: "inquiry" | "order",
  entityId: string,
  period: string,
  recipient: string,
): Promise<string | null> {
  const rows = await query<{ id: string }>(
    "INSERT INTO email_dispatches (kind, entity_type, entity_id, period, recipient) VALUES ($1, $2, $3, $4, $5) " +
      "ON CONFLICT (kind, entity_type, entity_id, period) DO UPDATE SET status = 'pending', error = NULL, " +
      "recipient = EXCLUDED.recipient, attempts = email_dispatches.attempts + 1, updated_at = now() " +
      "WHERE email_dispatches.status = 'failed' RETURNING id",
    [kind, entityType, entityId, period, recipient],
  );
  return rows[0]?.id ?? null;
}

export async function finishDispatch(id: string, result: SendResult) {
  await query("UPDATE email_dispatches SET status = $2, provider_id = $3, error = $4, updated_at = now() WHERE id = $1", [
    id,
    result.error ? "failed" : result.id?.startsWith("suppressed:") ? "suppressed" : "sent",
    result.id,
    result.error,
  ]);
}

// The latest state of one dispatch slot, for retries and status displays.
export async function dispatchStatus(kind: DispatchKind, entityType: "inquiry" | "order", entityId: string, period: string) {
  const rows = await query<{ status: string; error: string | null; attempts: number; updated_at: Date }>(
    "SELECT status, error, attempts, updated_at FROM email_dispatches WHERE kind = $1 AND entity_type = $2 AND entity_id = $3 AND period = $4",
    [kind, entityType, entityId, period],
  );
  return rows[0] ?? null;
}
