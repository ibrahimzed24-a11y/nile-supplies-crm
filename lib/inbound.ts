import { recordBuyerReply } from "@/lib/buyer-outreach";
import { Resend } from "resend";
import { query } from "@/lib/db";
import { OPS_EMAIL, businessFrom, claimDispatch, escapeHtml, finishDispatch, type SendResult } from "@/lib/email";
import { ALLOWED_EXTENSIONS, cleanFilename, fileExtension, hasBlobStorage, uploadToBlob } from "@/lib/files";
import { detail, parseInquiryDetails } from "@/lib/inquiry-details";
import { buildPriceQuotePdf } from "@/lib/price-quote";
import { redactBuyer } from "@/lib/rfq";
import { approvalUrl, newToken } from "@/lib/tokens";
import { suppressSend } from "@/lib/testmode";

// Blind broker workflow: a supplier's emailed reply to an RFQ becomes a scrubbed quote with exactly 7%
// on every supplier base price, saved under the matched inquiry and emailed once to the buyer.
export const INBOUND_MARKUP_PERCENT = 7;
export const MARKED_UP_STATUS = "Marked Up & Ready";
export const INBOUND_QUOTE_BODY =
  "We have secured the availability and pricing for your requested items. Please review the attached quote (inclusive of all sourcing fees) and click the link below to confirm your order.";
export const inboundQuoteSubject = (reference: string) => `Nile Supplies - Price Quote & Availability Confirmed ${reference}`;

const INTERNAL_DOCUMENT_TYPE = "Supplier Quote (internal)";
const QUOTE_DOCUMENT_TYPE = "Price Quote";
const MAX_ATTACHMENTS = 10;
const MAX_ATTACHMENT_BYTES = 10 * 1024 * 1024;
const APPROVAL_DAYS = 14;
const CLOSED = ["won", "lost", "closed"];
const REFERENCE = /\b(?:WEB|CRM)-\d{5}\b/gi;
const EMAIL_RE = /^[^@\s<>]+@[^@\s<>]+\.[^@\s<>]+$/;
const GENERIC_DOMAINS = new Set(["gmail", "googlemail", "yahoo", "hotmail", "outlook", "live", "msn", "icloud", "me", "aol", "proton", "protonmail", "mail", "yandex", "gmx", "zoho", "com", "co", "net", "org"]);
const GENERIC_LOCAL = new Set(["info", "sales", "contact", "admin", "office", "export", "exports", "orders", "support", "hello", "mail", "quotes", "trade"]);
const CONTENT_TYPES: Record<string, string> = {
  ".pdf": "application/pdf",
  ".xlsx": "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
  ".xls": "application/vnd.ms-excel",
  ".csv": "text/csv",
  ".docx": "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
  ".doc": "application/msword",
  ".jpg": "image/jpeg",
  ".jpeg": "image/jpeg",
  ".png": "image/png",
};

type ReceivedEmail = {
  id: string;
  from: string | null;
  to: string[] | string | null;
  cc?: string[] | string | null;
  subject: string | null;
  html: string | null;
  text: string | null;
  headers: Record<string, string> | null;
};
type InboundAttachment = {
  id: string;
  filename?: string | null;
  size: number;
  content_type: string;
  content_disposition?: string | null;
  download_url: string;
};
type InquiryRow = {
  id: string;
  reference: string;
  category: string | null;
  details: string | null;
  status: string;
  company_name: string | null;
  contact_name: string | null;
  email: string | null;
  atoll: string | null;
};
type SupplierRow = {
  supplier_id: string | null;
  avl_company: string | null;
  company_name: string | null;
  contact_name: string | null;
  email: string | null;
  phone: string | null;
};
type PriceLine = { text: string; base: number[]; marked: number[]; currencies: string[]; total: boolean };
type Matched = "reference" | "in_reply_to";
export type InboundOutcome = { status: "quoted" | "held" | "ignored" | "duplicate"; detail: string };
type Result = { status: "quoted" | "held" | "ignored"; detail: string; inquiryId?: string; matchedBy?: Matched; quoteId?: string };

const INQUIRY_SELECT =
  "SELECT i.id, i.reference, i.category, i.details, i.status, b.company_name, b.contact_name, b.email, b.atoll " +
  "FROM inquiries i LEFT JOIN buyers b ON b.id = i.buyer_id ";

// ---------- Claiming: one processing run per received email ----------

