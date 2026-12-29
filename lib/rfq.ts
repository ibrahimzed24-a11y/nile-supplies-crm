import { Resend } from "resend";
import { checkBuyerRequest } from "./intake-check";
import { query } from "@/lib/db";
import { BUSINESS_PHONES, OPS_EMAIL, claimDispatch, cleanEnv, escapeHtml, finishDispatch, type SendResult } from "@/lib/email";
import { fileExtension } from "@/lib/files";
import { detail, parseInquiryDetails } from "@/lib/inquiry-details";
import { suppressSend } from "@/lib/testmode";

// SOP-01 step 2: anonymous request for supplier pricing, written to suppliers in Arabic only. Each
// supplier gets only the requested items in the categories it covers, the timeline and the supply
// list; never the buyer's name, company, email, phone or destination.
export const RFQ_FROM = "Nile Supplies <contact@nilesupplies.com>";
export const AWAITING_SUPPLIER_PRICING = "awaiting_supplier_pricing";
// One email per batch: our own copy in To plus at most 49 suppliers in BCC, so 50 recipients at most.
export const MAX_RFQ_SUPPLIERS = 49;
const MAX_MATCHED = 500;
const MAX_ATTACHMENT_BYTES = 8 * 1024 * 1024;
const BLOB_HOST = ".blob.vercel-storage.com";
export const DESTINATION_WORDS = ["Maldives", "Malé", "Male", "المالديف", "ماليه"];
const BRAND_AR = "نايل سبلايز";
// Keeps a Latin run (reference, email, phone number) in its own order inside Arabic plain text.
const ltr = (s: string) => `\u2066${s}\u2069`;

// Category and product names as the website writes them (lib/catalog.ts there), with their Arabic.
// A name with no translation is sent as the buyer wrote it.
const CATEGORIES: [string, string][] = [
  ["Fresh Produce", "الخضروات والفواكه الطازجة"],
  ["Frozen Goods", "الأغذية المجمدة"],
  ["Dry Goods", "المواد الغذائية الجافة"],
  ["Dairy", "منتجات الألبان"],
  ["Beverages", "المشروبات"],
  ["Specialty Foods", "الأغذية المتخصصة"],
  ["Multiple Categories", "فئات متعددة"],
  ["Other", "أصناف أخرى"],
  ["Uncategorised", "غير مصنف"],
];
const CATEGORY_AR = new Map(CATEGORIES.map(([en, ar]) => [en.toLowerCase(), ar]));
const CATEGORY_EN = new Map(CATEGORIES.map(([en]) => [en.toLowerCase(), en]));

