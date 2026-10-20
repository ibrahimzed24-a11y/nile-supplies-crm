import { del, put } from "@vercel/blob";

// Vercel functions accept request bodies up to 4.5 MB, so each upload is capped at 4 MB.
export const MAX_UPLOAD_BYTES = 4 * 1024 * 1024;
export const ALLOWED_EXTENSIONS = [".pdf", ".xlsx", ".xls", ".csv", ".docx", ".doc", ".jpg", ".jpeg", ".png"];

// SOP-04 document vault for orders.
export const ORDER_DOCUMENT_TYPES: string[] = [
  "Commercial Invoice",
  "Phytosanitary Certificate",
  "Certificate of Origin",
  "Bill of Lading",
  "SWIFT Receipt",
  "Purchase Order", "Milestone Evidence", "Temperature Log"];
export const INQUIRY_DOCUMENT_TYPES: string[] = ["Supply List", "Buyer Document"];
export const PROFORMA_DOCUMENT_TYPE = "Proforma Invoice";
export const SWIFT_RECEIPT_DOCUMENT_TYPE = "SWIFT Receipt";
export const PURCHASE_ORDER_DOCUMENT_TYPE = "Purchase Order";

export type EntityType = "inquiry" | "order";

export type AttachmentRow = {
  id: string;
  document_type: string;
  original_filename: string;
  content_type: string | null;
  size_bytes: string;
  uploaded_by: string | null;
  created_at: Date;
};

// blob_url is deliberately not listed: files are only served through /api/attachments/[id].
export const ATTACHMENT_COLUMNS = "id, document_type, original_filename, content_type, size_bytes, uploaded_by, created_at";

export function hasBlobStorage() {
  return Boolean(process.env.BLOB_READ_WRITE_TOKEN);
}

export function fileExtension(name: string) {
  const dot = name.lastIndexOf(".");
  return dot >= 0 ? name.slice(dot).toLowerCase() : "";
}

// Returns an error code, or null when the file is acceptable.
export function checkFile(file: { name: string; size: number }): string | null {
  if (!file.name || file.size <= 0) return "empty_file";
  if (file.size > MAX_UPLOAD_BYTES) return "file_too_large";
  if (!ALLOWED_EXTENSIONS.includes(fileExtension(file.name))) return "file_type";
  return null;
}

// Keeps the original name (any language) and only strips control characters and slashes.
export function cleanFilename(name: string) {
  return name.replace(/[\u0000-\u001f\u007f\\/]+/g, "_").trim().slice(-200) || "file";
}

export function isUploadedFile(value: unknown): value is File {
  return typeof value === "object" && value !== null && "arrayBuffer" in value && "name" in value;
}

// The random suffix keeps Blob URLs unguessable; the original filename lives in the database.
export async function uploadToBlob(
  entity: EntityType,
  entityId: string | number,
  filename: string,
  body: Blob | Buffer,
  contentType: string,
) {
  const safe = filename.normalize("NFKD").replace(/[^\w.\-]+/g, "_").replace(/_+/g, "_").slice(-100) || "file";
  const folder = entity === "inquiry" ? "inquiries" : "orders";
  return put(`${folder}/${entityId}/${safe}`, body, { access: "public", addRandomSuffix: true, contentType });
}

export async function removeBlob(url: string) {
  try {
    await del(url);
  } catch (err) {
    console.error("files: could not remove blob", err instanceof Error ? err.message : String(err));
  }
}

// Types the browser may show in a tab ("View"); everything else is only downloaded.
const INLINE_TYPES: Record<string, string> = {
  ".pdf": "application/pdf",
  ".png": "image/png",
  ".jpg": "image/jpeg",
  ".jpeg": "image/jpeg",
};

export function inlineType(filename: string): string | null {
  return INLINE_TYPES[fileExtension(filename)] ?? null;
}

// RFC 6266 header that keeps non-ASCII filenames intact for every browser.
export function contentDisposition(filename: string, disposition: "attachment" | "inline" = "attachment") {
  const fallback = filename.replace(/[^\x20-\x7e]/g, "_").replace(/["\\]/g, "_");
  const encoded = encodeURIComponent(filename).replace(
    /['()*]/g,
    (c) => "%" + c.charCodeAt(0).toString(16).toUpperCase(),
  );
  return `${disposition}; filename="${fallback}"; filename*=UTF-8''${encoded}`;
}
