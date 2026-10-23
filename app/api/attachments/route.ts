import { NextResponse } from "next/server";
import { getUser } from "@/auth";
import { query } from "@/lib/db";
import {
  INQUIRY_DOCUMENT_TYPES,
  ORDER_DOCUMENT_TYPES,
  checkFile,
  checkFileContent,
  cleanFilename,
  hasBlobStorage,
  isUploadedFile,
  removeBlob,
  uploadToBlob,
  type EntityType,
} from "@/lib/files";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const ENTITY_TABLE: Record<EntityType, string> = { inquiry: "inquiries", order: "orders" };

function back(request: Request, path: string, params: Record<string, string>) {
  const url = new URL(path, request.url);
  for (const [k, v] of Object.entries(params)) url.searchParams.set(k, v);
  url.hash = path.startsWith("/orders") ? "documents" : "attachments";
  return NextResponse.redirect(url, 303);
}

// Upload from the inquiry and order pages (multipart form). Signed-in staff only.
export async function POST(request: Request) {
  const user = await getUser();
  if (!user) return NextResponse.redirect(new URL("/login", request.url), 303);

  // Forms post from this site only.
  const origin = request.headers.get("origin");
  if (origin && origin !== new URL(request.url).origin) {
    return NextResponse.json({ ok: false, error: "Forbidden" }, { status: 403 });
  }

  let form: FormData;
  try {
    form = await request.formData();
  } catch {
    return NextResponse.json({ ok: false, error: "Expected multipart form data." }, { status: 400 });
  }

  const entityType = String(form.get("entity_type") ?? "") as EntityType;
  const entityId = String(form.get("entity_id") ?? "");
  if ((entityType !== "inquiry" && entityType !== "order") || !/^\d{1,18}$/.test(entityId)) {
    return NextResponse.json({ ok: false, error: "Unknown record." }, { status: 400 });
  }
  const path = `/${ENTITY_TABLE[entityType]}/${entityId}`;

  const key = String(form.get("upload_key") ?? "");
  if (!UUID.test(key)) return back(request, path, { upload_error: "invalid_request" });

  const documentType = String(form.get("document_type") ?? "");
  const allowedTypes = entityType === "order" ? ORDER_DOCUMENT_TYPES : INQUIRY_DOCUMENT_TYPES;
  if (!allowedTypes.includes(documentType)) return back(request, path, { upload_error: "document_type" });

  const file = form.get("file");
  if (!isUploadedFile(file)) return back(request, path, { upload_error: "no_file" });
  const problem = checkFile(file) ?? (await checkFileContent(file));
  if (problem) return back(request, path, { upload_error: problem });

  // ENTITY_TABLE values are fixed identifiers, never user input.
  const exists = await query(`SELECT 1 FROM ${ENTITY_TABLE[entityType]} WHERE id = $1`, [entityId]);
  if (!exists.length) return NextResponse.json({ ok: false, error: "Record not found." }, { status: 404 });

  // The same form submitted twice stores the file once.
  const already = await query("SELECT 1 FROM attachments WHERE idempotency_key = $1", [key]);
  if (already.length) return back(request, path, { uploaded: "1" });

  if (!hasBlobStorage()) return back(request, path, { upload_error: "storage" });

  const filename = cleanFilename(file.name);
  const contentType = file.type || "application/octet-stream";
  let blobUrl = "";
  try {
    const blob = await uploadToBlob(entityType, entityId, filename, Buffer.from(await file.arrayBuffer()), contentType);
    blobUrl = blob.url;
    const rows = await query<{ id: string }>(
      `WITH att AS (
         INSERT INTO attachments (entity_type, entity_id, document_type, original_filename, content_type, size_bytes,
                                  blob_url, blob_pathname, idempotency_key, uploaded_by)
         VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10)
         ON CONFLICT (idempotency_key) DO NOTHING
         RETURNING id, entity_type, entity_id
       )
       INSERT INTO activities (entity_type, entity_id, note, created_by)
       SELECT entity_type, entity_id, $11, $10 FROM att
       RETURNING id`,
      [
        entityType,
        entityId,
        documentType,
        filename,
        contentType,
        file.size,
        blob.url,
        blob.pathname,
        key,
        user.email,
        `${documentType} uploaded: ${filename}`,
      ],
    );
    // A concurrent duplicate submission won: keep its file, drop ours.
    if (!rows.length) await removeBlob(blob.url);
  } catch (err) {
    if (blobUrl) await removeBlob(blobUrl);
    console.error("attachments: upload failed", err instanceof Error ? err.message : String(err));
    return back(request, path, { upload_error: blobUrl ? "save_failed" : "storage" });
  }

  return back(request, path, { uploaded: "1" });
}
