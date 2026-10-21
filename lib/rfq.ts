import { Resend } from "resend";
import { query } from "@/lib/db";
import { OPS_EMAIL, claimDispatch, cleanEnv, escapeHtml, finishDispatch, type SendResult } from "@/lib/email";
import { fileExtension } from "@/lib/files";
import { detail, parseInquiryDetails } from "@/lib/inquiry-details";
import { suppressSend } from "@/lib/testmode";

// SOP-01 step 2: anonymous request for supplier pricing. Suppliers get the category, the requested
// items, the timeline and the supply list; never the buyer's name, company, email or destination.
export const RFQ_FROM = "Nile Supplies <contact@nilesupplies.com>";
export const AWAITING_SUPPLIER_PRICING = "awaiting_supplier_pricing";
// One email per run: our own copy in To plus at most 49 suppliers in BCC, so 50 recipients at most.
export const MAX_RFQ_SUPPLIERS = 49;
const MAX_ATTACHMENT_BYTES = 8 * 1024 * 1024;
const BLOB_HOST = ".blob.vercel-storage.com";
export const DESTINATION_WORDS = ["Maldives", "Malé", "Male", "المالديف", "ماليه"];
const PHONES: [string, string][] = [
  ["Egypt / مصر", "+20 120 345 5111"],
  ["Maldives / المالديف", "+960 923 0264"],
];

export type RfqOutcome = {
  result: "sent" | "failed" | "no_suppliers" | "already_handled" | "skipped";
  matched: number;
  attached: number;
  attachmentErrors: number;
  providerId: string | null;
  error: string | null;
  status: string;
};

type InquiryRow = {
  id: string;
  reference: string | null;
  category: string | null;
  details: string | null;
  status: string;
  company_name: string | null;
  contact_name: string | null;
  email: string | null;
  atoll: string | null;
  is_test: boolean;
};

type FileRow = { id: string; original_filename: string; blob_url: string | null };

// The categories an inquiry covers: its own category plus the category of each requested item
// ("- Tomatoes (Fresh Produce): 5 MT"), so a Multiple Categories request reaches the suppliers of
// every category in it. Lower case, for matching.
export function inquiryCategories(category: string, details: string | null) {
  const found = new Set<string>();
  if (category) found.add(category.toLowerCase());
  for (const m of (details ?? "").matchAll(/^\s*-\s.*\(([^()\n]{2,60})\)\s*(?::|$)/gm)) found.add(m[1].trim().toLowerCase());
  return [...found];
}

// Active Egyptian suppliers whose covered category (one, or several separated by , ; / |) is one of
// the inquiry's categories.
const MATCH_SQL =
  "SELECT DISTINCT lower(trim(email)) AS email FROM suppliers_avl WHERE is_active AND country = 'Egypt' AND is_test = $3 " +
  "AND EXISTS (SELECT 1 FROM regexp_split_to_table(category, '\\s*[,;/|]\\s*') c WHERE lower(trim(c)) = ANY($1::text[])) ORDER BY 1 LIMIT $2";

const oneLine = (s: string, max: number) => s.replace(/[\r\n\t]+/g, " ").trim().slice(0, max);
const escapeRegex = (s: string) => s.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");

// Removes buyer identifiers, email addresses, phone numbers and links from free text.
export function redactBuyer(text: string, identifiers: (string | null | undefined)[]) {
  let out = text
    .replace(/[^\s@<>()]+@[^\s@<>()]+\.[^\s@<>()]+/g, "[removed]")
    .replace(/https?:\/\/\S+|www\.\S+/gi, "[removed]")
    .replace(/\+\d[\d\s().-]{6,}\d|\b\d{9,}\b/g, "[removed]");
  const values = [...new Set(identifiers.map((v) => (v ?? "").trim()).filter((v) => v.length >= 3))];
  values.sort((a, b) => b.length - a.length);
  for (const value of values) {
    out = out.replace(new RegExp(`(?<![\\p{L}\\p{N}])${escapeRegex(value)}(?![\\p{L}\\p{N}])`, "giu"), "[removed]");
  }
  return out;
}

