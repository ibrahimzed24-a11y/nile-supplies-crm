import { query } from "@/lib/db";
import { MAX_UPLOAD_BYTES, SWIFT_RECEIPT_DOCUMENT_TYPE, checkFileContent, cleanFilename, fileExtension, hasBlobStorage, isUploadedFile, removeBlob, uploadToBlob } from "@/lib/files";
import { formatMoney } from "@/lib/quote";
import { issuePurchaseOrder } from "@/lib/supplier-quote";
import { hashToken, isToken } from "@/lib/tokens";

export const dynamic = "force-dynamic";
export const maxDuration = 60;

const RECEIPT_TYPES: Record<string, string> = { ".pdf": "application/pdf", ".jpg": "image/jpeg", ".jpeg": "image/jpeg", ".png": "image/png" };
const ALLOWED_ORIGINS = ["https://crm.nilesupplies.com", "https://nilesupplies.com", "https://www.nilesupplies.com"];

type QuoteRow = { id: string; pi_reference: string | null; total: string; inquiry_reference: string | null };

// The buyer's approval: one POST with the SWIFT receipt. The token is consumed, the order created at
// Deposit Received and the receipt recorded in a single statement, then the PO goes to the supplier.
export async function POST(request: Request, { params }: { params: Promise<{ token: string }> }) {
  const { token } = await params;
  const back = (query: string) =>
    new Response(null, { status: 303, headers: { Location: `/approve-quote/${isToken(token) ? token : "invalid"}?${query}`, "Cache-Control": "no-store" } });
  if (!isToken(token)) return back("error=server");

  // Cross-site form posts are refused; the form is only served from our own pages.
  const origin = request.headers.get("origin");
  if (origin && origin !== new URL(request.url).origin && !ALLOWED_ORIGINS.includes(origin)) return new Response("Forbidden", { status: 403 });

  let form: FormData;
  try {
    form = await request.formData();
  } catch {
    return back("error=file_too_large");
  }
  if (form.get("approve") !== "yes") return back("error=confirm");
  const file = form.get("receipt");
  if (!isUploadedFile(file) || file.size === 0) return back("error=file_missing");
  if (file.size > MAX_UPLOAD_BYTES) return back("error=file_too_large");
  const ext = fileExtension(file.name);
  const contentType = RECEIPT_TYPES[ext];
  if (!contentType) return back("error=file_type");
  if ((await checkFileContent(file)) !== null) return back("error=file_type");
  if (!hasBlobStorage()) return back("error=storage");

  const hash = hashToken(token);
  const quote = (
    await query<QuoteRow>(
      "SELECT sq.id, sq.pi_reference, sq.total, i.reference AS inquiry_reference FROM supplier_quotes sq " +
        "JOIN inquiries i ON i.id = sq.inquiry_id WHERE sq.approval_token_hash = $1 AND sq.pi_sent_at IS NOT NULL " +
        "AND sq.approved_at IS NULL AND sq.approval_expires_at > now()",
      [hash],
    )
  )[0];
  // Not a supplier-link proforma: try a quote built from a supplier's emailed reply.
  if (!quote) return approveEmailedQuote(hash, file, contentType, back);

  const filename = cleanFilename(file.name);
  let blob: { url: string; pathname: string };
  try {
    blob = await uploadToBlob("order", `sq${quote.id}`, filename, file, contentType);
  } catch (err) {
    console.error("approve-quote: receipt upload failed", err instanceof Error ? err.message : String(err));
    return back("error=storage");
  }

  const inquiryRef = quote.inquiry_reference ?? `INQ-${quote.id}`;
  let orderId: string | null = null;
  for (const reference of [`ORD-${inquiryRef}`, `ORD-${inquiryRef}-S${quote.id}`]) {
    try {
      const rows = await query<{ id: string }>(
        `WITH a AS (
           UPDATE supplier_quotes SET approved_at = now()
           WHERE approval_token_hash = $1 AND approved_at IS NULL AND pi_sent_at IS NOT NULL AND approval_expires_at > now()
           RETURNING id, inquiry_id, supplier_id, total, pi_reference
         ), o AS (
           INSERT INTO orders (reference, inquiry_id, buyer_id, supplier_id, shipment_stage, value_usd, supplier_quote_id)
           SELECT $2, a.inquiry_id, i.buyer_id, a.supplier_id, 'Deposit Received', a.total, a.id FROM a JOIN inquiries i ON i.id = a.inquiry_id
           RETURNING id, inquiry_id
         ), att AS (
           INSERT INTO attachments (entity_type, entity_id, document_type, original_filename, content_type, size_bytes,
                                    blob_url, blob_pathname, idempotency_key, uploaded_by)
           SELECT 'order', o.id, $3, $4, $5, $6, $7, $8, 'swift:sq:' || a.id, 'buyer (approval link)' FROM o, a
         ), act AS (
           INSERT INTO activities (entity_type, entity_id, note, created_by)
           SELECT 'order', o.id, $9, 'buyer (approval link)' FROM o
           UNION ALL
           SELECT 'inquiry', o.inquiry_id, 'Buyer approved proforma invoice ' || COALESCE(a.pi_reference, '') || ' and uploaded the SWIFT receipt; order ' || $2 || ' created.', 'buyer (approval link)' FROM o, a
         )
         SELECT id FROM o`,
        [
          hash,
          reference,
          SWIFT_RECEIPT_DOCUMENT_TYPE,
          filename,
          contentType,
          file.size,
          blob.url,
          blob.pathname,
          `Milestone: Deposit Received (buyer approved ${quote.pi_reference ?? "the proforma"} for USD ${formatMoney(Number(quote.total))} and uploaded the SWIFT receipt)`,
        ],
      );
      orderId = rows[0]?.id ?? null;
      break;
    } catch (err) {
      const code = (err as { code?: string; constraint?: string }).code;
      if (code === "23505" && String((err as { constraint?: string }).constraint ?? "").includes("reference")) continue;
      console.error("approve-quote: approval failed", err instanceof Error ? err.message : String(err));
      await removeBlob(blob.url);
      return back(code === "23505" ? "" : "error=server");
    }
  }
  if (!orderId) {
    // Approved by a parallel request in the meantime: keep only that one's receipt.
    await removeBlob(blob.url);
    return back("");
  }

  // The PO goes out now; a failure stays at Deposit Received with a retry on the order page.
  await issuePurchaseOrder(orderId, "buyer approval");
  return back("approved=1");
}

