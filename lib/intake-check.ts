// Guards the buyer intake before anything reaches the CRM or a supplier.
//
// A real request to buy names a product and a quantity and reads as a request. The form used to
// accept anything, so a supplier's own sales pitch submitted through it was relayed to Egyptian
// suppliers as an RFQ (WEB-00034, 29 Dec 2026). These checks are deterministic on purpose: they run
// on every submission, in the request, before the inquiry row is written.

export type IntakeCheckInput = {
  details: string;
  category?: string | null;
  product?: string | null;
  quantity?: string | null;
};

export type IntakeCheck = { ok: boolean; errors: string[] };

// Language that only makes sense in an offer to sell.
const SELLER_PATTERNS: RegExp[] = [
  /\bwe (?:are|r) (?:a|an) (?:manufacturer|supplier|exporter|producer|trading|trader|distributor)\b/i,
  /\bwe (?:supply|export|manufacture|produce|speciali[sz]e)\b/i,
  /\bour (?:[a-z0-9&'’\-\s]{0,30})?(?:lines?|catalogue|catalog|factory|plant|price ?list|company profile)\b/i,
  /\bour (?:[a-z0-9&'’\-\s]{0,20})?(?:products?|offer)\b/i,
  /\bspecification sheets?\b/i,
  /\bwe can (?:offer|supply|provide|quote|produce|ship)\b/i,
  /\bwould you (?:like|be interested)\b/i,
  /\b(?:kindly|please) find (?:attached|our)\b/i,
  /\bour (?:best )?(?:price|offer|quotation) is\b/i,
  /\b(?:moq|minimum order quantity)\b/i,
  /\b(?:our|we offer) (?:free )?samples?\b/i,
];

// Language of someone who wants to buy.
const BUYER_PATTERNS: RegExp[] = [
  /\bwe (?:need|require|want|wish)\b/i,
  /\bwe are looking for\b/i,
  /\bwe (?:would like|'d like|are interested) to (?:buy|purchase|import|source|order)\b/i,
  /\b(?:please|kindly) (?:quote|send (?:us )?(?:your )?(?:best )?(?:price|offer|quotation)|provide (?:us )?(?:a )?(?:price|quotation))\b/i,
  /\b(?:request for (?:quotation|quote)|rfq|quotation request|price request)\b/i,
  /\b(?:buyer|purchas\w+|import\w+) (?:requirement|request|inquiry|enquiry)\b/i,
  /\b(?:target|budget) price\b/i,
  /نحتاج|مطلوب|نرجو|نرغب|طلب عرض سعر|طلب سعر|عرض سعر|كمية مطلوبة/,
];

const QUANTITY = new RegExp(
  String.raw`(\d[\d.,]*)\s*(?:` +
    String.raw`kgs?|kilograms?|tons?|tonnes?|mts?|t|ft|feet|containers?|cntrs?|cartons?|ctns?|boxes?|pallets?|` +
    String.raw`pcs|pieces?|units?|litres?|liters?|l|ml|bags?|sacks?|drums?|rolls?|dozens?|` +
    String.raw`طن|أطنان|كجم|كيلو|كرتونة|كراتين|حاوية|شيكارة|قطعة|لتر` +
    String.raw`)(?![a-z0-9])`,
  "i",
);
const QUANTITY_WORDS = /\b(?:one|two|three|four|five|a|an|single)\s+(?:full\s+)?(?:20|40)\s*(?:ft|foot|feet)\b/i;

const STOPWORDS = new Set([
  "the", "and", "for", "with", "from", "that", "this", "our", "your", "you", "are", "was", "were", "have", "has",
  "will", "would", "can", "could", "please", "kindly", "about", "into", "they", "them", "their", "its", "not",
  "any", "all", "but", "how", "what", "when", "which", "who", "why", "here", "there", "also", "more", "most",
]);

// Arabic-Indic digits (٥) and Eastern Arabic digits (۵) become ASCII so one quantity rule covers both.
const AR_DIGITS = /[\u0660-\u0669\u06F0-\u06F9]/g;
const toAsciiDigits = (text: string) =>
  text.replace(AR_DIGITS, (d) => String(d.charCodeAt(0) - (d >= "\u06F0" ? 0x06f0 : 0x0660)));

const stripNoise = (text: string) =>
  text
    .replace(/[^\s@<>()]+@[^\s@<>()]+\.[^\s@<>()]+/g, " ")
    .replace(/https?:\/\/\S+|www\.\S+/gi, " ")
    .replace(/\+\d[\d\s().-]{6,}\d|\b\d{9,}\b/g, " ");

const countMatches = (text: string, patterns: RegExp[]) => patterns.reduce((n, re) => n + (re.test(text) ? 1 : 0), 0);

// At least two distinct content words, so "ok" or a bare phone number is not a product.
export function hasProductWords(details: string) {
  const words = stripNoise(details)
    .toLowerCase()
    .split(/[^a-z\u0600-\u06ff]+/i)
    .filter((w) => w.length >= 3 && !STOPWORDS.has(w));
  return new Set(words).size >= 2;
}

export function hasQuantity(details: string, quantity?: string | null) {
  const field = (quantity ?? "").trim();
  if (field && /\d/.test(toAsciiDigits(field))) return true;
  const text = toAsciiDigits(details);
  return QUANTITY.test(text) || QUANTITY_WORDS.test(text);
}

export function readsAsSellerPitch(details: string) {
  const seller = countMatches(details, SELLER_PATTERNS);
  const buyer = countMatches(details, BUYER_PATTERNS);
  return seller >= 1 && buyer === 0 ? true : seller >= 2 && buyer <= 1;
}

export function checkBuyerRequest(input: IntakeCheckInput): IntakeCheck {
  const details = (input.details ?? "").trim();
  const errors: string[] = [];

  if (details.length < 30) {
    return {
      ok: false,
      errors: [
        "Please describe what you need to buy: the product, the quantity, and where it should be delivered. Nothing was sent to suppliers.",
      ],
    };
  }

  if (readsAsSellerPitch(details)) {
    return {
      ok: false,
      errors: [
        "This form is for buyers who want to buy. Your message reads as an offer to sell, so it was not sent to suppliers. " +
          "To sell on Nile Marketplace, create a supplier account instead.",
      ],
    };
  }

  if (!hasQuantity(details, input.quantity)) {
    errors.push("Add the quantity you need, for example 5 MT, 200 cartons or one 20 ft container.");
  }
  if (!hasProductWords(details) && !(input.product ?? "").trim()) {
    errors.push("Name the product you need, for example fresh strawberries, garlic powder or date pits.");
  }
  if (errors.length) {
    errors.push("Nothing was sent to suppliers.");
  }
  return { ok: errors.length === 0, errors };
}
