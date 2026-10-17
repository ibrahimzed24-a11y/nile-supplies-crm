"use server";

import { revalidatePath } from "next/cache";
import { redirect } from "next/navigation";
import { requireUser } from "@/auth";
import { query } from "@/lib/db";
import { PROFORMA_DOCUMENT_TYPE, hasBlobStorage, removeBlob, uploadToBlob } from "@/lib/files";
import { parseInquiryDetails, detail } from "@/lib/inquiry-details";
import { buildProformaPdf } from "@/lib/proforma";
import { calculateQuote, parseAmount, type QuoteLineInput } from "@/lib/quote";

const QUOTABLE = ["new", "awaiting_supplier_pricing", "quoting", "quoted"];
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

type InquiryRow = {
  id: string;
  reference: string | null;
  status: string;
  details: string | null;
  company_name: string | null;
  contact_name: string | null;
  email: string | null;
  atoll: string | null;
  country: string | null;
};

const text = (formData: FormData, name: string, max: number) => String(formData.get(name) ?? "").trim().slice(0, max);

// SOP-01 step 4: the inquiry becomes "Quoted" only in the same statement that saves the quote and its proforma.
export async function saveQuote(formData: FormData) {
  const user = await requireUser();
  const inquiryId = text(formData, "inquiry_id", 20);
  if (!/^\d{1,18}$/.test(inquiryId)) redirect("/inquiries");
  const back = `/inquiries/${inquiryId}`;

  const key = text(formData, "idempotency_key", 64);
  const descriptions = formData.getAll("line_description").map((v) => String(v).trim().slice(0, 200));
  const quantities = formData.getAll("line_quantity").map((v) => parseAmount(String(v)));
  const units = formData.getAll("line_unit").map((v) => String(v).trim().slice(0, 20));
  const prices = formData.getAll("line_price").map((v) => parseAmount(String(v)));
  const freight = parseAmount(text(formData, "freight", 20));
  const margin = parseAmount(text(formData, "margin_percent", 20));
  const validityDays = Number(text(formData, "validity_days", 3));
  const leadTime = text(formData, "lead_time", 120);
  const notes = text(formData, "notes", 1000);

  const lines: QuoteLineInput[] = [];
  let valid =
    UUID.test(key) &&
    descriptions.length > 0 &&
    descriptions.length <= 40 &&
    freight !== null &&
    margin !== null &&
    margin <= 500 &&
    Number.isInteger(validityDays) &&
    validityDays >= 1 &&
    validityDays <= 90;
  descriptions.forEach((description, i) => {
    const quantity = quantities[i];
    const basePrice = prices[i];
    if (!description || quantity === null || quantity === undefined || quantity <= 0 || basePrice === null || basePrice === undefined) {
      valid = false;
      return;
    }
    lines.push({ description, quantity, unit: units[i] ?? "", basePrice });
  });
  if (!valid) redirect(`${back}?quote_error=invalid#quote`);

  // A resubmitted form (double click, back button) must not create a second quote.
  const existing = await query("SELECT 1 FROM quotes WHERE idempotency_key = $1", [key]);
  if (existing.length) redirect(`${back}?quoted=1#quote`);

  const rows = await query<InquiryRow>(
    "SELECT i.id, i.reference, i.status, i.details, b.company_name, b.contact_name, b.email, b.atoll, b.country " +
      "FROM inquiries i LEFT JOIN buyers b ON b.id = i.buyer_id WHERE i.id = $1",
    [inquiryId],
  );
  const inquiry = rows[0];
  if (!inquiry) redirect("/inquiries");
  if (!QUOTABLE.includes(inquiry.status)) redirect(`${back}?quote_error=status#quote`);
  if (!hasBlobStorage()) redirect(`${back}?quote_error=storage#quote`);

  const totals = calculateQuote(lines, freight!, margin!);
  const count = await query<{ n: string }>("SELECT count(*)::text AS n FROM quotes WHERE inquiry_id = $1", [inquiryId]);
  const inquiryRef = inquiry.reference ?? `INQ-${inquiry.id}`;
  const reference = `PI-${inquiryRef}-R${Number(count[0]?.n ?? 0) + 1}`;
  const issuedAt = new Date();
  const validUntil = new Date(issuedAt.getTime() + validityDays * 86_400_000).toISOString().slice(0, 10);
  const parsed = parseInquiryDetails(inquiry.details);

  let pdf: Uint8Array;
  try {
    pdf = await buildProformaPdf({
      reference,
      inquiryReference: inquiryRef,
      issuedAt,
      validUntil,
      buyer: {
        company: inquiry.company_name ?? "",
        contact: inquiry.contact_name || parsed.contactName,
        email: inquiry.email || parsed.contactEmail,
        location: [inquiry.atoll, inquiry.country].filter(Boolean).join(", "),
      },
      shipping: detail(parsed, "Shipping"),
      payment: detail(parsed, "Payment"),
      leadTime,
      notes,
      quote: totals,
    });
  } catch (err) {
    console.error("quote: pdf failed", err instanceof Error ? err.message : String(err));
    redirect(`${back}?quote_error=pdf#quote`);
  }

  const filename = `Proforma Invoice ${reference}.pdf`;
  let blobUrl = "";
  let saved = false;
  try {
    const blob = await uploadToBlob("inquiry", inquiryId, filename, Buffer.from(pdf), "application/pdf");
    blobUrl = blob.url;
    const result = await query<{ id: string }>(
      `WITH ok AS (
         SELECT id FROM inquiries WHERE id = $1 AND status = ANY($2::text[])
       ), att AS (
         INSERT INTO attachments (entity_type, entity_id, document_type, original_filename, content_type, size_bytes, blob_url, blob_pathname, uploaded_by)
         SELECT 'inquiry', id, $3, $4, 'application/pdf', $5, $6, $7, $8 FROM ok
         RETURNING id
       ), q AS (
         INSERT INTO quotes (inquiry_id, reference, idempotency_key, currency, line_items, base_subtotal, margin_percent,
                             margin_amount, freight, total, valid_until, lead_time, notes, attachment_id, created_by)
         SELECT $1, $9, $10, 'USD', $11::jsonb, $12, $13, $14, $15, $16, $17::date, $18, $19, att.id, $8 FROM att
         RETURNING id
       ), upd AS (
         UPDATE inquiries SET status = 'quoted' WHERE id = $1 AND EXISTS (SELECT 1 FROM q) RETURNING id
       )
       INSERT INTO activities (entity_type, entity_id, note, created_by)
       SELECT 'inquiry', upd.id, $20, $8 FROM upd
       RETURNING entity_id AS id`,
      [
        inquiryId,
        QUOTABLE,
        PROFORMA_DOCUMENT_TYPE,
        filename,
        pdf.byteLength,
        blob.url,
        blob.pathname,
        user.email,
        reference,
        key,
        JSON.stringify(totals.lines),
        totals.baseSubtotal,
        totals.marginPercent,
        totals.marginAmount,
        totals.freight,
        totals.total,
        validUntil,
        leadTime || null,
        notes || null,
        `Quote ${reference} sent: USD ${totals.total.toFixed(2)} (margin ${totals.marginPercent}%, freight ${totals.freight.toFixed(2)}). Status set to Quoted.`,
      ],
    );
    saved = result.length > 0;
    if (!saved) {
      await removeBlob(blob.url);
      redirect(`${back}?quote_error=status#quote`);
    }
  } catch (err) {
    if (err && typeof err === "object" && "digest" in err) throw err; // redirect()
    if (blobUrl) await removeBlob(blobUrl);
    const code = err && typeof err === "object" && "code" in err ? String((err as { code: unknown }).code) : "";
    const message = err instanceof Error ? err.message : String(err);
    // The same form was saved by a concurrent submission: that one counts.
    if (code === "23505" && message.includes("idempotency")) redirect(`${back}?quoted=1#quote`);
    console.error("quote: save failed", message);
    redirect(`${back}?quote_error=save_failed#quote`);
  }

  revalidatePath(back);
  revalidatePath("/inquiries");
  redirect(`${back}?quoted=1#quote`);
}