const ITEM_AR = new Map(
  (
    [
      ["Egyptian Citrus", "موالح مصرية"],
      ["Grapes", "عنب"],
      ["Mangoes", "مانجو"],
      ["Dates", "تمور"],
      ["Strawberries", "فراولة"],
      ["Pomegranates", "رمان"],
      ["Melons & Watermelons", "شمام وبطيخ"],
      ["Peaches, Apricots & Plums", "خوخ ومشمش وبرقوق"],
      ["Iceberg & Romaine Lettuce", "خس آيسبرج وخس روماني"],
      ["Cabbage, Cauliflower & Broccoli", "كرنب وقرنبيط وبروكلي"],
      ["Sweet Potatoes", "بطاطا"],
      ["Tomatoes", "طماطم"],
      ["Cucumbers", "خيار"],
      ["Peppers, Zucchini & Eggplant", "فلفل وكوسة وباذنجان"],
      ["Fresh Herbs", "أعشاب طازجة"],
      ["Potatoes", "بطاطس"],
      ["Onions & Garlic", "بصل وثوم"],
      ["Carrots & Beetroot", "جزر وبنجر"],
      ["Frozen Mixed Vegetables", "خضروات مشكلة مجمدة"],
      ["Frozen Okra", "بامية مجمدة"],
      ["Frozen Peas", "بسلة مجمدة"],
      ["Frozen Artichokes", "خرشوف مجمد"],
      ["IQF Strawberries", "فراولة مجمدة تجميدًا سريعًا فرديًا"],
      ["Frozen Mango", "مانجو مجمدة"],
      ["Durum Wheat Pasta", "مكرونة من القمح الصلب"],
      ["Egyptian Rice", "أرز مصري"],
      ["Lentils", "عدس"],
      ["Fava Beans", "فول"],
      ["Sesame", "سمسم"],
      ["Dried Hibiscus", "كركديه مجفف"],
      ["Sweetened Condensed Milk", "حليب مكثف محلى"],
      ["UHT Milk & Cream", "حليب وكريمة معقمة طويلة الأجل"],
      ["White Cheese", "جبن أبيض"],
      ["Natural Honey", "عسل طبيعي"],
      ["Egyptian Juices", "عصائر مصرية"],
      ["Chamomile & Herbal Infusions", "بابونج ومشروبات أعشاب"],
      ["Hibiscus Tea", "شاي كركديه"],
      ["Mineral Water", "مياه معدنية"],
      ["Sauces & Condiments", "صلصات وتوابل مائدة"],
      ["Chocolate Confectionery", "حلويات الشوكولاتة"],
      ["Jams & Fruit Preserves", "مربى وفواكه محفوظة"],
      ["Pickles & Table Olives", "مخللات وزيتون مائدة"],
      ["Soups & Bouillon", "شوربات ومرق"],
      ["Biscuits & Baked Snacks", "بسكويت ومخبوزات خفيفة"],
      ["Egyptian Spices", "بهارات مصرية"],
      ["Sun-Dried Tomatoes", "طماطم مجففة بالشمس"],
      ["Tahini", "طحينة"],
      ["Halva", "حلاوة طحينية"],
    ] as [string, string][]
  ).map(([en, ar]) => [en.toLowerCase(), ar]),
);

// The website's quantity units (UNIT_OPTIONS in its InquiryPocket) and its total/each wording.
const UNIT_AR: Record<string, string> = { cartons: "كرتونة", pallets: "بالتة", "metric tons (mt)": "طن متري", kg: "كجم" };
const QUANTITY = /^([\d.,]+)\s+(Cartons|Pallets|Metric Tons \(MT\)|kg)(?=\s|$)\s*(.*)$/i;

export function arCategory(category: string) {
  return CATEGORY_AR.get(category.trim().toLowerCase()) ?? category.trim();
}
export function enCategory(category: string) {
  return CATEGORY_EN.get(category.trim().toLowerCase()) ?? category.trim();
}
function arItem(name: string) {
  return ITEM_AR.get(name.trim().toLowerCase()) ?? name.trim();
}
function arQuantity(quantity: string) {
  const m = quantity.trim().match(QUANTITY);
  if (!m) return quantity.trim();
  const rest = m[3]
    .trim()
    .replace(/^of each type\s*\(.*\)$/i, "من كل نوع")
    .replace(/^in total across .*$/i, "إجمالًا لكل الأنواع")
    .replace(/^\(total or per type not stated\)$/i, "(لم يُحدد إن كانت الكمية إجمالية أم لكل نوع)");
  return `${m[1]} ${UNIT_AR[m[2].toLowerCase()]}${rest ? ` ${rest}` : ""}`;
}
const arRemoved = (s: string) => s.replace(/\[removed\]/g, "[محذوف]");

export type RfqItem = { name: string; category: string; quantity: string };

// "- Tomatoes (Fresh Produce): 5 Metric Tons (MT) | Note: ..." is an item when the first bracket
// is a known category. Contact lines (phone, WhatsApp, email) are dropped; any other line is kept
// apart as a buyer note.
const ITEM_LINE = /^\s*-\s+(.+?)\s+\(([^()\n]{2,60})\)\s*(?::\s*(.*))?$/;
const CONTACT_LINE = /phone|whats\s*app|e-?mail|mobile|\btel\b|هاتف|واتس|جوال|بريد/i;
const HEADING_LINE = /^(procurement pocket items|notes|message|requested items)\s*:?$/i;