async function claimInbound(emailId: string, webhookId: string) {
  const rows = await query<{ id: string }>(
    "INSERT INTO inbound_emails (resend_email_id, webhook_id) VALUES ($1, $2) " +
      "ON CONFLICT (resend_email_id) DO UPDATE SET attempts = inbound_emails.attempts + 1, status = 'processing', updated_at = now() " +
      "WHERE inbound_emails.status = 'failed' OR (inbound_emails.status = 'processing' AND inbound_emails.updated_at < now() - interval '10 minutes') " +
      "RETURNING id",
    [emailId, webhookId || null],
  );
  return rows[0]?.id ?? null;
}

async function record(id: string, status: string, text: string, r: Partial<Result>) {
  await query(
    "UPDATE inbound_emails SET status = $2, detail = $3, inquiry_id = COALESCE($4::bigint, inquiry_id), " +
      "matched_by = COALESCE($5, matched_by), quote_id = COALESCE($6::bigint, quote_id), updated_at = now() WHERE id = $1",
    [id, status, text.slice(0, 500), r.inquiryId ?? null, r.matchedBy ?? null, r.quoteId ?? null],
  );
}

async function note(inquiryId: string, text: string) {
  await query("INSERT INTO activities (entity_type, entity_id, note, created_by) VALUES ('inquiry', $1, $2, 'inbound email')", [inquiryId, text]);
}

// ---------- Matching the inquiry ----------

function normalizeId(id: string) {
  return id.trim().replace(/^<|>$/g, "").toLowerCase();
}

function messageIds(value: string | undefined) {
  if (!value) return [];
  const bracketed = value.match(/<[^<>\s]+>/g);
  return (bracketed ?? value.split(/\s+/)).map(normalizeId).filter((v) => v.includes("@"));
}

function headerMap(headers: Record<string, string> | null | undefined) {
  const out: Record<string, string> = {};
  for (const [k, v] of Object.entries(headers ?? {})) out[k.toLowerCase()] = String(v);
  return out;
}

async function byReference(reference: string) {
  return (await query<InquiryRow>(INQUIRY_SELECT + "WHERE upper(i.reference) = upper($1)", [reference]))[0] ?? null;
}

async function byId(id: string) {
  return (await query<InquiryRow>(INQUIRY_SELECT + "WHERE i.id = $1", [id]))[0] ?? null;
}

// In-Reply-To / References against the Message-ID of each sent RFQ. Message-IDs not yet known are
// read from Resend for the most recent RFQs and kept, so later replies match from the database.
async function byMessageIds(resend: Resend, ids: string[]) {
  if (!ids.length) return null;
  const uuids = ids.flatMap((id) => id.match(/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/g) ?? []);
  const find = async () =>
    (
      await query<{ entity_id: string }>(
        "SELECT entity_id FROM email_dispatches WHERE kind = 'supplier_rfq' AND entity_type = 'inquiry' " +
          "AND (lower(message_id) = ANY($1::text[]) OR provider_id = ANY($2::text[])) ORDER BY id DESC LIMIT 1",
        [ids, uuids],
      )
    )[0]?.entity_id ?? null;
  let found = await find();
  if (!found) {
    const pending = await query<{ id: string; provider_id: string }>(
      "SELECT id, provider_id FROM email_dispatches WHERE kind = 'supplier_rfq' AND status = 'sent' AND provider_id IS NOT NULL " +
        "AND message_id IS NULL ORDER BY id DESC LIMIT 10",
      [],
    );
    for (const row of pending) {
      try {
        const res = (await resend.emails.get(row.provider_id)) as unknown as { data: { message_id?: string | null } | null };
        const mid = res.data?.message_id ? normalizeId(res.data.message_id) : "";
        if (mid) await query("UPDATE email_dispatches SET message_id = $2 WHERE id = $1", [row.id, mid]);
      } catch {
        // Left for a later reply to fill.
      }
      await new Promise((r) => setTimeout(r, 300));
    }
    if (pending.length) found = await find();
  }
  return found ? byId(found) : null;
}

async function findSupplier(address: string) {
  return (
    (
      await query<SupplierRow>(
        "SELECT a.supplier_id, a.company_name AS avl_company, s.company_name, s.contact_name, s.email, s.phone " +
          "FROM suppliers_avl a LEFT JOIN suppliers s ON s.id = a.supplier_id WHERE lower(a.email) = lower($1) AND a.is_active " +
          "UNION ALL SELECT s.id, NULL, s.company_name, s.contact_name, s.email, s.phone FROM suppliers s WHERE lower(s.email) = lower($1) " +
          "LIMIT 1",
        [address],
      )
    )[0] ?? null
  );
}

function senderParts(from: string) {
  const m = from.match(/^\s*"?([^"<]*)"?\s*<([^>]+)>\s*$/);
  const address = (m ? m[2] : from).trim().toLowerCase();
  return { address: EMAIL_RE.test(address) ? address : "", name: (m ? m[1] : "").trim() };
}

