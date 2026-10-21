"use server";

import { revalidatePath } from "next/cache";
import { redirect } from "next/navigation";
import { getAdmin, requireUser } from "@/auth";
import { query } from "@/lib/db";
import { PROFORMA_DOCUMENT_TYPE, hasBlobStorage, removeBlob, uploadToBlob } from "@/lib/files";
import { parseInquiryDetails, detail } from "@/lib/inquiry-details";
import { buildProformaPdf } from "@/lib/proforma";
import { calculateQuote, parseAmount, type QuoteLineInput } from "@/lib/quote";
import type { SupplierLinkState } from "@/components/SupplierLinkForm";
import { businessFrom, claimDispatch, finishDispatch, sendEmail } from "@/lib/email";
import { SUPPLIER_QUOTABLE, issueProforma } from "@/lib/supplier-quote";
import { newToken, supplierQuoteUrl } from "@/lib/tokens";
import { arCategory } from "@/lib/rfq";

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
  const inquiryRef = inquiry.reference ?? `CRM-${String(inquiry.id).padStart(5, "0")}`;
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

// ---- Supplier quote link -> proforma invoice (admin only) ----

const LINK_ERROR: SupplierLinkState = { error: null, url: null, emailed: null };

// Issues a single-use, expiring supplier quote link for this inquiry. Earlier unused links for the
// same supplier are revoked so only one link is live, and only its hash is stored.
export async function createSupplierQuoteLink(_prev: SupplierLinkState, formData: FormData): Promise<SupplierLinkState> {
  const admin = await getAdmin();
  if (!admin) return { ...LINK_ERROR, error: "Only administrators can create supplier quote links." };
  const inquiryId = text(formData, "inquiry_id", 20);
  const supplierId = text(formData, "supplier_id", 20);
  const days = Number(text(formData, "expires_days", 3));
  if (!/^\d{1,18}$/.test(inquiryId) || !/^\d{1,18}$/.test(supplierId)) return { ...LINK_ERROR, error: "Choose a supplier." };
  if (!Number.isInteger(days) || days < 1 || days > 30) return { ...LINK_ERROR, error: "The link must expire in 1 to 30 days." };
  const sendLink = formData.get("send_email") === "yes";

  const { token, hash } = newToken();
  let created: { id: string; reference: string | null; category: string | null; supplier: string; supplier_email: string | null; contact: string | null; expires_at: Date }[];
  try {
    created = await query<(typeof created)[number]>(
      `WITH ok AS (
         SELECT i.id, i.reference, i.category, s.id AS supplier_id, s.company_name, s.email, s.contact_name
         FROM inquiries i, suppliers s
         WHERE i.id = $1 AND s.id = $2 AND i.status = ANY($5::text[])
           AND NOT EXISTS (SELECT 1 FROM supplier_quotes sq WHERE sq.inquiry_id = i.id)
       ), revoked AS (
         UPDATE supplier_quote_links SET revoked_at = now()
         WHERE inquiry_id = $1 AND supplier_id = $2 AND used_at IS NULL AND revoked_at IS NULL AND EXISTS (SELECT 1 FROM ok)
       ), link AS (
         INSERT INTO supplier_quote_links (inquiry_id, supplier_id, token_hash, expires_at, created_by)
         SELECT id, supplier_id, $3, now() + make_interval(days => $4::int), $6 FROM ok
         RETURNING id, expires_at
       ), act AS (
         INSERT INTO activities (entity_type, entity_id, note, created_by)
         SELECT 'inquiry', ok.id, 'Supplier quote link created for ' || ok.company_name || ', expires ' || to_char(link.expires_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI') || ' UTC.', $6
         FROM ok, link
       )
       SELECT link.id, ok.reference, ok.category, ok.company_name AS supplier, ok.email AS supplier_email, ok.contact_name AS contact, link.expires_at
       FROM ok, link`,
      [inquiryId, supplierId, hash, days, SUPPLIER_QUOTABLE, admin.email],
    );
  } catch (err) {
    console.error("supplier-quote: link failed", err instanceof Error ? err.message : String(err));
    return { ...LINK_ERROR, error: "The link could not be created. Please try again." };
  }
  const link = created[0];
  if (!link) return { ...LINK_ERROR, error: "This inquiry is no longer open for supplier pricing, or the supplier was not found." };

  const url = supplierQuoteUrl(token);
  let emailed: string | null = null;
  let emailError: string | null = null;
  if (sendLink) {
    const to = (link.supplier_email ?? "").trim().toLowerCase();
    if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(to)) {
      emailError = "The supplier has no valid email; copy the link below and send it yourself.";
    } else {
      const claim = await claimDispatch("supplier_quote_link", "inquiry", inquiryId, `link:${link.id}`, to);
      if (claim) {
        const reference = link.reference ?? `CRM-${String(inquiryId).padStart(5, "0")}`;
        const result = await sendEmail(
          to,
          `طلب عرض سعر ${reference} – نايل سبلايز`,
          `طلب عرض سعر ${reference}`,
          [
            "السادة الموردون الكرام،\nتحية طيبة وبعد،",
            `يسر نايل سبلايز أن تطلب منكم أفضل سعر لأصناف ${link.category ? arCategory(link.category) : "الطلب"} في الطلب رقم ${reference}.`,
            "يرجى فتح الرابط الآمن أدناه للاطلاع على الأصناف وإدخال السعر الأساسي (بالدولار الأمريكي، إجمالي)، ومدة التجهيز، ومدة صلاحية العرض. يمكن استخدام الرابط مرة واحدة فقط.",
            `ينتهي الرابط بتاريخ \u2066${new Date(link.expires_at).toISOString().slice(0, 10)}\u2069.`,
            "للاستفسار: يرجى الرد على هذه الرسالة مباشرةً.",
            "مع خالص الشكر والتقدير،\nفريق المشتريات – نايل سبلايز",
          ],
          { from: businessFrom(), button: { label: "تقديم عرض السعر", url }, lang: "ar" },
        );
        await finishDispatch(claim, result);
        if (result.error) emailError = `The email could not be sent (${result.error}); copy the link below and send it yourself.`;
        else emailed = to;
        await query("INSERT INTO activities (entity_type, entity_id, note, created_by) VALUES ('inquiry', $1, $2, $3)", [
          inquiryId,
          result.error ? `Supplier quote link email to ${to} failed: ${result.error}` : `Supplier quote link emailed to ${to}.`,
          admin.email,
        ]);
      }
    }
  }
  revalidatePath(`/inquiries/${inquiryId}`);
  return { error: emailError, url, emailed };
}

// Re-runs the proforma step for a supplier quote whose PI email failed. Safe to press twice: the
// email slot is claimed first and a sent PI is never sent again.
export async function retryProforma(formData: FormData) {
  const admin = await getAdmin();
  const inquiryId = text(formData, "inquiry_id", 20);
  if (!/^\d{1,18}$/.test(inquiryId)) redirect("/inquiries");
  const back = `/inquiries/${inquiryId}`;
  if (!admin) redirect(`${back}?pi=forbidden#supplier-quote`);
  const rows = await query<{ id: string }>("SELECT id FROM supplier_quotes WHERE inquiry_id = $1", [inquiryId]);
  if (!rows[0]) redirect(`${back}?pi=failed#supplier-quote`);
  const step = await issueProforma(rows[0].id, admin.email);
  revalidatePath(back);
  redirect(`${back}?pi=${step.result}#supplier-quote`);
}