export function parseRfqItems(message: string) {
  const items: RfqItem[] = [];
  const notes: string[] = [];
  for (const raw of message.replace(/\r\n/g, "\n").split("\n")) {
    const line = raw.trim();
    if (!line || HEADING_LINE.test(line)) continue;
    const m = line.match(ITEM_LINE);
    if (m && CATEGORY_AR.has(m[2].trim().toLowerCase())) {
      const [quantity, ...note] = (m[3] ?? "").split(/\s*\|\s*Note:\s*/i);
      items.push({ name: m[1].trim(), category: enCategory(m[2]), quantity: quantity.trim() });
      if (note.join(" ").trim()) notes.push(`${m[1].trim()}: ${note.join(" ").trim()}`);
    } else if (!CONTACT_LINE.test(line)) {
      notes.push(line);
    }
  }
  return { items, notes };
}

// The categories an inquiry covers, lower case for matching: the category of each requested item
// ("- Tomatoes (Fresh Produce): 5 kg"), or the inquiry's own category when it lists no items.
export function inquiryCategories(category: string, details: string | null) {
  const { items } = parseRfqItems(parseInquiryDetails(details).message || "");
  if (items.length) return [...new Set(items.map((i) => i.category.toLowerCase()))];
  return category.trim() ? [category.trim().toLowerCase()] : [];
}

const splitCategories = (value: string | null) =>
  (value ?? "")
    .split(/\s*[,;/|]\s*/)
    .map((c) => c.trim().toLowerCase())
    .filter(Boolean);

// Active Egyptian suppliers on the approved list whose covered category (one, or several separated
// by , ; / |) is one of the inquiry's categories. One row per email address.
const MATCH_SQL =
  "SELECT DISTINCT ON (lower(trim(email))) lower(trim(email)) AS email, company_name, category FROM suppliers_avl " +
  "WHERE is_active AND country = 'Egypt' AND is_test = $2 " +
  "AND EXISTS (SELECT 1 FROM regexp_split_to_table(category, '\\s*[,;/|]\\s*') c WHERE lower(trim(c)) = ANY($1::text[])) " +
  `ORDER BY lower(trim(email)), id LIMIT ${MAX_MATCHED}`;

type AvlRow = { email: string; company_name: string; category: string | null };
export type RfqGroup = { categories: string[]; items: RfqItem[]; suppliers: { email: string; company_name: string }[] };

// Suppliers covering the same categories share one email; each group lists only the items in the
// categories its suppliers cover.
export function groupSuppliers(rows: AvlRow[], categories: string[], items: RfqItem[]): RfqGroup[] {
  const groups = new Map<string, RfqGroup>();
  for (const row of rows) {
    const covered = [...new Set(splitCategories(row.category).filter((c) => categories.includes(c)))].sort();
    if (!covered.length) continue;
    const key = covered.join("|");
    let group = groups.get(key);
    if (!group) {
      group = { categories: covered, items: items.filter((i) => covered.includes(i.category.toLowerCase())), suppliers: [] };
      groups.set(key, group);
    }
    group.suppliers.push({ email: row.email, company_name: row.company_name });
  }
  return [...groups.values()];
}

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

export type RfqEmailInput = {
  reference: string;
  categories: string[];
  items: RfqItem[];
  // The buyer's request as written, used only when it lists no structured items.
  freeText: string;
  requiredBy: string;
  attached: number;
};

