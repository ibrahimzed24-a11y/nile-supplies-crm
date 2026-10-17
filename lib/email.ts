import { Resend } from "resend";
import { query } from "@/lib/db";

export const OPS_EMAIL = "contact@nilesupplies.com";
export const DEFAULT_FROM = "Nile Supplies <onboarding@resend.dev>";

export type DispatchKind = "weekly_qc" | "post_delivery" | "supplier_rfq";
export type SendResult = { id: string | null; error: string | null };
type Block = string | string[];

// Env values pasted into Vercel often carry a trailing newline, spaces or quotes.
export function cleanEnv(value: string | undefined) {
  return (value ?? "").trim().replace(/^["']+|["']+$/g, "").trim();
}

export function emailConfigured() {
  return cleanEnv(process.env.RESEND_API_KEY).length > 0;
}

const HTML_ENTITIES: Record<string, string> = { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" };

export function escapeHtml(s: string) {
  return s.replace(/[&<>"']/g, (c) => HTML_ENTITIES[c]);
}

export async function sendEmail(to: string, subject: string, heading: string, blocks: Block[]): Promise<SendResult> {
  const key = cleanEnv(process.env.RESEND_API_KEY);
  if (!key) return { id: null, error: "RESEND_API_KEY is not set" };
  const from = cleanEnv(process.env.RESEND_FROM_EMAIL) || DEFAULT_FROM;
  const footer = `Nile Supplies · ${OPS_EMAIL}`;
  const html = `<div style="font-family:Arial,sans-serif;font-size:14px;line-height:1.6;color:#1f2a1f">
<h2 style="font-family:Georgia,serif;color:#143d24">${escapeHtml(heading)}</h2>
${blocks
  .map((b) =>
    Array.isArray(b)
      ? `<ul>${b.map((item) => `<li>${escapeHtml(item)}</li>`).join("")}</ul>`
      : `<p style="white-space:pre-wrap">${escapeHtml(b)}</p>`,
  )
  .join("\n")}
<p style="color:#6b6b6b;font-size:12px">${escapeHtml(footer)}</p>
</div>`;
  const text = [heading, ...blocks.map((b) => (Array.isArray(b) ? b.map((item) => `- ${item}`).join("\n") : b)), footer].join("\n\n");
  try {
    const { data, error } = await new Resend(key).emails.send({ from, to, replyTo: OPS_EMAIL, subject, html, text });
    if (error) return { id: null, error: `${error.name} ${error.message}` };
    if (!data?.id) return { id: null, error: "Resend returned no message id" };
    return { id: data.id, error: null };
  } catch (err) {
    return { id: null, error: err instanceof Error ? err.message : String(err) };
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
    result.error ? "failed" : "sent",
    result.id,
    result.error,
  ]);
}
