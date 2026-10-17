import { query } from "@/lib/db";
import { OPS_EMAIL, claimDispatch, finishDispatch, sendEmail } from "@/lib/email";

export type CronSummary = { candidates: number; sent: number; skipped: number; failed: number; errors: string[] };

const pause = (ms: number) => new Promise((r) => setTimeout(r, ms));

// ISO-8601 week, e.g. "2026-W42": the weekly QC email is sent once per order per week.
export function isoWeek(date: Date) {
  const d = new Date(Date.UTC(date.getUTCFullYear(), date.getUTCMonth(), date.getUTCDate()));
  const day = d.getUTCDay() || 7;
  d.setUTCDate(d.getUTCDate() + 4 - day);
  const yearStart = new Date(Date.UTC(d.getUTCFullYear(), 0, 1));
  const week = Math.ceil(((d.getTime() - yearStart.getTime()) / 86_400_000 + 1) / 7);
  return `${d.getUTCFullYear()}-W${String(week).padStart(2, "0")}`;
}

type QcRow = {
  id: string;
  reference: string | null;
  shipment_stage: string;
  eta: Date | null;
  supplier: string;
  supplier_email: string;
  contact_name: string | null;
  buyer: string | null;
};

// SOP-03: weekly production and quality check-in with the supplier of every open order.
export async function runWeeklyQc(now = new Date()): Promise<CronSummary> {
  const period = isoWeek(now);
  const rows = await query<QcRow>(
    "SELECT o.id, o.reference, o.shipment_stage, o.eta, s.company_name AS supplier, s.email AS supplier_email, " +
      "s.contact_name, b.company_name AS buyer FROM orders o JOIN suppliers s ON s.id = o.supplier_id " +
      "LEFT JOIN buyers b ON b.id = o.buyer_id " +
      "WHERE o.shipment_stage IN ('PO Issued', 'In Production') AND s.email IS NOT NULL AND s.email <> '' " +
      "AND NOT EXISTS (SELECT 1 FROM email_dispatches d WHERE d.kind = 'weekly_qc' AND d.entity_type = 'order' " +
      "AND d.entity_id = o.id AND d.period = $1 AND d.status <> 'failed') ORDER BY o.id LIMIT 50",
    [period],
  );
  const summary: CronSummary = { candidates: rows.length, sent: 0, skipped: 0, failed: 0, errors: [] };

  for (const row of rows) {
    const claim = await claimDispatch("weekly_qc", "order", row.id, period, row.supplier_email);
    if (!claim) {
      summary.skipped++;
      continue;
    }
    const ref = row.reference ?? `#${row.id}`;
    const result = await sendEmail(
      row.supplier_email,
      `Weekly QC update for order ${ref} (${period})`,
      `Weekly production and QC check: order ${ref}`,
      [
        `Dear ${row.contact_name || row.supplier},`,
        "As part of our weekly quality control, please reply to this email with an update on the order below.",
        [
          `Order: ${ref}`,
          `Current stage: ${row.shipment_stage}`,
          `ETA: ${row.eta ? row.eta.toISOString().slice(0, 10) : "not set"}`,
          ...(row.buyer ? [`Customer: ${row.buyer}`] : []),
        ],
        "Please include: production progress and expected completion date, current photos of the goods and packing, quality-check results (size, grade, defects, temperature where relevant), and any risk to the agreed schedule or specification.",
        `Thank you. Nile Supplies operations, ${OPS_EMAIL}`,
      ],
    );
    await finishDispatch(claim, result);
    if (result.error) {
      summary.failed++;
      summary.errors.push(`order ${row.id}: ${result.error}`);
    } else summary.sent++;
    await pause(600);
  }
  return summary;
}

type DeliveryRow = {
  id: string;
  reference: string | null;
  delivered_at: Date;
  buyer: string;
  buyer_email: string;
  contact_name: string | null;
};

// SOP-07: 48 hours after delivery, ask the buyer to confirm condition and raise any claim.
// The window is 48-74 hours after delivered_at so a daily run never misses an order; the
// dispatch row (one per order, ever) guarantees the email is never sent twice.
export async function runPostDeliveryChecks(): Promise<CronSummary> {
  const rows = await query<DeliveryRow>(
    "SELECT o.id, o.reference, o.delivered_at, b.company_name AS buyer, b.email AS buyer_email, b.contact_name " +
      "FROM orders o JOIN buyers b ON b.id = o.buyer_id " +
      "WHERE o.shipment_stage = 'Delivered' AND o.delivered_at IS NOT NULL " +
      "AND o.delivered_at <= now() - interval '48 hours' AND o.delivered_at > now() - interval '74 hours' " +
      "AND b.email IS NOT NULL AND b.email <> '' " +
      "AND NOT EXISTS (SELECT 1 FROM email_dispatches d WHERE d.kind = 'post_delivery' AND d.entity_type = 'order' " +
      "AND d.entity_id = o.id AND d.status <> 'failed') ORDER BY o.delivered_at LIMIT 50",
  );
  const summary: CronSummary = { candidates: rows.length, sent: 0, skipped: 0, failed: 0, errors: [] };

  for (const row of rows) {
    const claim = await claimDispatch("post_delivery", "order", row.id, "", row.buyer_email);
    if (!claim) {
      summary.skipped++;
      continue;
    }
    const ref = row.reference ?? `#${row.id}`;
    const result = await sendEmail(
      row.buyer_email,
      `How did order ${ref} arrive?`,
      `Your delivery: order ${ref}`,
      [
        `Dear ${row.contact_name || row.buyer},`,
        `Our records show order ${ref} was delivered on ${row.delivered_at.toISOString().slice(0, 10)}. We would like to confirm everything arrived as agreed.`,
        "Please reply to this email to let us know:",
        [
          "Whether the goods arrived in good condition and matched the specification",
          "Any shortage, damage or quality issue, with photos and the affected quantities",
          "Anything we can do better on your next order",
        ],
        "Quality claims are handled fastest when reported with photos within 48 hours of this message.",
        `Thank you for choosing Nile Supplies. ${OPS_EMAIL}`,
      ],
    );
    await finishDispatch(claim, result);
    if (result.error) {
      summary.failed++;
      summary.errors.push(`order ${row.id}: ${result.error}`);
    } else summary.sent++;
    await pause(600);
  }
  return summary;
}