// ---------- Text: reply body and attachments ----------

function htmlToText(html: string, keepQuotes: boolean) {
  let s = html.replace(/<(style|script|head)[\s\S]*?<\/\1>/gi, " ");
  if (!keepQuotes) s = s.replace(/<blockquote[\s\S]*?<\/blockquote>/gi, "\n").replace(/<div[^>]*class="?gmail_quote[\s\S]*$/i, "\n");
  return s
    .replace(/<br\s*\/?>/gi, "\n")
    .replace(/<\/(p|div|tr|li|h[1-6]|table)>/gi, "\n")
    .replace(/<\/t[dh]>/gi, "  ")
    .replace(/<[^>]+>/g, " ")
    .replace(/&nbsp;/gi, " ")
    .replace(/&lt;/gi, "<")
    .replace(/&gt;/gi, ">")
    .replace(/&quot;/gi, '"')
    .replace(/&#39;|&apos;/gi, "'")
    .replace(/&#(\d+);/g, (_m: string, n: string) => String.fromCharCode(Number(n)))
    .replace(/&amp;/gi, "&");
}

const QUOTE_START = [/^on\s.+wrote:?$/i, /^-{2,}\s*(original|forwarded) message/i, /^from:\s.+/i, /^sent from my /i, /^في\s.+كتب/, /^_{5,}$/];
const SIGN_OFF = [
  /^--\s*$/,
  /^(best|kind|warm|warmest)?\s*regards[,.!\s]*$/i,
  /^(many\s+)?thanks?(\s+you)?(\s+so\s+much)?[,.!\s]*$/i,
  /^(sincerely|cheers|respectfully)[,.!\s]*$/i,
  /^yours\s+(truly|faithfully|sincerely)[,.\s]*$/i,
  /^مع\s+(خالص\s+)?(تحياتي|التحية|الشكر)/,
  /^(شكرا|شكراً)[,.!\s،]*$/,
  /^وتفضلوا\s+بقبول/,
];

// Drops the quoted original and everything from the signature down.
function stripReply(text: string) {
  const out: string[] = [];
  for (const raw of text.replace(/\r\n?/g, "\n").split("\n")) {
    const line = raw.trim();
    if (QUOTE_START.some((r) => r.test(line)) || SIGN_OFF.some((r) => r.test(line))) break;
    if (line.startsWith(">")) continue;
    out.push(line);
  }
  return out.join("\n");
}

function looksValid(ext: string, buf: Buffer) {
  switch (ext) {
    case ".pdf":
      return buf.subarray(0, 5).toString("latin1") === "%PDF-";
    case ".png":
      return buf[0] === 0x89 && buf.subarray(1, 4).toString("latin1") === "PNG";
    case ".jpg":
    case ".jpeg":
      return buf[0] === 0xff && buf[1] === 0xd8 && buf[2] === 0xff;
    case ".xlsx":
    case ".docx":
      return buf[0] === 0x50 && buf[1] === 0x4b && buf[2] === 0x03 && buf[3] === 0x04;
    case ".xls":
    case ".doc":
      return buf[0] === 0xd0 && buf[1] === 0xcf && buf[2] === 0x11 && buf[3] === 0xe0;
    case ".csv":
      return !buf.subarray(0, 4096).includes(0);
    default:
      return false;
  }
}

async function pdfText(buf: Buffer) {
  try {
    const { extractText } = await import("unpdf");
    const { text } = await extractText(new Uint8Array(buf), { mergePages: true });
    return Array.isArray(text) ? text.join("\n") : String(text ?? "");
  } catch (err) {
    console.error("inbound: could not read PDF text", err instanceof Error ? err.message : String(err));
    return "";
  }
}

// The supplier's original files are validated and kept on the inquiry for staff only; they are
// never forwarded. Logos and other inline images are not kept at all.
async function storeAttachments(emailId: string, inquiryId: string, files: InboundAttachment[]) {
  const texts: string[] = [];
  const notes: string[] = [];
  if (files.length > MAX_ATTACHMENTS) notes.push(`${files.length - MAX_ATTACHMENTS} attachment(s) over the limit of ${MAX_ATTACHMENTS} were ignored`);
  for (const file of files.slice(0, MAX_ATTACHMENTS)) {
    const name = cleanFilename(file.filename || "attachment");
    const ext = fileExtension(name);
    const type = (file.content_type || "").toLowerCase();
    if ((file.content_disposition ?? "").toLowerCase() === "inline" && type.startsWith("image/")) continue;
    if (!ALLOWED_EXTENSIONS.includes(ext)) {
      notes.push(`${name}: file type not accepted`);
      continue;
    }
    if (!file.size || file.size > MAX_ATTACHMENT_BYTES) {
      notes.push(`${name}: empty or larger than 10 MB`);
      continue;
    }
    if (!/^https:\/\//i.test(file.download_url ?? "")) {
      notes.push(`${name}: no download link`);
      continue;
    }
    let buf: Buffer;
    try {
      const res = await fetch(file.download_url, { signal: AbortSignal.timeout(20000) });
      if (!res.ok) throw new Error(`HTTP ${res.status}`);
      buf = Buffer.from(await res.arrayBuffer());
    } catch {
      notes.push(`${name}: download failed`);
      continue;
    }
    if (buf.length === 0 || buf.length > MAX_ATTACHMENT_BYTES || !looksValid(ext, buf)) {
      notes.push(`${name}: content does not match its file type`);
      continue;
    }
    const key = `inbound:${emailId}:${file.id}`;
    const exists = await query("SELECT 1 FROM attachments WHERE idempotency_key = $1", [key]);
    if (!exists.length && hasBlobStorage()) {
      const blob = await uploadToBlob("inquiry", inquiryId, name, buf, CONTENT_TYPES[ext]);
      await query(
        "INSERT INTO attachments (entity_type, entity_id, document_type, original_filename, content_type, size_bytes, blob_url, blob_pathname, idempotency_key, uploaded_by) " +
          "VALUES ('inquiry', $1, $2, $3, $4, $5, $6, $7, $8, 'inbound email') ON CONFLICT (idempotency_key) DO NOTHING",
        [inquiryId, INTERNAL_DOCUMENT_TYPE, name, CONTENT_TYPES[ext], buf.length, blob.url, blob.pathname, key],
      );
    }
    if (ext === ".pdf") texts.push(await pdfText(buf));
    else if (ext === ".csv") texts.push(buf.toString("utf8").replace(/"/g, "").replace(/[;\t]|,(?!\d{3}(?!\d))/g, "  "));
  }
  return { texts, notes };
}

// ---------- Scrubbing and the 7% markup ----------

const AMT = "\\d{1,3}(?:,\\d{3})+(?:\\.\\d{1,4})?|\\d+(?:\\.\\d{1,4})?";
const CUR = "USD|US\\$|EGP|EUR|GBP|L\\.E\\.?|LE|E£|\\$|€|£";
const PRICE = new RegExp(`(?<![\\w.,$€£])(${CUR})\\s?(${AMT})(?!\\d)|(?<![\\w.,])(${AMT})\\s?(${CUR})(?![A-Za-z])`, "gi");
const KEYWORD = new RegExp(`(unit price|price|rate|cost|amount|total|سعر|السعر|الإجمالي|الاجمالي|المجموع)\\s*[:=-]?\\s*(${AMT})(?!\\d)`, "i");
const TOTAL_RE = /(?<!sub\s?)\btotal\b|الإجمالي|الاجمالي|المجموع/i;
const TERMS_RE =
  /lead\s*time|deliver|shipping|shipment|validity|valid\s*(until|for|till)|availab|in\s*stock|moq|minimum\s*order|packing|packaging|payment\s*terms|incoterm|\bfob\b|\bcif\b|\bexw\b|مدة|التوريد|التسليم|الشحن|صلاحية|ساري|متاح|متوفر|الحد الأدنى|التعبئة|التغليف/i;
const LEAD_RE = /lead\s*time|deliver|مدة|التوريد|التسليم/i;
const DROP_RE =
  /@|https?:|www\.|\b(tel|phone|mobile|mob|cell|whats\s?app|fax|e-?mail|website|address|addr|signature)\b|هاتف|موبايل|جوال|واتس|فاكس|البريد|العنوان|الموقع/i;

function normalizeLine(s: string) {
  return s
    .replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x0660))
    .replace(/[۰-۹]/g, (d) => String(d.charCodeAt(0) - 0x06f0))
    .replace(/٫/g, ".")
    .replace(/٬/g, ",")
    .replace(/ج\.?\s?م\.?|جنيه(?:ا|اً)?(?:\s?مصري)?/g, " EGP ")
    .replace(/دولار(?:ا|اً)?(?:\s?أمريكي)?/g, " USD ")
    .replace(/يورو/g, " EUR ")
    .replace(/[ \t ]+/g, " ")
    .trim();
}

function currencyCode(c: string) {
  const u = c.toUpperCase().replace(/\s/g, "");
  if (u === "USD" || u === "US$" || u === "$") return "USD";
  if (u === "EUR" || u === "€") return "EUR";
  if (u === "GBP" || u === "£") return "GBP";
  return "EGP";
}

// Amounts are handled in 1/10000 units so sub-cent unit prices keep their precision.
function money(micro: number, decimals: number) {
  return (micro / 10000).toLocaleString("en-US", { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
}

function markUp(value: number) {
  return Math.round((value * (100 + INBOUND_MARKUP_PERCENT)) / 100);
}

function markUpLine(line: string): PriceLine | null {
  const base: number[] = [];
  const marked: number[] = [];
  const currencies: string[] = [];
  const apply = (amount: string) => {
    const value = Number(amount.replace(/,/g, ""));
    if (!Number.isFinite(value) || value <= 0) return null;
    const micro = Math.round(value * 10000);
    const up = markUp(micro);
    base.push(micro);
    marked.push(up);
    return money(up, Math.max(2, (amount.split(".")[1] ?? "").length));
  };
  let text = line.replace(PRICE, (match: string, c1?: string, a1?: string, a2?: string, c2?: string) => {
    const shown = apply(a1 ?? a2 ?? "");
    if (shown === null) return match;
    const code = currencyCode(c1 ?? c2 ?? "");
    currencies.push(code);
    return `${code} ${shown}`;
  });
  if (!base.length) {
    text = line.replace(KEYWORD, (match: string, label: string, amount: string) => {
      const shown = apply(amount);
      return shown === null ? match : `${label}: ${shown}`;
    });
  }
  if (!base.length) return null;
  return { text, base, marked, currencies, total: TOTAL_RE.test(line) };
}

function scrub(line: string, identifiers: string[]) {
  return redactBuyer(line, identifiers)
    .replace(/\b0\d{1,2}[\s-]?\d{3,4}[\s-]?\d{4}\b/g, "[removed]")
    .replace(/\b(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+(?:com|net|org|eg|mv|co|io|biz|info|ae|sa|uk|us|de|fr|cn|in)\b/gi, "[removed]")
    .replace(/\[removed\]/g, " ")
    .replace(/\s{2,}/g, " ")
    .replace(/^[\s,;:|*•·-]+|[\s,;:|*•·-]+$/g, "")
    .trim();
}

// Only price lines and availability/terms lines survive; greetings, letterheads, signatures, contact
// details and quoted headers are dropped, and both parties' names and contacts are redacted.
function parseLines(text: string, identifiers: string[]) {
  const prices: PriceLine[] = [];
  const terms: string[] = [];
  const seen = new Set<string>();
  for (const raw of text.split(/\n+/)) {
    const norm = normalizeLine(raw);
    if (!norm || norm.length > 400 || DROP_RE.test(norm)) continue;
    const clean = scrub(norm, identifiers);
    if (!clean || seen.has(clean.toLowerCase())) continue;
    seen.add(clean.toLowerCase());
    const line = markUpLine(clean);
    if (line) prices.push(line);
    else if (TERMS_RE.test(clean) && terms.length < 15) terms.push(clean.slice(0, 200));
    if (prices.length >= 80) break;
  }
  return { prices, terms };
}

function identifiersFor(inquiry: InquiryRow, supplier: SupplierRow, sender: { address: string; name: string }) {
  const parsed = parseInquiryDetails(inquiry.details ?? "");
  const words = (s: string | null | undefined) => (s ?? "").split(/\s+/).filter((w) => w.length >= 4);
  const addressParts = (address: string | null | undefined) => {
    const [local = "", domain = ""] = (address ?? "").toLowerCase().split("@");
    return [
      ...(local.length >= 4 && !GENERIC_LOCAL.has(local) ? [local] : []),
      ...domain.split(".").filter((label) => label.length >= 3 && !GENERIC_DOMAINS.has(label)),
    ];
  };
  return [
    supplier.company_name,
    supplier.avl_company,
    supplier.contact_name,
    supplier.email,
    supplier.phone,
    sender.name,
    sender.address,
    ...words(supplier.contact_name),
    ...addressParts(sender.address),
    ...addressParts(supplier.email),
    inquiry.company_name,
    inquiry.contact_name,
    inquiry.email,
    inquiry.atoll,
    parsed.contactName,
    parsed.contactEmail,
    detail(parsed, "Company"),
    ...words(inquiry.contact_name),
    ...words(parsed.contactName),
    ...addressParts(inquiry.email),
  ].filter((v): v is string => typeof v === "string" && v.trim().length >= 3);
}

// ---------- The workflow ----------

export async function processInboundEmail(resend: Resend, emailId: string, webhookId: string): Promise<InboundOutcome> {
  const claim = await claimInbound(emailId, webhookId);
  if (!claim) return { status: "duplicate", detail: "This email was already processed." };
  try {
    const result = await handle(resend, emailId);
    await record(claim, result.status, result.detail, result);
    return { status: result.status, detail: result.detail };
  } catch (err) {
    const message = err instanceof Error ? err.message : String(err);
    await record(claim, "failed", message, {}).catch(() => undefined);
    throw err;
  }
}

async function handle(resend: Resend, emailId: string): Promise<Result> {
  const got = (await resend.emails.receiving.get(emailId)) as unknown as { data: ReceivedEmail | null; error: { message?: string } | null };
  if (got.error || !got.data) throw new Error(`Resend receiving.get failed: ${got.error?.message ?? "no data"}`);
  const email = got.data;
  // Only mail received at the business mailbox is processed.
  const recipients = [email.to, email.cc].flat().map((r) => senderParts(String(r ?? "")).address);
  if (!recipients.includes(OPS_EMAIL)) {
    const rep = await recordBuyerReply(email, emailId);
    return rep ? { status: "held", detail: `Buyer reply logged${rep.isStop ? " (stop request)" : ""}.` } : { status: "held", detail: `Not addressed to ${OPS_EMAIL}; not processed.` };
  }
  const listed = (await resend.emails.receiving.attachments.list({ emailId })) as unknown as {
    data: { data?: InboundAttachment[] } | null;
    error: { message?: string } | null;
  };
  if (listed.error) throw new Error(`Resend attachments.list failed: ${listed.error.message ?? "error"}`);
  const files = listed.data?.data ?? [];

  // 1. The inquiry: its reference in the subject, then In-Reply-To / References, then a single reference in the body.
  const headers = headerMap(email.headers);
  const fullText = email.text || htmlToText(email.html ?? "", true);
  let matchedBy: Matched = "reference";
  const subjectRef = (email.subject ?? "").match(REFERENCE)?.[0];
  let inquiry = subjectRef ? await byReference(subjectRef) : null;
  if (!inquiry) {
    const ids = [...new Set([...messageIds(headers["in-reply-to"]), ...messageIds(headers["references"])])];
    inquiry = await byMessageIds(resend, ids);
    if (inquiry) matchedBy = "in_reply_to";
  }
  if (!inquiry) {
    const refs = [...new Set((fullText.match(REFERENCE) ?? []).map((r) => r.toUpperCase()))];
    if (refs.length === 1) inquiry = await byReference(refs[0]);
  }
  if (!inquiry) {
    const rep = await recordBuyerReply(email, emailId);
    return { status: "held", detail: rep ? `Buyer reply logged${rep.isStop ? " (stop request)" : ""}.` : "No inquiry reference or In-Reply-To match; not processed." };
  }
  const inquiryId = inquiry.id;
  const base = { inquiryId, matchedBy };
  const hold = async (why: string): Promise<Result> => {
    await note(inquiryId, `Supplier email reply held for manual review: ${why} Nothing was sent to the buyer.`);
    return { status: "held", detail: why, ...base };
  };

  // 2. Only an active supplier on file may produce a quote.
  const sender = senderParts(email.from ?? "");
  const supplier = sender.address ? await findSupplier(sender.address) : null;
  if (!supplier) return hold("the sender is not an active supplier on file.");
  if (CLOSED.includes(inquiry.status)) return hold(`the inquiry is ${inquiry.status}.`);

  // 3. Prices from the attachments if they carry any, otherwise from the reply text.
  const { texts, notes: fileNotes } = await storeAttachments(emailId, inquiry.id, files);
  const identifiers = identifiersFor(inquiry, supplier, sender);
  const fromFiles = parseLines(texts.join("\n"), identifiers);
  const fromBody = parseLines(stripReply(email.text || htmlToText(email.html ?? "", false)), identifiers);
  const prices = fromFiles.prices.length ? fromFiles.prices : fromBody.prices;
  const terms = [...new Set([...fromBody.terms, ...fromFiles.terms])].slice(0, 15);
  const fileNote = fileNotes.length ? ` Attachments skipped: ${fileNotes.join("; ")}.` : "";
  if (!prices.length) return hold(`no prices with an amount could be read from the reply or its attachments.${fileNote}`);
  const currencies = [...new Set(prices.flatMap((l) => l.currencies))];
  if (currencies.length > 1) return hold(`the reply mixes currencies (${currencies.join(", ")}).${fileNote}`);
  if (!currencies.length) return hold(`the reply does not state a currency.${fileNote}`);
  const currency = currencies[0];

  // 4. Exactly 7% on the supplier base total (in cents).
  const totals = prices.filter((l) => l.total);
  const last = (l: PriceLine) => l.base[l.base.length - 1];
  const baseMicro = totals.length ? last(totals[totals.length - 1]) : prices.filter((l) => !l.total).reduce((s, l) => s + last(l), 0);
  const baseCents = Math.round(baseMicro / 100);
  const totalCents = markUp(baseCents);
  const cents = (c: number) => (c / 100).toFixed(2);

  // 5. Save the scrubbed, marked-up quote and its clean PDF under the inquiry (once per email).
  const key = `inbound:${emailId}`;
  type QuoteRow = { id: string; reference: string; attachment_id: string | null };
  let quote = (await query<QuoteRow>("SELECT id, reference, attachment_id FROM quotes WHERE idempotency_key = $1", [key]))[0] ?? null;
  let pdfBytes: Buffer | null = null;
  if (!quote) {
    if (!hasBlobStorage()) throw new Error("BLOB_READ_WRITE_TOKEN is not set");
    const count = Number((await query<{ n: string }>("SELECT count(*)::text AS n FROM quotes WHERE inquiry_id = $1", [inquiry.id]))[0]?.n ?? 0);
    const candidates = [count ? `QT-${inquiry.reference}-${count + 1}` : `QT-${inquiry.reference}`, `QT-${inquiry.reference}-${emailId.slice(0, 8)}`];
    const leadTime = terms.find((t) => LEAD_RE.test(t)) ?? null;
    for (const reference of candidates) {
      const bytes = Buffer.from(
        await buildPriceQuotePdf({
          reference,
          inquiryReference: inquiry.reference,
          issuedAt: new Date(),
          category: inquiry.category ?? "",
          currency,
          lines: prices.map((l) => l.text),
          terms,
          total: totalCents / 100,
        }),
      );
      const filename = `Nile-Supplies-Quote-${reference}.pdf`;
      const blob = await uploadToBlob("inquiry", inquiry.id, filename, bytes, "application/pdf");
      const att = await query<{ id: string }>(
        "INSERT INTO attachments (entity_type, entity_id, document_type, original_filename, content_type, size_bytes, blob_url, blob_pathname, idempotency_key, uploaded_by) " +
          "VALUES ('inquiry', $1, $2, $3, 'application/pdf', $4, $5, $6, $7, 'inbound email') " +
          "ON CONFLICT (idempotency_key) DO UPDATE SET original_filename = EXCLUDED.original_filename, size_bytes = EXCLUDED.size_bytes, " +
          "blob_url = EXCLUDED.blob_url, blob_pathname = EXCLUDED.blob_pathname RETURNING id",
        [inquiry.id, QUOTE_DOCUMENT_TYPE, filename, bytes.length, blob.url, blob.pathname, `inbound-quote:${emailId}`],
      );
      const lineItems = prices.map((l) => ({ description: l.text, base_price: l.base.map((v) => v / 10000), marked_up_price: l.marked.map((v) => v / 10000) }));
      try {
        const inserted = await query<QuoteRow>(
          "INSERT INTO quotes (inquiry_id, reference, idempotency_key, currency, line_items, base_subtotal, margin_percent, margin_amount, freight, total, " +
            "lead_time, notes, attachment_id, created_by, source, supplier_id) " +
            "VALUES ($1, $2, $3, $4, $5::jsonb, $6, $7, $8, 0, $9, $10, $11, $12, 'inbound email', 'inbound_email', $13) " +
            "ON CONFLICT (idempotency_key) DO NOTHING RETURNING id, reference, attachment_id",
          [
            inquiry.id,
            reference,
            key,
            currency,
            JSON.stringify(lineItems),
            cents(baseCents),
            INBOUND_MARKUP_PERCENT,
            cents(totalCents - baseCents),
            cents(totalCents),
            leadTime,
            `Built from a supplier email reply; ${INBOUND_MARKUP_PERCENT}% markup applied to ${prices.reduce((s, l) => s + l.base.length, 0)} supplier price(s).${fileNote}`.slice(0, 1000),
            att[0]?.id ?? null,
            supplier.supplier_id,
          ],
        );
        quote = inserted[0] ?? (await query<QuoteRow>("SELECT id, reference, attachment_id FROM quotes WHERE idempotency_key = $1", [key]))[0] ?? null;
        if (inserted[0]) {
          pdfBytes = bytes;
          await note(
            inquiry.id,
            `Supplier email reply matched by ${matchedBy === "reference" ? "reference" : "In-Reply-To"}. Quote ${reference} saved with exactly ${INBOUND_MARKUP_PERCENT}% markup: ` +
              `${currency} ${cents(baseCents)} base, ${currency} ${cents(totalCents)} to the buyer. Status set to ${MARKED_UP_STATUS}.${fileNote}`,
          );
        }
        break;
      } catch (err) {
        const code = (err as { code?: string }).code;
        const constraint = String((err as { constraint?: string }).constraint ?? "");
        if (code === "23505" && constraint.includes("reference")) continue;
        throw err;
      }
    }
    if (!quote) throw new Error("could not save the quote");
  }
  await query("UPDATE inquiries SET status = $2 WHERE id = $1 AND status <> $2 AND NOT (status = ANY($3::text[]))", [inquiry.id, MARKED_UP_STATUS, CLOSED]);

  // 6. One automatic quote email per inquiry; later supplier replies are saved for staff only.
  const parsed = parseInquiryDetails(inquiry.details ?? "");
  const buyerEmail = [inquiry.email, parsed.contactEmail].map((e) => String(e ?? "").trim()).find((e) => EMAIL_RE.test(e)) ?? "";
  const saved = { status: "quoted" as const, ...base, quoteId: quote.id };
  if (!buyerEmail) {
    await note(inquiry.id, `Quote ${quote.reference} was not emailed: the inquiry has no buyer email address.`);
    return { ...saved, detail: "Quote saved; no buyer email on file." };
  }
  if (!pdfBytes) {
    const row = quote.attachment_id ? (await query<{ blob_url: string }>("SELECT blob_url FROM attachments WHERE id = $1", [quote.attachment_id]))[0] : undefined;
    const res = row ? await fetch(row.blob_url, { signal: AbortSignal.timeout(20000) }) : null;
    if (!res?.ok) throw new Error("the stored quote PDF could not be read");
    pdfBytes = Buffer.from(await res.arrayBuffer());
  }
  const dispatchId = await claimDispatch("inbound_quote", "inquiry", inquiry.id, "", buyerEmail);
  if (!dispatchId) {
    await note(inquiry.id, `Quote ${quote.reference} saved; the buyer already has the automatic quote email, so it was not sent again.`);
    return { ...saved, detail: "Quote saved; buyer email already sent for this inquiry." };
  }
  const attempts = (await query<{ attempts: number }>("SELECT attempts FROM email_dispatches WHERE id = $1", [dispatchId]))[0]?.attempts ?? 1;

  const { token, hash } = newToken();
  await query(`UPDATE quotes SET approval_token_hash = $2, approval_expires_at = now() + interval '${APPROVAL_DAYS} days' WHERE id = $1`, [quote.id, hash]);
  const url = approvalUrl(token);
  const html =
    `<div style="font-family:Arial,sans-serif;font-size:14px;line-height:1.6;color:#1f2a1f">` +
    `<p>${escapeHtml(INBOUND_QUOTE_BODY)}</p>` +
    `<p style="margin:20px 0"><a href="${escapeHtml(url)}" style="display:inline-block;background:#143d24;color:#ffffff;padding:10px 18px;border-radius:6px;text-decoration:none;font-weight:bold">Confirm Order</a></p>` +
    `</div>`;
  let result: SendResult;
  const suppressed = suppressSend(buyerEmail, "inbound_quote");
  if (suppressed) result = suppressed;
  else try {
    const { data, error } = await resend.emails.send(
      {
        from: businessFrom(),
        to: buyerEmail,
        replyTo: OPS_EMAIL,
        subject: inboundQuoteSubject(inquiry.reference),
        html,
        text: `${INBOUND_QUOTE_BODY}\n\nConfirm Order: ${url}`,
        attachments: [{ filename: `Nile-Supplies-Quote-${quote.reference}.pdf`, content: pdfBytes }],
      },
      { idempotencyKey: `inbound-quote/${inquiry.id}/${attempts}` },
    );
    result = error
      ? { id: null, error: `${error.name} ${error.message}`.slice(0, 300) }
      : data?.id
        ? { id: data.id, error: null }
        : { id: null, error: "Resend returned no message id" };
  } catch (err) {
    result = { id: null, error: (err instanceof Error ? err.message : String(err)).slice(0, 300) };
  }
  await finishDispatch(dispatchId, result);
  if (!result.id) {
    await note(inquiry.id, `Quote ${quote.reference} could not be emailed to the buyer: ${result.error}. It will be retried.`);
    throw new Error(`buyer email failed: ${result.error}`);
  }
  await query("UPDATE quotes SET sent_at = now() WHERE id = $1", [quote.id]);
  await note(inquiry.id, `Quote ${quote.reference} emailed to the buyer with the Confirm Order link (Resend ${result.id}).`);
  return { ...saved, detail: "Quote saved and emailed to the buyer." };
}
