import { query } from "@/lib/db";
import { businessFrom, claimDispatch, dispatchStatus, finishDispatch, sendEmail, type SendResult } from "@/lib/email";
import { PROFORMA_DOCUMENT_TYPE, PURCHASE_ORDER_DOCUMENT_TYPE, hasBlobStorage, removeBlob, uploadToBlob } from "@/lib/files";
import { detail, parseInquiryDetails } from "@/lib/inquiry-details";
import { buildProformaPdf } from "@/lib/proforma";
import { buildPurchaseOrderPdf } from "@/lib/purchase-order";
import { FREIGHT_PERCENT, MARKUP_PERCENT, calculateSupplierPricing, formatMoney, type QuoteTotals } from "@/lib/quote";
import { redactBuyer } from "@/lib/rfq";
import { approvalUrl, newToken } from "@/lib/tokens";

// Supplier quote link -> proforma invoice to the buyer -> buyer approval with SWIFT receipt ->
// order (Deposit Received) -> purchase order to the supplier (PO Issued).
// Every email is claimed in email_dispatches before it is sent, so retries never send twice.

export const SUPPLIER_QUOTABLE = ["new", "awaiting_supplier_pricing", "quoting"];
export const PO_EMAIL_TEXT = "Deposit received. Please begin processing this order immediately.";
const EMAIL_RE = /^[^@\s]+@[^@\s]+\.[^@\s]+$/;
const DESTINATION_WORDS = ["Maldives", "Malé", "Male", "المالديف", "ماليه"];

export type StepResult = { result: "sent" | "already_sent" | "in_progress" | "failed"; error: string | null };

type BuyerFields = {
  details: string | null;
  company_name: string | null;
  contact_name: string | null;
  buyer_email: string | null;
  atoll: string | null;
};

type SqRow = BuyerFields & {
  id: string;
  inquiry_id: string;
  supplier_id: string;
  base_price: string;
  lead_time: string;
  valid_until: string;
  pi_reference: string | null;
  pi_attachment_id: string | null;
  pi_sent_at: Date | null;
  inquiry_reference: string | null;
  category: string | null;
  country: string | null;
};

type PoRow = BuyerFields & {
  id: string;
  reference: string | null;
  shipment_stage: string;
  po_sent_at: Date | null;
  base_price: string;
  lead_time: string;
  valid_until: string;
  quoted_at: Date;
  inquiry_reference: string | null;
  category: string | null;
  supplier_company: string | null;
  supplier_contact: string | null;
  supplier_email: string | null;
};

const message = (err: unknown) => (err instanceof Error ? err.message : String(err)).slice(0, 300);

async function note(entity: "inquiry" | "order", id: string, text: string, actor: string) {
  await query("INSERT INTO activities (entity_type, entity_id, note, created_by) VALUES ($1, $2, $3, $4)", [
    entity,
    id,
    text.slice(0, 1000),
    actor,
  ]);
}

// The requested items as a supplier may see them: no buyer name, company, email, phone or destination.
export function anonymousItems(row: BuyerFields) {
  const parsed = parseInquiryDetails(row.details);
  const identifiers = [
    row.company_name,
    row.contact_name,
    row.buyer_email,
    row.atoll,
    parsed.contactName,
    parsed.contactEmail,
    detail(parsed, "Company"),
    detail(parsed, "Delivery location"),
    ...[row.contact_name, parsed.contactName].flatMap((n) => (n ?? "").split(/\s+/)).filter((w) => w.length >= 4),
    ...DESTINATION_WORDS,
  ];
  return redactBuyer(parsed.message || "", identifiers).slice(0, 5000).trim();
}

function proformaTotals(base: number, description: string): QuoteTotals {
  const p = calculateSupplierPricing(base);
  return {
    lines: [
      { description, quantity: 1, unit: "lot", basePrice: base, unitPrice: p.buyerGoods, amount: p.buyerGoods, baseAmount: base },
    ],
    baseSubtotal: base,
    marginPercent: MARKUP_PERCENT,
    marginAmount: p.markupAmount,
    goodsTotal: p.buyerGoods,
    freight: p.buyerFreight,
    total: p.total,
  };
}

