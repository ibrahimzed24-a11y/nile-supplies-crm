import { Resend } from "resend";
import { query } from "@/lib/db";
import { OPS_EMAIL, businessFrom, cleanEnv, escapeHtml } from "@/lib/email";
import { suppressSend } from "@/lib/testmode";

// Cold sequence, step 1. The wording was approved by the owner on 2026-10-21; edit it here only.
export const EMAIL_1_STATUS = "Outreach - Email 1 Sent";
const WHATSAPP_URL = "https://wa.me/201203455111";

export function email1(firstName: string, resort: string) {
  const subject = `One sourcing desk in Egypt for ${resort}`;
  const intro = [
    `Hi ${firstName},`,
    "Keeping a resort kitchen stocked often means juggling several importers, and every new supplier brings new paperwork and new quality risk.",
    "Nile Supplies is a Cairo-based procurement desk for Maldives resorts. You send us one request, and we:",
  ];
  const points = [
    "collect quotes from several verified Egyptian exporters for each item (fresh, dry, frozen and beverages)",
    "check Halal and export documentation before anything ships",
    "coordinate cold-chain transit and customs through to delivery in the Maldives",
  ];
  const close = [
    "If it helps, reply with one item you're buying now. I'll send back a side-by-side comparison of Egyptian offers, with no commitment.",
    `Prefer WhatsApp? Message me directly: ${WHATSAPP_URL}`,
  ];
  const signature = ["Best,", "Ibrahim Zid", "Nile Supplies", "contact@nilesupplies.com | nilesupplies.com"];
  const text = [...intro.slice(0, 2), intro[2] + "\n" + points.map((p) => `- ${p}`).join("\n"), ...close, signature.join("\n")].join("\n\n");
  const p = (s: string) => `<p>${escapeHtml(s)}</p>`;
  const html =
    `<div style="font-family:Arial,sans-serif;font-size:14px;line-height:1.6;color:#1f2a1f">` +
    intro.map(p).join("") +
    `<ul>${points.map((x) => `<li>${escapeHtml(x)}</li>`).join("")}</ul>` +
    p(close[0]) +
    `<p>Prefer WhatsApp? <a href="${WHATSAPP_URL}">Message me directly on WhatsApp</a></p>` +
    `<p>${signature.map(escapeHtml).join("<br>")}</p></div>`;
  return { subject, text, html };
}

export type OutreachResult = { ok: true; id: string } | { ok: false; error: string };

// Sends Email 1 to one buyer, then marks the record, sets today's contact date (Cairo) and adds a
// follow-up task 3 days out. The record is claimed first, so a double click or a shared inbox that
// was already written to never gets a second Email 1.
export async function sendEmail1(buyerId: string, by: string): Promise<OutreachResult> {
  const claimed = await query<{ email: string | null; contact_name: string | null; company_name: string }>(
    "UPDATE buyers b SET outreach_status = 'Sending Email 1', updated_at = now() WHERE b.id = $1 AND b.outreach_status IS NULL " +
      "AND b.email IS NOT NULL AND NOT EXISTS (SELECT 1 FROM buyers o WHERE o.id <> b.id AND lower(o.email) = lower(b.email) " +
      "AND o.outreach_status IS NOT NULL) RETURNING b.email, b.contact_name, b.company_name",
    [buyerId],
  );
  const row = claimed[0];
  if (!row?.email) return { ok: false, error: "Not eligible: no email, outreach already started, or this inbox was already emailed" };
  const firstName = (row.contact_name ?? "").trim().split(/\s+/)[0];
  const resort = row.company_name.trim();
  const release = async (error: string): Promise<OutreachResult> => {
    await query("UPDATE buyers SET outreach_status = NULL WHERE id = $1 AND outreach_status = 'Sending Email 1'", [buyerId]);
    await query("INSERT INTO activities (entity_type, entity_id, note, created_by) VALUES ('buyer', $1, $2, $3)", [buyerId, `Email 1 not sent: ${error}`, by]);
    return { ok: false, error };
  };
  if (!firstName) return release("contact name is missing");

  const { subject, text, html } = email1(firstName, resort);
  const suppressed = suppressSend(row.email, subject);
  const key = cleanEnv(process.env.RESEND_API_KEY);
  if (suppressed) return release("test address, sending suppressed");
  if (!key) return release("RESEND_API_KEY is not set");
  let id = "";
  try {
    const { data, error } = await new Resend(key).emails.send({ from: businessFrom(), to: row.email, replyTo: OPS_EMAIL, subject, text, html });
    if (error) return release(`${error.name} ${error.message}`.slice(0, 300));
    id = data?.id ?? "";
  } catch (err) {
    return release((err instanceof Error ? err.message : String(err)).slice(0, 300));
  }
  if (!id) return release("Resend returned no message id");

  await query(
    "UPDATE buyers SET outreach_status = $2, last_contact_date = (now() AT TIME ZONE 'Africa/Cairo')::date, updated_at = now() WHERE id = $1",
    [buyerId, EMAIL_1_STATUS],
  );
  await query(
    "INSERT INTO buyer_tasks (buyer_id, title, due_date, created_by) VALUES ($1, 'Follow up: send Email 2 (The Value)', (now() AT TIME ZONE 'Africa/Cairo')::date + 3, $2)",
    [buyerId, by],
  );
  await query("INSERT INTO activities (entity_type, entity_id, note, created_by) VALUES ('buyer', $1, $2, $3)", [
    buyerId,
    `Email 1 sent to ${row.email} via Resend (${id}): "${subject}"`,
    by,
  ]);
  return { ok: true, id };
}