export function buildEmail(category: string, reference: string, items: string, requiredBy: string, attached: number) {
  const c = escapeHtml(category);
  const ref = escapeHtml(reference);
  const phones = PHONES.map(
    ([label, number]) =>
      `<div>${label}: <a href="tel:${number.replace(/\s+/g, "")}" style="color:#143d24">${number}</a></div>`,
  ).join("");
  const html = `<div style="font-family:Arial,sans-serif;font-size:14px;line-height:1.6;color:#1f2a1f;max-width:640px">
<div dir="ltr" lang="en">
<h2 style="font-family:Georgia,serif;color:#143d24;margin:0 0 4px">New Quote Request: ${c}</h2>
<p style="margin:0 0 16px;color:#6b6b6b">Reference ${ref}</p>
<p>Dear Supplier,</p>
<p>Nile Supplies has a new request in the <strong>${c}</strong> category. Please send us your best offer for the items below, including:</p>
<ul>
<li>Unit prices <strong>EXW</strong> (ex works, your facility) and <strong>FOB</strong> (Egyptian port of loading), with the currency</li>
<li>Your <strong>preparation / lead time</strong> until the goods are ready for loading</li>
<li>Packing, minimum order quantity and how long the prices are valid</li>
</ul>
${requiredBy ? `<p><strong>Required by:</strong> ${escapeHtml(requiredBy)}</p>` : ""}
<p><strong>Requested items:</strong></p>
<div style="white-space:pre-wrap;background:#f5f3ee;border-radius:8px;padding:12px">${escapeHtml(items)}</div>
${attached ? "<p>The supply list is attached to this email.</p>" : ""}
<p>Please reply to this email with your quotation.</p>
</div>
<hr style="border:none;border-top:1px solid #ddd;margin:24px 0">
<div dir="rtl" lang="ar" style="text-align:right">
<h2 style="font-family:Georgia,serif;color:#143d24;margin:0 0 4px">طلب تسعير جديد: ${c}</h2>
<p style="margin:0 0 16px;color:#6b6b6b">المرجع ${ref}</p>
<p>السادة الموردين الكرام،</p>
<p>لدى Nile Supplies طلب جديد ضمن فئة <strong>${c}</strong>. نرجو إرسال أفضل عرض أسعار للأصناف المطلوبة الموضحة أعلاه، على أن يشمل:</p>
<ul>
<li>سعر الوحدة <strong>EXW</strong> (تسليم أرض المصنع) و<strong>FOB</strong> (تسليم ميناء الشحن المصري)، مع ذكر العملة</li>
<li><strong>مدة التجهيز</strong> حتى تصبح البضاعة جاهزة للتحميل</li>
<li>طريقة التعبئة والحد الأدنى للطلب ومدة صلاحية الأسعار</li>
</ul>
${requiredBy ? `<p><strong>مطلوب قبل:</strong> ${escapeHtml(requiredBy)}</p>` : ""}
${attached ? "<p>قائمة التوريد مرفقة بهذه الرسالة.</p>" : ""}
<p>يرجى الرد على هذه الرسالة بعرض السعر.</p>
</div>
<hr style="border:none;border-top:1px solid #ddd;margin:24px 0">
<p style="margin:0"><strong>Nile Supplies</strong> · ${OPS_EMAIL}</p>
<div dir="ltr">${phones}</div>
</div>`;
  const text = [
    `New Quote Request / طلب تسعير جديد: ${category} (${reference})`,
    "Dear Supplier,",
    `Nile Supplies has a new request in the ${category} category. Please send your best offer with unit prices EXW and FOB (Egyptian port of loading) with the currency, your preparation / lead time, packing, minimum order quantity and price validity.`,
    requiredBy ? `Required by / مطلوب قبل: ${requiredBy}` : "",
    `Requested items / الأصناف المطلوبة:\n${items}`,
    attached ? "The supply list is attached. / قائمة التوريد مرفقة." : "",
    `لدى Nile Supplies طلب جديد ضمن فئة ${category}. نرجو إرسال أفضل عرض أسعار يشمل سعر الوحدة EXW وFOB مع ذكر العملة، ومدة التجهيز، وطريقة التعبئة والحد الأدنى للطلب ومدة صلاحية الأسعار.`,
    "Please reply to this email with your quotation. / يرجى الرد على هذه الرسالة بعرض السعر.",
    `Nile Supplies · ${OPS_EMAIL}`,
    ...PHONES.map(([label, number]) => `${label}: ${number}`),
  ]
    .filter(Boolean)
    .join("\n\n");
  return { html, text };
}