const SQ_SELECT =
  "SELECT sq.id, sq.inquiry_id, sq.supplier_id, sq.base_price, sq.lead_time, sq.valid_until::text AS valid_until, " +
  "sq.pi_reference, sq.pi_attachment_id, sq.pi_sent_at, i.reference AS inquiry_reference, i.category, i.details, " +
  "b.company_name, b.contact_name, b.email AS buyer_email, b.atoll, b.country " +
  "FROM supplier_quotes sq JOIN inquiries i ON i.id = sq.inquiry_id LEFT JOIN buyers b ON b.id = i.buyer_id WHERE sq.id = $1";

// Marks the PI as sent, records it with the inquiry's quotes and sets the inquiry to Quoted, in one
// statement. Runs only after Resend accepted the email.
async function finalizeProforma(sq: SqRow, reference: string, buyerEmail: string, providerId: string | null, actor: string) {
  const base = Number(sq.base_price);
  const p = calculateSupplierPricing(base);
  const totals = proformaTotals(base, `Requested items, inquiry ${sq.inquiry_reference ?? sq.inquiry_id}`);
  await query(
    `WITH s AS (
       UPDATE supplier_quotes SET pi_sent_at = now(), pi_reference = COALESCE(pi_reference, $2)
       WHERE id = $1 AND pi_sent_at IS NULL
       RETURNING id, inquiry_id, pi_attachment_id, valid_until, lead_time
     ), q AS (
       INSERT INTO quotes (inquiry_id, reference, idempotency_key, currency, line_items, base_subtotal, margin_percent,
                           margin_amount, freight, total, valid_until, lead_time, notes, attachment_id, created_by)
       SELECT inquiry_id, $2, $3, 'USD', $4::jsonb, $5, $6, $7, $8, $9, valid_until, lead_time, $10, pi_attachment_id, $11 FROM s
       ON CONFLICT DO NOTHING
       RETURNING id
     ), upd AS (
       UPDATE inquiries SET status = 'quoted' WHERE id = (SELECT inquiry_id FROM s) AND status = ANY($13::text[]) RETURNING id
     )
     INSERT INTO activities (entity_type, entity_id, note, created_by)
     SELECT 'inquiry', inquiry_id, $12, $11 FROM s`,
    [
      sq.id,
      reference,
      `sq:${sq.id}`,
      JSON.stringify(totals.lines),
      base,
      MARKUP_PERCENT,
      p.markupAmount,
      p.freight,
      p.total,
      `From the supplier quote link: freight ${FREIGHT_PERCENT}% of the base price, ${MARKUP_PERCENT}% markup on base price plus freight.`,
      actor,
      `Proforma invoice ${reference} emailed to ${buyerEmail}${providerId ? ` (Resend id ${providerId})` : ""}: total USD ${formatMoney(p.total)} ` +
        `(supplier base ${formatMoney(base)}, freight ${formatMoney(p.freight)}, markup ${formatMoney(p.markupAmount)}). Status set to Quoted.`,
      [...SUPPLIER_QUOTABLE, "quoted"],
    ],
  );
}

