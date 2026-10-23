import { del, get, put } from "@vercel/blob";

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

// Magic-byte signatures for the formats the CRM accepts. An extension can claim anything;
// these bytes cannot. .csv is plain text and has no signature, so it is accepted as-is
// (the extension allowlist already excludes executable text types like .html or .svg).
const SIGNATURES: Record<string, (b: Uint8Array) => boolean> = {
  ".pdf": (b) => b[0] === 0x25 && b[1] === 0x50 && b[2] === 0x44 && b[3] === 0x46, // %PDF
  ".jpg": (b) => b[0] === 0xff && b[1] === 0xd8 && b[2] === 0xff,
  ".jpeg": (b) => b[0] === 0xff && b[1] === 0xd8 && b[2] === 0xff,
  ".png": (b) => b[0] === 0x89 && b[1] === 0x50 && b[2] === 0x4e && b[3] === 0x47,
  ".xlsx": (b) => b[0] === 0x50 && b[1] === 0x4b, // PK zip
  ".docx": (b) => b[0] === 0x50 && b[1] === 0x4b, // PK zip
  ".xls": (b) => b[0] === 0xd0 && b[1] === 0xcf && b[2] === 0x11 && b[3] === 0xe0, // OLE2
  ".doc": (b) => b[0] === 0xd0 && b[1] === 0xcf && b[2] === 0x11 && b[3] === 0xe0, // OLE2
  ".csv": () => true,
};

// Reads the first 8 bytes and checks them against the declared extension.
// Returns an error code, or null when the content matches. Call after checkFile().
export async function checkFileContent(file: File): Promise<string | null> {
  const check = SIGNATURES[fileExtension(file.name)];
  if (!check) return "file_type";
  let head: Uint8Array;
  try {
    head = new Uint8Array(await file.slice(0, 8).arrayBuffer());
  } catch {
    return "file_unreadable";
  }
  if (head.length < 4 && check !== SIGNATURES[".csv"]) return "file_content";
  return check(head) ? null : "file_content";
}

// Keeps the original name (any language) and only strips control characters and slashes.
export function cleanFilename(name: string) {
  return name.replace(/[\u0000-\u001f\u007f\\/]+/g, "_").trim().slice(-200) || "file";
}

export function isUploadedFile(value: unknown): value is File {
  return typeof value === "object" && value !== null && "arrayBuffer" in value && "name" in value;
}

// The random suffix keeps Blob URLs unguessable; the original filename lives in the database.
// New files are written to the private store (only this app's proxy can open them). Stores that
// predate private access reject the private upload, so the public store is the documented
// fallback and uploads keep working either way.
export async function uploadToBlob(
  entity: EntityType,
  entityId: string | number,
  filename: string,
  body: Blob | Buffer,
  contentType: string,
) {
  const safe = filename.normalize("NFKD").replace(/[^\w.\-]+/g, "_").replace(/_+/g, "_").slice(-100) || "file";
  const folder = entity === "inquiry" ? "inquiries" : "orders";
  const pathname = `${folder}/${entityId}/${safe}`;
  try {
    return await put(pathname, body, { access: "private", addRandomSuffix: true, contentType });
  } catch (err) {
    console.error(
      "files: private upload unavailable, falling back to public store",
      err instanceof Error ? err.message : String(err),
    );
    return put(pathname, body, { access: "public", addRandomSuffix: true, contentType });
  }
}

// Opens a stored file for the authenticated download proxy. Private blobs are opened with
// signed access using the server token; legacy public blobs (uploaded before the switch)
// are fetched directly.
export async function fetchStoredFile(
  url: string,
): Promise<{ body: ReadableStream<Uint8Array>; contentType: string | null; contentLength: string | null } | null> {
  try {
    const stored = await get(url, { access: "private" });
    if (stored?.stream) {
      return {
        body: stored.stream,
        contentType: stored.blob.contentType ?? null,
        contentLength: String(stored.blob.size ?? ""),
      };
    }
  } catch {
    // Public blob or a store that does not know this URL: fall through to a plain fetch.
  }
  try {
    const upstream = await fetch(url, { cache: "no-store" });
    if (!upstream.ok || !upstream.body) return null;
    return {
      body: upstream.body,
      contentType: upstream.headers.get("content-type"),
      contentLength: upstream.headers.get("content-length"),
    };
  } catch (err) {
    console.error("files: could not open stored file", err instanceof Error ? err.message : String(err));
    return null;
  }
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