// The supplier email, Arabic only. EXW and FOB stay as the Incoterm codes, explained in Arabic.
export function buildEmail({ reference, categories, items, freeText, requiredBy, attached }: RfqEmailInput) {
  const cats = categories.map(arCategory).join("، ");
  const subject = `طلب عرض سعر جديد: ${oneLine(cats, 150)} – ${BRAND_AR} (${reference})`;
  const lines = items.map((i) => {
    const qty = arQuantity(arRemoved(i.quantity));
    return `${arRemoved(arItem(i.name))} (${arCategory(i.category)})${qty ? `: ${qty}` : ""}`;
  });
  const request = arRemoved(freeText.trim());
  const terms = [
    `سعر الوحدة بشرط التسليم EXW (تسليم أرض المصنع) وبشرط التسليم FOB (تسليم ظهر السفينة في ميناء الشحن المصري)، مع ذكر العملة.`,
    "مدة التجهيز: عدد الأيام اللازمة من تأكيد الطلب حتى تصبح البضاعة جاهزة للتحميل.",
    "طريقة التعبئة، والحد الأدنى للطلب، ومدة صلاحية الأسعار.",
  ];
  const incoterms = [
    "EXW (تسليم أرض المصنع): السعر والبضاعة جاهزة للاستلام في منشأتكم، ويتولى المشتري التحميل والنقل والتخليص الجمركي للتصدير.",
    "FOB (تسليم ظهر السفينة): السعر شاملًا النقل الداخلي والتخليص الجمركي للتصدير والتحميل على السفينة في ميناء الشحن المصري، مع ذكر اسم الميناء.",
  ];
  const intro = `لدى ${BRAND_AR} طلب جديد ضمن فئة ${cats}. نرجو التكرم بإرسال أفضل عرض سعر للأصناف المطلوبة أدناه.`;
  const reply = "للرد: يرجى الرد على هذه الرسالة مباشرةً بعرض السعر، وسيصل ردكم إلى فريق المشتريات لدينا.";
  const fallback = "يرجى الاطلاع على قائمة التوريد المرفقة.";

  const li = (s: string) => `<li><bdi>${escapeHtml(s)}</bdi></li>`;
  const ltrSpan = (s: string) => `<span dir="ltr">${s}</span>`;
  const contact = [
    `<div>البريد الإلكتروني: ${ltrSpan(`<a href="mailto:${OPS_EMAIL}" style="color:#143d24">${OPS_EMAIL}</a>`)}</div>`,
    ...BUSINESS_PHONES.map(
      ([label, number]) =>
        `<div>${label}: ${ltrSpan(`<a href="tel:${number.replace(/\s+/g, "")}" style="color:#143d24">${number}</a>`)}</div>`,
    ),
  ].join("\n");
  const html = `<div dir="rtl" lang="ar" style="font-family:Tahoma,Arial,sans-serif;font-size:15px;line-height:1.8;color:#1f2a1f;max-width:640px;text-align:right">
<h2 style="font-family:Tahoma,Arial,sans-serif;color:#143d24;margin:0 0 4px">طلب عرض سعر جديد: ${escapeHtml(cats)}</h2>
<p style="margin:0 0 16px;color:#6b6b6b">المرجع: ${ltrSpan(escapeHtml(reference))}</p>
<p>السادة الموردون الكرام،<br>تحية طيبة وبعد،</p>
<p>${escapeHtml(intro)}</p>
<p style="margin-bottom:4px"><strong>الأصناف المطلوبة:</strong></p>
${
  lines.length
    ? `<ul style="background:#f5f3ee;border-radius:8px;padding:12px 28px 12px 12px;margin:0">${lines.map(li).join("")}</ul>`
    : request
      ? `<p style="margin:0 0 4px;color:#6b6b6b">تفاصيل الطلب كما وردت من العميل:</p><div dir="auto" style="white-space:pre-wrap;background:#f5f3ee;border-radius:8px;padding:12px">${escapeHtml(request)}</div>`
      : `<p>${fallback}</p>`
}
${requiredBy ? `<p><strong>مطلوب التسليم قبل:</strong> ${ltrSpan(escapeHtml(requiredBy))}</p>` : ""}
${attached ? "<p>قائمة التوريد مرفقة بهذه الرسالة.</p>" : ""}
<p style="margin-bottom:4px"><strong>نرجو أن يتضمن عرضكم:</strong></p>
<ul style="margin-top:0">${terms.map(li).join("")}</ul>
<p style="margin-bottom:4px"><strong>توضيح شروط التسليم:</strong></p>
<ul style="margin-top:0">${incoterms.map(li).join("")}</ul>
<p>${escapeHtml(reply)}</p>
<p>مع خالص الشكر والتقدير،<br>فريق المشتريات – ${BRAND_AR}</p>
<hr style="border:none;border-top:1px solid #ddd;margin:24px 0">
<p style="margin:0"><strong>${BRAND_AR}</strong></p>
${contact}
</div>`;
  const text = [
    `طلب عرض سعر جديد: ${cats}`,
    `المرجع: ${ltr(reference)}`,
    "السادة الموردون الكرام،\nتحية طيبة وبعد،",
    intro,
    lines.length
      ? `الأصناف المطلوبة:\n${lines.map((l) => `- ${l}`).join("\n")}`
      : request
        ? `الأصناف المطلوبة (تفاصيل الطلب كما وردت من العميل):\n${request}`
        : `الأصناف المطلوبة: ${fallback}`,
    requiredBy ? `مطلوب التسليم قبل: ${ltr(requiredBy)}` : "",
    attached ? "قائمة التوريد مرفقة بهذه الرسالة." : "",
    `نرجو أن يتضمن عرضكم:\n${terms.map((t) => `- ${t}`).join("\n")}`,
    `توضيح شروط التسليم:\n${incoterms.map((t) => `- ${t}`).join("\n")}`,
    reply,
    `مع خالص الشكر والتقدير،\nفريق المشتريات – ${BRAND_AR}`,
    [`البريد الإلكتروني: ${ltr(OPS_EMAIL)}`, ...BUSINESS_PHONES.map(([label, number]) => `${label}: ${ltr(number)}`)].join("\n"),
  ]
    .filter(Boolean)
    .join("\n\n");
  return { subject, html, text };
}

