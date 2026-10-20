// Shared lists and helpers for the overview, buyer, supplier, inquiry and order screens.

export const ID = /^\d{1,18}$/;

// Product categories used by the website form and the supplier RFQ list (suppliers_avl).
export const PRODUCT_CATEGORIES = ["Fresh Produce", "Frozen Goods", "Dry Goods", "Beverages"];
// Fewer active suppliers than this in a category is flagged: one quote is not a comparison.
export const MIN_SUPPLIERS_PER_CATEGORY = 3;
// Certifications expiring within this many days are listed under Needs attention.
export const CERT_WARNING_DAYS = 60;

export const BUYER_TYPES = [
  "Resort",
  "Resort group",
  "Resort management company",
  "Hotel",
  "Restaurant",
  "Food wholesaler",
  "Distributor",
  "Other",
];

// Lifecycle of a buyer account. Matches the CHECK constraint from migration 006.
export const BUYER_STATUSES = ["prospect", "contacted", "qualified", "active", "dormant", "lost"];
export const BUYER_STATUS_LABELS: Record<string, string> = {
  prospect: "Prospect",
  contacted: "Contacted",
  qualified: "Qualified",
  active: "Active customer",
  dormant: "Dormant",
  lost: "Lost",
};

export const SUPPLIER_STATUSES = ["onboarding", "active", "paused"];
export const SUPPLIER_STATUS_LABELS: Record<string, string> = {
  onboarding: "Onboarding",
  active: "Active",
  paused: "Paused",
};

export const INQUIRY_STATUSES = ["new", "awaiting_supplier_pricing", "quoting", "quoted", "Marked Up & Ready", "won", "lost", "closed"];
export const INQUIRY_STATUS_LABELS: Record<string, string> = {
  new: "New",
  awaiting_supplier_pricing: "Awaiting Supplier Pricing",
  quoting: "Quoting",
  quoted: "Quoted",
  "Marked Up & Ready": "Marked Up & Ready",
  won: "Won",
  lost: "Lost",
  closed: "Closed",
};
export const CLOSED_INQUIRY_STATUSES = ["won", "lost", "closed"];
// Still waiting for our first answer to the buyer: these count against the 48-hour SLA.
export const UNANSWERED_INQUIRY_STATUSES = ["new", "awaiting_supplier_pricing", "quoting"];

// Common certification names, offered as suggestions only.
export const CERTIFICATION_SUGGESTIONS = [
  "HACCP",
  "ISO 22000",
  "FSSC 22000",
  "GLOBALG.A.P.",
  "BRCGS",
  "IFS Food",
  "Halal",
  "Organic (EU)",
  "Organic (USDA)",
];

export type SearchParams = Record<string, string | string[] | undefined>;

export function param(sp: SearchParams, name: string, max = 100): string {
  const value = sp[name];
  const first = Array.isArray(value) ? value[0] : value;
  return typeof first === "string" ? first.trim().slice(0, max) : "";
}

// ILIKE pattern that matches the text literally.
export function likePattern(text: string) {
  return `%${text.replace(/[\\%_]/g, (c) => `\\${c}`)}%`;
}

export function utc(value: Date) {
  return value.toISOString().slice(0, 16).replace("T", " ") + " UTC";
}

// DATE columns come back as Date at UTC midnight; strings are passed through.
export function dateOnly(value: unknown): string {
  if (value instanceof Date) return value.toISOString().slice(0, 10);
  if (typeof value === "string" && value) return value.slice(0, 10);
  return "";
}

export function daysFromToday(value: unknown): number | null {
  const day = dateOnly(value);
  if (!day) return null;
  const today = new Date().toISOString().slice(0, 10);
  return Math.round((Date.parse(`${day}T00:00:00Z`) - Date.parse(`${today}T00:00:00Z`)) / 86_400_000);
}

export function formText(formData: FormData, name: string, max: number) {
  return String(formData.get(name) ?? "").trim().slice(0, max);
}

// A YYYY-MM-DD date from a form: "" when blank, null when it is not a real date.
export function formDate(formData: FormData, name: string): string | null {
  const raw = formText(formData, name, 10);
  if (!raw) return "";
  if (!/^\d{4}-\d{2}-\d{2}$/.test(raw)) return null;
  const parsed = new Date(`${raw}T00:00:00Z`);
  return Number.isNaN(parsed.getTime()) || parsed.toISOString().slice(0, 10) !== raw ? null : raw;
}

export const EMAIL_PATTERN = /^[^@\s]+@[^@\s]+\.[^@\s]+$/;
export const PHONE_PATTERN = /^\+?[0-9 ()./-]{6,30}$/;

export function hours(value: number | null | undefined) {
  if (value === null || value === undefined || !Number.isFinite(value)) return "—";
  if (value < 1) return `${Math.max(1, Math.round(value * 60))} min`;
  if (value < 48) return `${value.toFixed(1)} h`;
  return `${(value / 24).toFixed(1)} days`;
}

export function leadTimeLabel(min: number | null | undefined, max: number | null | undefined) {
  if (min === null || min === undefined) return max === null || max === undefined ? "" : `up to ${max} days`;
  if (max === null || max === undefined || max === min) return `${min} days`;
  return `${min}–${max} days`;
}
