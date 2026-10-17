"use server";

import { redirect } from "next/navigation";
import { query } from "@/lib/db";
import { calculateSupplierPricing, FREIGHT_PERCENT, MARKUP_PERCENT, formatMoney, parseAmount } from "@/lib/quote";
import { SUPPLIER_QUOTABLE, issueProforma } from "@/lib/supplier-quote";
import { hashToken, isToken } from "@/lib/tokens";

const MAX_BASE_PRICE = 10_000_000;

// Public action behind the supplier's single-use link. The link is consumed and the quote saved in
// one statement, so a second submission (or a race of two) can never save a second price.
export async function submitSupplierQuote(formData: FormData) {
  const token = formData.get("token");
  if (!isToken(token)) redirect("/supplier-quote/invalid");
  const back = (error: string): never => redirect(`/supplier-quote/${token}?error=${error}`);

  const base = parseAmount(String(formData.get("base_price") ?? ""));
  const leadTime = String(formData.get("lead_time") ?? "").trim().slice(0, 200);
  const days = Number(String(formData.get("validity_days") ?? "").trim());
  if (base === null || !(base > 0) || base > MAX_BASE_PRICE) back("base_price");
  if (leadTime.length < 2) back("lead_time");
  if (!Number.isInteger(days) || days < 1 || days > 90) back("validity");

  const p = calculateSupplierPricing(base as number);
  let saved: { id: string; inquiry_id: string }[] = [];
  try {
    saved = await query<{ id: string; inquiry_id: string }>(
      `WITH link AS (
         UPDATE supplier_quote_links l SET used_at = now()
         FROM inquiries i
         WHERE l.token_hash = $1 AND l.used_at IS NULL AND l.revoked_at IS NULL AND l.expires_at > now()
           AND i.id = l.inquiry_id AND i.status = ANY($11::text[])
           AND NOT EXISTS (SELECT 1 FROM supplier_quotes sq WHERE sq.inquiry_id = l.inquiry_id)
         RETURNING l.id, l.inquiry_id, l.supplier_id
       ), sq AS (
         INSERT INTO supplier_quotes (inquiry_id, supplier_id, link_id, base_price, freight_percent, freight, markup_percent,
                                      markup_amount, total, lead_time, validity_days, valid_until)
         SELECT inquiry_id, supplier_id, id, $2, $3, $4, $5, $6, $7, $8, $9, current_date + $9::int FROM link
         RETURNING id, inquiry_id
       ), act AS (
         INSERT INTO activities (entity_type, entity_id, note, created_by)
         SELECT 'inquiry', sq.inquiry_id, $10, 'supplier link' FROM sq
       )
       SELECT id, inquiry_id FROM sq`,
      [
        hashToken(token),
        p.basePrice,
        FREIGHT_PERCENT,
        p.freight,
        MARKUP_PERCENT,
        p.markupAmount,
        p.total,
        leadTime,
        days,
        `Supplier quote received through the quote link: base USD ${formatMoney(p.basePrice)}, lead time ${leadTime}, ` +
          `valid ${days} days. Freight ${FREIGHT_PERCENT}% = ${formatMoney(p.freight)}, markup ${MARKUP_PERCENT}% = ` +
          `${formatMoney(p.markupAmount)}, buyer total USD ${formatMoney(p.total)}.`,
        SUPPLIER_QUOTABLE,
      ],
    );
  } catch (err) {
    // 23505: another submission for this inquiry or link won the race.
    if ((err as { code?: string }).code === "23505") redirect(`/supplier-quote/${token}`);
    console.error("supplier-quote: save failed", err instanceof Error ? err.message : String(err));
    back("server");
  }
  // Nothing saved: the link is used, expired, revoked or the inquiry is no longer open. The page says which.
  if (!saved.length) redirect(`/supplier-quote/${token}`);

  // The proforma goes out right away; a failure is logged on the inquiry for an admin to retry.
  await issueProforma(saved[0].id, "supplier link");
  redirect(`/supplier-quote/${token}?submitted=1`);
}