// Latin words left in a supplier email apart from the reference, the EXW / FOB codes and our email
// address: untranslated item names or the buyer's own wording. Used by the preview and the self-test.
export function latinLeftovers(email: { subject: string; text: string }, reference: string) {
  const rest = `${email.subject}\n${email.text}`
    .split(reference)
    .join(" ")
    .split(OPS_EMAIL)
    .join(" ")
    .replace(/\b(EXW|FOB)\b/g, " ");
  return [...new Set(rest.match(/[A-Za-z][A-Za-z'-]*/g) ?? [])];
}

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

export async function loadRfqInquiry(inquiryId: string) {
  const rows = await query<InquiryRow>(
    "SELECT i.id::text AS id, i.reference, i.category, i.details, i.status, i.is_test, b.company_name, b.contact_name, b.email, b.atoll " +
      "FROM inquiries i LEFT JOIN buyers b ON b.id = i.buyer_id WHERE i.id = $1",
    [inquiryId],
  );
  return rows[0] ?? null;
}

export type RfqPlan = {
  categories: string[];
  items: RfqItem[];
  // Requested items in a category no matched supplier covers.
  uncovered: RfqItem[];
  freeText: string;
  // Buyer notes left out of the supplier email because the request lists its items.
  withheld: string[];
  requiredBy: string;
  groups: RfqGroup[];
  // For a test inquiry: how many live suppliers would have matched.
  liveMatches: number | null;
};

// Who receives the RFQ and what each group is sent. Shared by the dispatch and the CRM preview, so
// the preview is a dry run of the real email. Sends nothing and writes nothing.
export async function planSupplierRfq(inquiry: InquiryRow): Promise<RfqPlan> {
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
  const { items, notes } = parseRfqItems(redactBuyer(parsed.message || "", identifiers).slice(0, 5000));
  const category = oneLine(inquiry.category ?? "", 100);
  const categories = items.length
    ? [...new Set(items.map((i) => i.category.toLowerCase()))]
    : category
      ? [category.toLowerCase()]
      : [];
  const rows = categories.length ? await query<AvlRow>(MATCH_SQL, [categories, inquiry.is_test === true]) : [];
  const groups = groupSuppliers(rows, categories, items);
  const covered = new Set(groups.flatMap((g) => g.categories));
  const liveMatches =
    inquiry.is_test && categories.length ? (await query<AvlRow>(MATCH_SQL, [categories, false])).length : null;
  const required = detail(parsed, "Required by");
  return {
    categories,
    items,
    uncovered: items.filter((i) => !covered.has(i.category.toLowerCase())),
    freeText: items.length ? "" : notes.join("\n"),
    withheld: items.length ? notes : [],
    requiredBy: /^\d{4}-\d{2}-\d{2}$/.test(required) ? required : "",
    groups,
    liveMatches,
  };
}

export type RfqOutcome = {
  result: "sent" | "failed" | "no_suppliers" | "already_handled" | "skipped";
  matched: number;
  attached: number;
  attachmentErrors: number;
  providerId: string | null;
  error: string | null;
  status: string;
};

type FileRow = { id: string; original_filename: string; blob_url: string | null };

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

async function sendBatch(
  bcc: string[],
  email: { subject: string; html: string; text: string },
  attachments: { filename: string; content: Buffer }[],
  isTest: boolean,
): Promise<SendResult> {
  // Test inquiries only reach test suppliers, and nothing is sent in test mode.
  const suppressed = suppressSend(isTest ? [] : bcc, email.subject);
  if (isTest || suppressed) return suppressed ?? { id: `suppressed:${Date.now().toString(36)}`, error: null };
  const key = cleanEnv(process.env.RESEND_API_KEY);
  if (!key) return { id: null, error: "RESEND_API_KEY is not set" };
  try {
    const { data, error } = await new Resend(key).emails.send({
      from: RFQ_FROM,
      to: OPS_EMAIL,
      bcc,
      replyTo: OPS_EMAIL,
      subject: email.subject,
      html: email.html,
      text: email.text,
      ...(attachments.length ? { attachments } : {}),
    });
    if (error) return { id: null, error: `${error.name} ${error.message}`.trim().slice(0, 300) };
    return data?.id ? { id: data.id, error: null } : { id: null, error: "Resend returned no message id" };
  } catch (err) {
    return { id: null, error: (err instanceof Error ? err.message : String(err)).slice(0, 300) };
  }
}

// Emails the matching Egyptian suppliers once per inquiry, one Arabic email per group of suppliers
// covering the same categories, and moves the inquiry from New to Awaiting Supplier Pricing only
// when every batch was accepted. Each batch has its own dispatch slot, so a retry only resends the
// batches that failed. Never throws.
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
    const inquiry = await loadRfqInquiry(inquiryId);
    if (!inquiry) return { ...outcome, error: "inquiry not found" };
    outcome.status = inquiry.status;
    if (inquiry.status !== "new") return outcome;
    // The same intake rule the form applies, checked again here so a retry, a replayed request or any
    // other caller can never relay a message that is not a request to buy.
    const guard = checkBuyerRequest({ details: inquiry.details ?? "", category: inquiry.category });
    if (!guard.ok) {
      await note(inquiry.id, `Supplier RFQ not sent: ${guard.errors.join(" ")}`);
      return { ...outcome, result: "skipped", error: guard.errors[0] ?? "intake check failed" };
    }
    // An RFQ sent before the Arabic emails (one slot with an empty period) counts as sent.
    const earlier = await query(
      "SELECT 1 FROM email_dispatches WHERE kind = 'supplier_rfq' AND entity_type = 'inquiry' AND entity_id = $1 AND period = '' AND status <> 'failed'",
      [inquiry.id],
    );
    if (earlier.length) return { ...outcome, result: "already_handled" };

    const reference = inquiry.reference ?? `CRM-${String(inquiryId).padStart(5, "0")}`;
    const plan = await planSupplierRfq(inquiry);
    const matched = plan.groups.reduce((n, g) => n + g.suppliers.length, 0);
    outcome.matched = matched;
    if (!matched) {
      outcome.result = "no_suppliers";
      await note(
        inquiry.id,
        plan.liveMatches === null
          ? `Supplier RFQ not sent: no active Egyptian supplier in suppliers_avl covers "${plan.categories.join(", ") || "none"}". Status stays New.`
          : `Test inquiry: no supplier RFQ sent. ${plan.liveMatches} active live supplier(s) cover "${plan.categories.join(", ")}" and would receive it for a real inquiry. Status stays New.`,
      );
      console.log("rfq: no matching suppliers", JSON.stringify({ inquiry: inquiry.id, categories: plan.categories, liveMatches: plan.liveMatches }));
      return outcome;
    }

    const { attachments, failed } = await loadAttachments(inquiry.id, reference);
    outcome.attached = attachments.length;
    outcome.attachmentErrors = failed;

    let claimed = 0;
    let reached = 0;
    const ids: string[] = [];
    const errors: string[] = [];
    const sentGroups: string[] = [];
    for (const group of plan.groups) {
      const email = buildEmail({
        reference,
        categories: group.categories,
        items: group.items,
        freeText: plan.freeText,
        requiredBy: plan.requiredBy,
        attached: attachments.length,
      });
      for (let start = 0; start < group.suppliers.length; start += MAX_RFQ_SUPPLIERS) {
        const bcc = group.suppliers.slice(start, start + MAX_RFQ_SUPPLIERS).map((s) => s.email);
        const label = group.categories.map(enCategory).join(", ");
        const dispatchId = await claimDispatch(
          "supplier_rfq",
          "inquiry",
          inquiry.id,
          `ar:${group.categories.join("|")}:${start / MAX_RFQ_SUPPLIERS}`,
          `${bcc.length} supplier(s) in BCC, ${label}`,
        );
        if (!dispatchId) continue;
        claimed++;
        const sent = await sendBatch(bcc, email, attachments, inquiry.is_test === true);
        await finishDispatch(dispatchId, sent);
        if (sent.error) errors.push(`${label}: ${sent.error}`);
        else {
          ids.push(sent.id ?? "");
          reached += bcc.length;
          sentGroups.push(`${bcc.length} for ${label} (${group.items.length || "free-text"} item(s))`);
        }
      }
    }
    if (!claimed) return { ...outcome, result: "already_handled" };
    outcome.providerId = ids.filter(Boolean).join(", ") || null;
    outcome.error = errors.length ? errors.join("; ").slice(0, 300) : null;

    const filesNote = attachments.length ? `, ${attachments.length} file(s) attached` : "";
    const skippedNote = failed ? `, ${failed} file(s) could not be downloaded and were left out` : "";
    if (errors.length) {
      outcome.result = "failed";
      await note(
        inquiry.id,
        `Supplier RFQ (Arabic) failed for some suppliers: ${outcome.error}.${reached ? ` Sent to ${reached}: ${sentGroups.join("; ")}.` : ""} Status stays New.`,
      );
    } else {
      outcome.result = "sent";
      const updated = await query<{ status: string }>(
        "UPDATE inquiries SET status = $2 WHERE id = $1 AND status = 'new' RETURNING status",
        [inquiry.id, AWAITING_SUPPLIER_PRICING],
      );
      if (updated.length) outcome.status = AWAITING_SUPPLIER_PRICING;
      await note(
        inquiry.id,
        `Supplier RFQ (Arabic) emailed in BCC to ${reached} supplier(s): ${sentGroups.join("; ")} (Resend id ${outcome.providerId}${filesNote}${skippedNote}). Status: Awaiting Supplier Pricing.`,
      );
    }
    console.log(
      "rfq: result",
      JSON.stringify({
        inquiry: inquiry.id,
        result: outcome.result,
        matched,
        reached,
        groups: plan.groups.length,
        attached: attachments.length,
        attachmentErrors: failed,
        providerId: outcome.providerId,
        error: outcome.error,
      }),
    );
    return outcome;
  } catch (err) {
    const message = err instanceof Error ? err.message : String(err);
    console.error("rfq: dispatch failed", message);
    return { ...outcome, result: "failed", error: message.slice(0, 300) };
  }
}
