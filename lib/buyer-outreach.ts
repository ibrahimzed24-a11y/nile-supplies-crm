import { createHash } from "node:crypto";
import { Resend } from "resend";
import { audit } from "@/lib/audit";
import { query } from "@/lib/db";
import { OPS_EMAIL, cleanEnv, escapeHtml } from "@/lib/email";
import { suppressSend } from "@/lib/testmode";

// Cold outreach to buyers, sent and tracked in one place: ibrahim@nilesupplies.com through Resend, Reply-To
// contact@, replies and bounces come back through /api/inbound and are stored here.
export const OUTREACH_FROM = "Ibrahim Zid | Nile Supplies <ibrahim@nilesupplies.com>";
const BLOCKED = ["bounced", "complained", "stop", "replied"];
export const STOP_RE = /\b(stop|unsubscribe|remove me|remove us|do not (e-?mail|contact)|don'?t (e-?mail|contact)|no more (e-?mails|messages))\b/i;

let ready: Promise<void> | null = null;
export function ensureOutreachSchema() {
  ready ??= (async () => {
    await query("ALTER TABLE buyers ADD COLUMN IF NOT EXISTS email_status TEXT");
    await query(
      "CREATE TABLE IF NOT EXISTS buyer_replies (id BIGSERIAL PRIMARY KEY, buyer_id BIGINT REFERENCES buyers(id) ON DELETE SET NULL, " +
        "from_address TEXT NOT NULL, subject TEXT, body TEXT, resend_email_id TEXT UNIQUE, is_stop BOOLEAN NOT NULL DEFAULT false, " +
        "received_at TIMESTAMPTZ NOT NULL DEFAULT now())",
    );
  })().catch((e) => {
    ready = null;
    throw e;
  });
  return ready;
}

function fill(template: string, vars: Record<string, string>) {
  return template.replace(/\{\{\s*(\w+)\s*\}\}/g, (_, k) => vars[k] ?? "");
}

// Plain text with blank lines between paragraphs becomes spaced HTML paragraphs; lines starting "- " become lists.
export function textToHtml(text: string) {
  const blocks = text.replace(/\r/g, "").trim().split(/\n{2,}/);
  const body = blocks
    .map((b) => {
      const lines = b.split("\n");
      if (lines.every((l) => /^\s*[-*] /.test(l))) {
        return `<ul style="margin:0 0 16px 20px;padding:0">${lines.map((l) => `<li style="margin:0 0 6px">${escapeHtml(l.replace(/^\s*[-*] /, ""))}</li>`).join("")}</ul>`;
      }
      return `<p style="margin:0 0 16px">${lines.map(escapeHtml).join("<br>")}</p>`;
    })
    .join("\n");
  return `<div style="font-family:Arial,sans-serif;font-size:14px;line-height:1.6;color:#1f2a1f">\n${body}\n</div>`;
}

export type BatchInput = { ids: number[]; campaign: string; subject: string; text: string; html?: string; execute: boolean; includeContacted: boolean; stage: string; actor: string };
type Buyer = { id: string; company_name: string; contact_name: string | null; email: string | null; is_test: boolean; duplicate_of: string | null; email_status: string | null; outreach_status: string | null };

export function firstName(name: string | null) {
  const n = (name ?? "").trim();
  if (!n || /test|team|reservation|info|sales|manager|desk|office|mailbox/i.test(n)) return "";
  return n.replace(/^(mr|mrs|ms|dr)\.?\s+/i, "").split(/\s+/)[0];
}

// Resend free plan: 100 emails per UTC day and 3,000 per month, counting emails sent AND received. Keep a reserve for
// replies, system emails and quotes; override with OUTREACH_DAILY_CAP (max outreach sends per UTC day) if the plan changes.
export async function outreachAllowance() {
  const day = Number(cleanEnv(process.env.OUTREACH_DAILY_CAP)) || 70;
  const rows = await query<{ sent_day: number; recv_day: number; used_month: number }>(
    "SELECT (SELECT count(*)::int FROM email_dispatches WHERE status IN ('sent','pending') AND created_at >= date_trunc('day', now() AT TIME ZONE 'UTC') AT TIME ZONE 'UTC') AS sent_day, " +
      "(SELECT count(*)::int FROM inbound_emails WHERE received_at >= date_trunc('day', now() AT TIME ZONE 'UTC') AT TIME ZONE 'UTC') AS recv_day, " +
      "((SELECT count(*)::int FROM email_dispatches WHERE status IN ('sent','pending') AND created_at >= date_trunc('month', now() AT TIME ZONE 'UTC') AT TIME ZONE 'UTC') + " +
      "(SELECT count(*)::int FROM inbound_emails WHERE received_at >= date_trunc('month', now() AT TIME ZONE 'UTC') AT TIME ZONE 'UTC')) AS used_month",
  );
  const r = rows[0];
  const byDay = Math.min(day - r.sent_day, 100 - 15 - r.sent_day - r.recv_day);
  const byMonth = 3000 - 150 - r.used_month;
  return { allowed: Math.max(0, Math.min(byDay, byMonth)), sent_today: r.sent_day, received_today: r.recv_day, used_this_month: r.used_month, daily_limit: 100, monthly_limit: 3000 };
}

export async function sendBatch(input: BatchInput) {
  await ensureOutreachSchema();
  const quota = await outreachAllowance();
  let budget = quota.allowed;
  const key = cleanEnv(process.env.RESEND_API_KEY);
  const rows = await query<Buyer>(
    "SELECT id::text, company_name, contact_name, email, is_test, duplicate_of::text, email_status, outreach_status FROM buyers WHERE id = ANY($1::bigint[])",
    [input.ids],
  );
  const byId = new Map(rows.map((r) => [Number(r.id), r]));
  const results: { crm_id: number; result: string; detail?: string }[] = [];
  const resend = key ? new Resend(key) : null;
  for (const id of input.ids) {
    const b = byId.get(id);
    const skip = (why: string) => results.push({ crm_id: id, result: "skipped", detail: why });
    if (!b) { skip("no such buyer"); continue; }
    const email = (b.email ?? "").trim().toLowerCase();
    if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)) { skip("no valid email"); continue; }
    if (b.is_test || b.duplicate_of) { skip("test or duplicate row"); continue; }
    if (b.email_status && BLOCKED.includes(b.email_status)) { skip(`email_status ${b.email_status}`); continue; }
    if (!input.includeContacted && (b.outreach_status ?? "").startsWith("Outreach - Email")) { skip("already contacted"); continue; }
    const fn = firstName(b.contact_name);
    const vars = { first_name: fn, greeting: fn ? `Hello ${fn},` : "Hello,", resort: b.company_name, company: b.company_name };
    const subject = fill(input.subject, vars);
    const text = fill(input.text, vars) + `\n\nIf you would rather not hear from us, just reply STOP and we will not email you again.\n\nNile Supplies | ${OPS_EMAIL}`;
    const html = (input.html ? fill(input.html, vars) : textToHtml(fill(input.text, vars))) +
      `\n<div style="font-family:Arial,sans-serif;font-size:12px;line-height:1.6;color:#6b6b6b"><p style="margin:0 0 8px">If you would rather not hear from us, just reply STOP and we will not email you again.</p><p style="margin:0">Nile Supplies | ${OPS_EMAIL}</p></div>`;
    if (budget <= 0) { results.push({ crm_id: id, result: "deferred", detail: "daily/monthly Resend free-plan cap; resend this id after 00:00 UTC" }); continue; }
    if (!input.execute) { budget--; results.push({ crm_id: id, result: "would_send", detail: email }); continue; }
    budget--;
    if (!resend) { results.push({ crm_id: id, result: "error", detail: "RESEND_API_KEY is not set" }); continue; }
    const idem = "buyer_outreach:" + createHash("sha256").update(["campaign", input.campaign, id].join("\n")).digest("hex").slice(0, 40);
    const claimed = await query<{ id: string }>(
      "INSERT INTO email_dispatches (kind, entity_type, entity_id, period, recipient, idempotency_key, created_by) VALUES ('buyer_outreach','buyer',$1,$2,$3,$2,$4) " +
        "ON CONFLICT (idempotency_key) WHERE idempotency_key IS NOT NULL DO UPDATE SET status='pending', error=NULL, attempts=email_dispatches.attempts+1, updated_at=now() " +
        "WHERE email_dispatches.status='failed' RETURNING id::text",
      [String(id), idem, email, input.actor],
    );
    if (!claimed[0]) { skip("already sent or in progress for this campaign"); continue; }
    let providerId: string | null = suppressSend(email, subject)?.id ?? null;
    let error: string | null = null;
    if (!providerId) {
      try {
        const { data, error: e } = await resend.emails.send(
          {
            from: OUTREACH_FROM, to: email, replyTo: OPS_EMAIL, subject, html, text,
            headers: { "List-Unsubscribe": `<mailto:${OPS_EMAIL}?subject=STOP>` },
          },
          { idempotencyKey: idem },
        );
        if (e || !data?.id) error = `${e?.name ?? "error"} ${e?.message ?? "no id"}`.slice(0, 300);
        else providerId = data.id;
      } catch (err) {
        error = (err instanceof Error ? err.message : String(err)).slice(0, 300);
      }
    }
    const status = error ? "failed" : providerId?.startsWith("suppressed:") ? "suppressed" : "sent";
    await query("UPDATE email_dispatches SET status=$2, provider_id=$3, error=$4, updated_at=now() WHERE id=$1", [claimed[0].id, status, providerId, error]);
    if (status === "sent") {
      await query("INSERT INTO activities (entity_type, entity_id, note, created_by) VALUES ('buyer',$1,$2,$3)", [String(id), `Outreach email sent to ${email} via Resend (${providerId}): "${subject}" [campaign ${input.campaign}]`.slice(0, 1000), input.actor]);
      await query("UPDATE buyers SET outreach_status=$2, last_contact_date=CURRENT_DATE, updated_at=now() WHERE id=$1", [id, input.stage]);
    }
    await audit({ actor: input.actor, action: "outreach.batch", entityType: "buyer", entityId: id, outcome: error ? "error" : "ok", detail: { status, campaign: input.campaign, error } });
    results.push({ crm_id: id, result: status, detail: error ?? providerId ?? undefined });
    await new Promise((r) => setTimeout(r, 600));
  }
  const count = (s: string) => results.filter((r) => r.result === s).length;
  return { quota, deferred: count("deferred"), dry_run: !input.execute, requested: input.ids.length, sent: count("sent"), would_send: count("would_send"), suppressed: count("suppressed"), skipped: count("skipped"), failed: count("error") + count("failed"), results };
}