async function note(inquiryId: string, text: string) {
  await query(
    "INSERT INTO activities (entity_type, entity_id, note, created_by) VALUES ('inquiry', $1, $2, 'automation: supplier RFQ')",
    [inquiryId, text],
  );
}

// Downloads the stored files through their Blob URLs. A file that cannot be fetched is left out
// and logged; the RFQ still goes out.
async function loadAttachments(inquiryId: string, reference: string) {
  const files = await query<FileRow>(
    "SELECT id, original_filename, blob_url FROM attachments WHERE entity_type = 'inquiry' AND entity_id = $1 " +
      "AND document_type IN ('Supply List', 'Buyer Document') ORDER BY id LIMIT 5",
    [inquiryId],
  );
  const attachments: { filename: string; content: Buffer }[] = [];
  let failed = 0;
  let total = 0;
  for (const [i, file] of files.entries()) {
    try {
      if (!file.blob_url) throw new Error("no stored URL");
      const url = new URL(file.blob_url);
      if (url.protocol !== "https:" || !url.hostname.endsWith(BLOB_HOST)) throw new Error("not a Blob URL");
      const res = await fetch(url, { cache: "no-store", signal: AbortSignal.timeout(15_000) });
      if (!res.ok) throw new Error(`download returned HTTP ${res.status}`);
      const content = Buffer.from(await res.arrayBuffer());
      if (content.length === 0) throw new Error("empty file");
      if (total + content.length > MAX_ATTACHMENT_BYTES) throw new Error("attachments too large");
      total += content.length;
      // A neutral name: the buyer's own filename can carry their company name.
      attachments.push({ filename: `${reference}-supply-list-${i + 1}${fileExtension(file.original_filename)}`, content });
    } catch (err) {
      failed++;
      console.error(
        "rfq: attachment skipped",
        JSON.stringify({ attachment: file.id, reason: err instanceof Error ? err.message : String(err) }),
      );
    }
  }
  return { attachments, failed };
}