// Generates the proforma invoice for a saved supplier quote, stores it, emails it to the buyer with a
// fresh single-use approval link and only then marks the inquiry Quoted. Never throws.
export async function issueProforma(supplierQuoteId: string, actor: string): Promise<StepResult> {
  try {
    const sq = (await query<SqRow>(SQ_SELECT, [supplierQuoteId]))[0];
    if (!sq) return { result: "failed", error: "supplier quote not found" };
    if (sq.pi_sent_at) return { result: "already_sent", error: null };

    const inquiryRef = sq.inquiry_reference ?? `CRM-${String(sq.inquiry_id).padStart(5, "0")}`;
    const reference = sq.pi_reference ?? `PI-${inquiryRef}-S${sq.id}`;
    const period = `sq:${sq.id}`;
    const parsed = parseInquiryDetails(sq.details);
    const buyerEmail = (sq.buyer_email || parsed.contactEmail || "").trim().toLowerCase();
    if (!EMAIL_RE.test(buyerEmail)) {
      await note("inquiry", sq.inquiry_id, `Proforma invoice ${reference} not sent: the inquiry has no valid buyer email. Status not changed.`, actor);
      return { result: "failed", error: "the inquiry has no valid buyer email" };
    }

    const claim = await claimDispatch("quote_pi", "inquiry", sq.inquiry_id, period, buyerEmail);
    if (!claim) {
      // Already sent (a run stopped before recording it) or being sent right now.
      const state = await dispatchStatus("quote_pi", "inquiry", sq.inquiry_id, period);
      if (state?.status === "sent") {
        await finalizeProforma(sq, reference, buyerEmail, null, actor);
        return { result: "already_sent", error: null };
      }
      return { result: "in_progress", error: null };
    }

    let sent: SendResult;
    try {
      if (!hasBlobStorage()) throw new Error("file storage is not configured");
      const base = Number(sq.base_price);
      const items = (parsed.message || "As listed in your inquiry").slice(0, 1500);
      const totals = proformaTotals(base, `${sq.category ? `${sq.category}: ` : ""}requested items as per inquiry ${inquiryRef}\n${items}`);
      const pdf = await buildProformaPdf({
        reference,
        inquiryReference: inquiryRef,
        issuedAt: new Date(),
        validUntil: sq.valid_until,
        buyer: {
          company: sq.company_name ?? "",
          contact: sq.contact_name || parsed.contactName,
          email: buyerEmail,
          location: [sq.atoll, sq.country].filter(Boolean).join(", "),
        },
        shipping: detail(parsed, "Shipping"),
        payment: detail(parsed, "Payment"),
        leadTime: sq.lead_time,
        notes: "Freight is included. To accept, use the secure approval link in our email and upload the SWIFT receipt for your deposit.",
        quote: totals,
      });
      const filename = `Proforma Invoice ${reference}.pdf`;
      const content = Buffer.from(pdf);

      if (!sq.pi_attachment_id) {
        const blob = await uploadToBlob("inquiry", sq.inquiry_id, filename, content, "application/pdf");
        const stored = await query<{ id: string }>(
          `WITH att AS (
             INSERT INTO attachments (entity_type, entity_id, document_type, original_filename, content_type, size_bytes,
                                      blob_url, blob_pathname, idempotency_key, uploaded_by)
             VALUES ('inquiry', $1, $2, $3, 'application/pdf', $4, $5, $6, $7, 'automation')
             ON CONFLICT (idempotency_key) DO NOTHING
             RETURNING id
           )
           UPDATE supplier_quotes SET pi_attachment_id = att.id, pi_reference = $8 FROM att WHERE supplier_quotes.id = $9 RETURNING att.id`,
          [sq.inquiry_id, PROFORMA_DOCUMENT_TYPE, filename, content.length, blob.url, blob.pathname, `pi:sq:${sq.id}`, reference, sq.id],
        );
        if (!stored.length) await removeBlob(blob.url);
      }

      // A new approval token on every attempt: an earlier one never reached the buyer.
      const { token, hash } = newToken();
      const rotated = await query(
        "UPDATE supplier_quotes SET approval_token_hash = $2, approval_expires_at = $3 WHERE id = $1 AND pi_sent_at IS NULL AND approved_at IS NULL RETURNING id",
        [sq.id, hash, new Date(`${sq.valid_until}T23:59:59Z`).toISOString()],
      );
      if (!rotated.length) throw new Error("the quote was already approved");

      const p = calculateSupplierPricing(base);
      sent = await sendEmail(
        buyerEmail,
        `Proforma Invoice ${reference} - Nile Supplies`,
        `Proforma Invoice ${reference}`,
        [
          `Dear ${sq.contact_name || parsed.contactName || sq.company_name || "customer"},`,
          `Thank you for your inquiry ${inquiryRef}. Our proforma invoice is attached.`,
          [`Total: USD ${formatMoney(p.total)} (goods and freight)`, `Lead time: ${sq.lead_time}`, `Valid until: ${sq.valid_until}`],
          `To accept, open the secure link below, approve the quote and upload the SWIFT receipt for your deposit. The link can be used once and expires on ${sq.valid_until}.`,
          "If you have any questions, simply reply to this email.",
        ],
        { from: businessFrom(), attachments: [{ filename, content }], button: { label: "Review and approve the quote", url: approvalUrl(token) } },
      );
    } catch (err) {
      sent = { id: null, error: message(err) };
    }
    await finishDispatch(claim, sent);

    if (sent.error) {
      await note("inquiry", sq.inquiry_id, `Proforma invoice ${reference} to ${buyerEmail} failed: ${sent.error}. Status not changed.`, actor);
      console.error("supplier-quote: proforma failed", JSON.stringify({ supplierQuote: sq.id, error: sent.error }));
      return { result: "failed", error: sent.error };
    }
    await finalizeProforma(sq, reference, buyerEmail, sent.id, actor);
    console.log("supplier-quote: proforma sent", JSON.stringify({ supplierQuote: sq.id, providerId: sent.id }));
    return { result: "sent", error: null };
  } catch (err) {
    console.error("supplier-quote: proforma error", message(err));
    return { result: "failed", error: message(err) };
  }
}