type EmailedQuoteRow = { id: string; reference: string; total: string; currency: string; inquiry_reference: string | null };

// A quote built from a supplier's emailed reply (7% markup): the same single statement consumes the
// token, creates the order at Deposit Received and records the receipt. The purchase order to the
// supplier is then issued by staff from the order page.
async function approveEmailedQuote(hash: string, file: File, contentType: string, back: (query: string) => Response) {
  const quote = (
    await query<EmailedQuoteRow>(
      "SELECT q.id, q.reference, q.total, q.currency, i.reference AS inquiry_reference FROM quotes q " +
        "JOIN inquiries i ON i.id = q.inquiry_id WHERE q.approval_token_hash = $1 AND q.sent_at IS NOT NULL " +
        "AND q.approved_at IS NULL AND q.approval_expires_at > now()",
      [hash],
    )
  )[0];
  if (!quote) return back("");

  const filename = cleanFilename(file.name);
  let blob: { url: string; pathname: string };
  try {
    blob = await uploadToBlob("order", `q${quote.id}`, filename, file, contentType);
  } catch (err) {
    console.error("approve-quote: receipt upload failed", err instanceof Error ? err.message : String(err));
    return back("error=storage");
  }

  const inquiryRef = quote.inquiry_reference ?? `INQ-Q${quote.id}`;
  let orderId: string | null = null;
  for (const reference of [`ORD-${inquiryRef}`, `ORD-${inquiryRef}-Q${quote.id}`]) {
    try {
      const rows = await query<{ id: string }>(
        `WITH a AS (
           UPDATE quotes SET approved_at = now()
           WHERE approval_token_hash = $1 AND approved_at IS NULL AND sent_at IS NOT NULL AND approval_expires_at > now()
           RETURNING id, inquiry_id, supplier_id, total, currency, reference
         ), o AS (
           INSERT INTO orders (reference, inquiry_id, buyer_id, supplier_id, shipment_stage, value_usd, quote_id)
           SELECT $2, a.inquiry_id, i.buyer_id, a.supplier_id, 'Deposit Received', CASE WHEN a.currency = 'USD' THEN a.total END, a.id
           FROM a JOIN inquiries i ON i.id = a.inquiry_id
           RETURNING id, inquiry_id
         ), att AS (
           INSERT INTO attachments (entity_type, entity_id, document_type, original_filename, content_type, size_bytes,
                                    blob_url, blob_pathname, idempotency_key, uploaded_by)
           SELECT 'order', o.id, $3, $4, $5, $6, $7, $8, 'swift:q:' || a.id, 'buyer (approval link)' FROM o, a
         ), act AS (
           INSERT INTO activities (entity_type, entity_id, note, created_by)
           SELECT 'order', o.id, $9, 'buyer (approval link)' FROM o
           UNION ALL
           SELECT 'inquiry', o.inquiry_id, 'Buyer confirmed price quote ' || a.reference || ' and uploaded the SWIFT receipt; order ' || $2 || ' created.', 'buyer (approval link)' FROM o, a
         )
         SELECT id FROM o`,
        [
          hash,
          reference,
          SWIFT_RECEIPT_DOCUMENT_TYPE,
          filename,
          contentType,
          file.size,
          blob.url,
          blob.pathname,
          `Milestone: Deposit Received (buyer confirmed price quote ${quote.reference} for ${quote.currency} ${formatMoney(Number(quote.total))} and uploaded the SWIFT receipt). The purchase order to the supplier is to be issued by staff.`,
        ],
      );
      orderId = rows[0]?.id ?? null;
      break;
    } catch (err) {
      const code = (err as { code?: string; constraint?: string }).code;
      if (code === "23505" && String((err as { constraint?: string }).constraint ?? "").includes("reference")) continue;
      console.error("approve-quote: approval failed", err instanceof Error ? err.message : String(err));
      await removeBlob(blob.url);
      return back(code === "23505" ? "" : "error=server");
    }
  }
  if (!orderId) {
    await removeBlob(blob.url);
    return back("");
  }
  return back("approved=1");
}