// Emails the matching Egyptian suppliers once per inquiry and moves the inquiry from New to
// Awaiting Supplier Pricing only when Resend accepts the email. Never throws.
export async function dispatchSupplierRfq(inquiryId: string): Promise<RfqOutcome> {
  const outcome: RfqOutcome = {
    result: "skipped",
    matched: 0,
    attached: 0,
    attachmentErrors: 0,
    providerId: null,
    error: null,
    status: "new",
  };
  try {
    const rows = await query<InquiryRow>(
      "SELECT i.id, i.reference, i.category, i.details, i.status, i.is_test, b.company_name, b.contact_name, b.email, b.atoll " +
        "FROM inquiries i LEFT JOIN buyers b ON b.id = i.buyer_id WHERE i.id = $1",
      [inquiryId],
    );
    const inquiry = rows[0];
    if (!inquiry) return { ...outcome, error: "inquiry not found" };
    outcome.status = inquiry.status;
    if (inquiry.status !== "new") return outcome;

    const category = oneLine(inquiry.category ?? "", 100);
    const reference = inquiry.reference ?? `CRM-${String(inquiryId).padStart(5, "0")}`;
    const categories = inquiryCategories(category, inquiry.details);
    const suppliers = categories.length
      ? await query<{ email: string }>(MATCH_SQL, [categories, MAX_RFQ_SUPPLIERS, inquiry.is_test === true])
      : [];
    // A test inquiry never emails live suppliers; it only records how many would have matched.
    const liveMatches =
      inquiry.is_test && categories.length
        ? (await query<{ email: string }>(MATCH_SQL, [categories, MAX_RFQ_SUPPLIERS, false])).length
        : null;
    outcome.matched = suppliers.length;
    if (!suppliers.length) {
      outcome.result = "no_suppliers";
      await note(
        inquiry.id,
        liveMatches === null
          ? `Supplier RFQ not sent: no active Egyptian supplier in suppliers_avl covers "${categories.join(", ") || "none"}". Status stays New.`
          : `Test inquiry: no supplier RFQ sent. ${liveMatches} active live supplier(s) cover "${categories.join(", ")}" and would receive it for a real inquiry. Status stays New.`,
      );
      console.log("rfq: no matching suppliers", JSON.stringify({ inquiry: inquiry.id, category, categories, liveMatches }));
      return outcome;
    }

    const dispatchId = await claimDispatch("supplier_rfq", "inquiry", inquiry.id, "", `${suppliers.length} supplier(s) in BCC`);
    if (!dispatchId) return { ...outcome, result: "already_handled" };

    const parsed = parseInquiryDetails(inquiry.details);
    const identifiers = [
      inquiry.company_name,
      inquiry.contact_name,
      inquiry.email,
      inquiry.atoll,
      parsed.contactName,
      parsed.contactEmail,
      detail(parsed, "Company"),
      detail(parsed, "Delivery location"),
      ...[inquiry.contact_name, parsed.contactName].flatMap((n) => (n ?? "").split(/\s+/)).filter((w) => w.length >= 4),
      ...DESTINATION_WORDS,
    ];
    const items =
      redactBuyer(parsed.message || "", identifiers).slice(0, 5000).trim() ||
      "Please see the attached supply list. / يرجى الاطلاع على قائمة التوريد المرفقة.";
    const required = detail(parsed, "Required by");
    const requiredBy = /^\d{4}-\d{2}-\d{2}$/.test(required) ? required : "";
    const { attachments, failed } = await loadAttachments(inquiry.id, reference);
    outcome.attached = attachments.length;
    outcome.attachmentErrors = failed;
    const { html, text } = buildEmail(category, reference, items, requiredBy, attachments.length);
    const subject = `New Quote Request / طلب تسعير جديد : ${category} - Nile Supplies`;

    let sent: SendResult;
    const key = cleanEnv(process.env.RESEND_API_KEY);
    // Test inquiries only reach test suppliers, and nothing is sent in test mode.
    const suppressed = suppressSend(inquiry.is_test ? [] : suppliers.map((s) => s.email), subject);
    if (inquiry.is_test || suppressed) {
      sent = suppressed ?? { id: `suppressed:${Date.now().toString(36)}`, error: null };
    } else if (!key) {
      sent = { id: null, error: "RESEND_API_KEY is not set" };
    } else {
      try {
        const { data, error } = await new Resend(key).emails.send({
          from: RFQ_FROM,
          to: OPS_EMAIL,
          bcc: suppliers.map((s) => s.email),
          replyTo: OPS_EMAIL,
          subject,
          html,
          text,
          ...(attachments.length ? { attachments } : {}),
        });
        if (error) sent = { id: null, error: `${error.name} ${error.message}`.trim() };
        else sent = data?.id ? { id: data.id, error: null } : { id: null, error: "Resend returned no message id" };
      } catch (err) {
        sent = { id: null, error: err instanceof Error ? err.message : String(err) };
      }
    }
    if (sent.error) sent = { id: null, error: sent.error.slice(0, 300) };
    await finishDispatch(dispatchId, sent);
    outcome.providerId = sent.id;
    outcome.error = sent.error;

    const filesNote = attachments.length ? `, ${attachments.length} file(s) attached` : "";
    const skippedNote = failed ? `, ${failed} file(s) could not be downloaded and were left out` : "";
    if (sent.error) {
      outcome.result = "failed";
      await note(inquiry.id, `Supplier RFQ to ${suppliers.length} supplier(s) failed: ${sent.error}. Status stays New.`);
    } else {
      outcome.result = "sent";
      const updated = await query<{ status: string }>(
        "UPDATE inquiries SET status = $2 WHERE id = $1 AND status = 'new' RETURNING status",
        [inquiry.id, AWAITING_SUPPLIER_PRICING],
      );
      if (updated.length) outcome.status = AWAITING_SUPPLIER_PRICING;
      await note(
        inquiry.id,
        `Supplier RFQ emailed in BCC to ${suppliers.length} supplier(s) for "${category}" (Resend id ${sent.id}${filesNote}${skippedNote}). Status: Awaiting Supplier Pricing.`,
      );
    }
    console.log(
      "rfq: result",
      JSON.stringify({
        inquiry: inquiry.id,
        result: outcome.result,
        matched: suppliers.length,
        attached: attachments.length,
        attachmentErrors: failed,
        providerId: sent.id,
        error: sent.error,
      }),
    );
    return outcome;
  } catch (err) {
    const message = err instanceof Error ? err.message : String(err);
    console.error("rfq: dispatch failed", message);
    return { ...outcome, result: "failed", error: message.slice(0, 300) };
  }
}