// Called from the inbound webhook for mail that is a reply from a buyer. Returns null when the sender is not a buyer.
export async function recordBuyerReply(email: { id: string; from: string | null; subject: string | null; text: string | null; html: string | null }, emailId: string) {
  await ensureOutreachSchema();
  const address = ((email.from ?? "").match(/<([^>]+)>/)?.[1] ?? email.from ?? "").trim().toLowerCase();
  if (!address) return null;
  const rows = await query<{ id: string }>("SELECT id::text FROM buyers WHERE lower(btrim(email)) = $1 ORDER BY duplicate_of NULLS FIRST, id LIMIT 1", [address]);
  const buyerId = rows[0]?.id ?? null;
  const raw = email.text || (email.html ?? "").replace(/<[^>]+>/g, " ");
  const body = raw.replace(/\r/g, "").split(/\nOn .{5,120} wrote:|\n>/)[0].trim().slice(0, 6000);
  const isStop = STOP_RE.test(body.slice(0, 400));
  await query("INSERT INTO buyer_replies (buyer_id, from_address, subject, body, resend_email_id, is_stop) VALUES ($1,$2,$3,$4,$5,$6) ON CONFLICT (resend_email_id) DO NOTHING", [buyerId, address, email.subject, body, emailId, isStop]);
  if (buyerId) {
    await query("UPDATE buyers SET email_status = CASE WHEN $2 THEN 'stop' WHEN email_status IN ('stop','bounced','complained') THEN email_status ELSE 'replied' END, updated_at=now() WHERE id=$1", [buyerId, isStop]);
    await query("INSERT INTO activities (entity_type, entity_id, note, created_by) VALUES ('buyer',$1,$2,'inbound')", [buyerId, `Reply received from ${address}${isStop ? " (asked to stop)" : ""}: "${(email.subject ?? "").slice(0, 120)}"`]);
  }
  return { buyerId, isStop };
}

export async function markEmailStatus(address: string, status: "bounced" | "complained", note: string) {
  await ensureOutreachSchema();
  const a = address.trim().toLowerCase();
  const rows = await query<{ id: string }>("UPDATE buyers SET email_status=$2, updated_at=now() WHERE lower(btrim(email)) = $1 RETURNING id::text", [a, status]);
  for (const r of rows) await query("INSERT INTO activities (entity_type, entity_id, note, created_by) VALUES ('buyer',$1,$2,'resend')", [r.id, `Email ${status}: ${a}. ${note}`.slice(0, 500)]);
  return rows.length;
}