async function finalizePurchaseOrder(orderId: string, poRef: string, supplier: string, base: number, providerId: string | null, actor: string) {
  await query(
    `WITH upd AS (
       UPDATE orders SET shipment_stage = 'PO Issued', po_sent_at = now(), updated_at = now()
       WHERE id = $1 AND po_sent_at IS NULL AND shipment_stage = 'Deposit Received'
       RETURNING id
     )
     INSERT INTO activities (entity_type, entity_id, note, created_by)
     SELECT 'order', id, $2, $3 FROM upd`,
    [
      orderId,
      `Milestone: PO Issued (purchase order ${poRef} emailed to ${supplier} at the supplier base price USD ${formatMoney(base)}${providerId ? `, Resend id ${providerId}` : ""})`,
      actor,
    ],
  );
}

// Builds the purchase order at the supplier's original base price, emails it to the winning supplier
// and moves the order from Deposit Received to PO Issued once Resend accepts it. Never throws.
export async function issuePurchaseOrder(orderId: string, actor: string): Promise<StepResult> {
  try {
    const rows = await query<PoRow>(
      "SELECT o.id, o.reference, o.shipment_stage, o.po_sent_at, sq.base_price, sq.lead_time, sq.valid_until::text AS valid_until, " +
        "sq.created_at AS quoted_at, i.reference AS inquiry_reference, i.category, i.details, b.company_name, b.contact_name, " +
        "b.email AS buyer_email, b.atoll, s.company_name AS supplier_company, s.contact_name AS supplier_contact, s.email AS supplier_email " +
        "FROM orders o JOIN supplier_quotes sq ON sq.id = o.supplier_quote_id JOIN inquiries i ON i.id = sq.inquiry_id " +
        "LEFT JOIN buyers b ON b.id = i.buyer_id JOIN suppliers s ON s.id = sq.supplier_id WHERE o.id = $1",
      [orderId],
    );
    const order = rows[0];
    if (!order) return { result: "failed", error: "order has no supplier quote" };
    if (order.po_sent_at) return { result: "already_sent", error: null };
    if (order.shipment_stage !== "Deposit Received") return { result: "failed", error: `order is at ${order.shipment_stage}, not Deposit Received` };

    const inquiryRef = order.inquiry_reference ?? `CRM-${String(order.id).padStart(5, "0")}`;
    const poRef = `PO-${inquiryRef}`;
    const base = Number(order.base_price);
    const supplierName = order.supplier_company ?? "the supplier";
    const supplierEmail = (order.supplier_email ?? "").trim().toLowerCase();
    if (!EMAIL_RE.test(supplierEmail)) {
      await note("order", order.id, `Purchase order ${poRef} not sent: the supplier has no valid email.`, actor);
      return { result: "failed", error: "the supplier has no valid email" };
    }

    const claim = await claimDispatch("supplier_po", "order", order.id, "", supplierEmail);
    if (!claim) {
      const state = await dispatchStatus("supplier_po", "order", order.id, "");
      if (state?.status === "sent") {
        await finalizePurchaseOrder(order.id, poRef, supplierName, base, null, actor);
        return { result: "already_sent", error: null };
      }
      return { result: "in_progress", error: null };
    }

    let sent: SendResult;
    try {
      if (!hasBlobStorage()) throw new Error("file storage is not configured");
      const items = anonymousItems(order) || "As per our request for quotation.";
      const pdf = await buildPurchaseOrderPdf({
        reference: poRef,
        orderReference: order.reference ?? `#${order.id}`,
        inquiryReference: inquiryRef,
        issuedAt: new Date(),
        supplier: { company: order.supplier_company ?? "", contact: order.supplier_contact ?? "", email: supplierEmail },
        category: order.category ?? "",
        items,
        basePrice: base,
        leadTime: order.lead_time,
        quotedAt: order.quoted_at,
        quoteValidUntil: order.valid_until,
      });
      const filename = `Purchase Order ${poRef}.pdf`;
      const content = Buffer.from(pdf);
      const blob = await uploadToBlob("order", order.id, filename, content, "application/pdf");
      const stored = await query(
        "INSERT INTO attachments (entity_type, entity_id, document_type, original_filename, content_type, size_bytes, blob_url, " +
          "blob_pathname, idempotency_key, uploaded_by) VALUES ('order', $1, $2, $3, 'application/pdf', $4, $5, $6, $7, 'automation') " +
          "ON CONFLICT (idempotency_key) DO NOTHING RETURNING id",
        [order.id, PURCHASE_ORDER_DOCUMENT_TYPE, filename, content.length, blob.url, blob.pathname, `po:order:${order.id}`],
      );
      if (!stored.length) await removeBlob(blob.url);

      sent = await sendEmail(
        supplierEmail,
        `Purchase Order ${poRef} - Nile Supplies`,
        `Purchase Order ${poRef}`,
        [
          `Dear ${order.supplier_contact || supplierName},`,
          PO_EMAIL_TEXT,
          [`Purchase order: ${poRef}`, `Amount: USD ${formatMoney(base)} (your quoted price)`, `Lead time: ${order.lead_time}`],
          "The purchase order is attached. Please reply to confirm receipt and the expected ready date.",
        ],
        { from: businessFrom(), attachments: [{ filename, content }] },
      );
    } catch (err) {
      sent = { id: null, error: message(err) };
    }
    await finishDispatch(claim, sent);

    if (sent.error) {
      await note("order", order.id, `Purchase order ${poRef} to ${supplierEmail} failed: ${sent.error}. Stage stays Deposit Received.`, actor);
      console.error("supplier-quote: purchase order failed", JSON.stringify({ order: order.id, error: sent.error }));
      return { result: "failed", error: sent.error };
    }
    await finalizePurchaseOrder(order.id, poRef, supplierName, base, sent.id, actor);
    console.log("supplier-quote: purchase order sent", JSON.stringify({ order: order.id, providerId: sent.id }));
    return { result: "sent", error: null };
  } catch (err) {
    console.error("supplier-quote: purchase order error", message(err));
    return { result: "failed", error: message(err) };
  }
}
