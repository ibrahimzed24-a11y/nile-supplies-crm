import { timingSafeEqual } from "node:crypto";
import { NextResponse } from "next/server";
import { getUser } from "@/auth";
import { query } from "@/lib/db";
import { normalizeEmail } from "@/lib/access";
import {
  MAX_UPLOAD_BYTES,
  checkFile,
  checkFileContent,
  cleanFilename,
  hasBlobStorage,
  isUploadedFile,
  removeBlob,
  uploadToBlob,
} from "@/lib/files";
import { dispatchSupplierRfq } from "@/lib/rfq";
import { checkBuyerRequest } from "@/lib/intake-check";
import { isTestAddress } from "@/lib/testmode";
import { findRecentDuplicate, inquiryDedupHash, recordDuplicate, workflowEnabled } from "@/lib/workflows";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";
export const maxDuration = 60;

const FEE_MODELS = ["commission", "fixed_fee", "margin"];
// Intake sources that are handled by hand: the agent/introducer model has Ibrahim review the request first,
// so no automatic supplier RFQ is emailed for them.
const MANUAL_SOURCES = ["sourcing-request"];

// Additive, idempotent columns for the agent/introducer model (also in db/migrations/013_agent_model.sql).
let agentColumnsReady = false;
async function ensureAgentColumns() {
  if (agentColumnsReady) return;
  await query("ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS source TEXT");
  await query("ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS fee_model TEXT");
  await query("ALTER TABLE inquiries ADD COLUMN IF NOT EXISTS intake JSONB");
  agentColumnsReady = true;
}

const STATUSES = ["new", "awaiting_supplier_pricing", "quoting", "quoted", "Marked Up & Ready", "won", "lost", "closed"];
const MAX_FILES = 5;
const EMAIL = /^[^@\s]+@[^@\s]+\.[^@\s]+$/;
const KEY = /^[A-Za-z0-9_\-:.]{8,128}$/;

type InquiryOut = { id: string; reference: string; status: string; sla_deadline: Date; created_at: Date };

const s = (value: unknown, max: number) => (typeof value === "string" ? value.trim().slice(0, max) : "");

// The public website posts its contact form here server-to-server with
// "Authorization: Bearer <CRM_INTAKE_SECRET>". Staff use their session instead.
function websiteAuthorized(request: Request) {
  const secret = (process.env.CRM_INTAKE_SECRET ?? "").trim();
  const header = request.headers.get("authorization") ?? "";
  if (secret.length < 32 || !header.startsWith("Bearer ")) return false;
  const given = Buffer.from(header.slice(7).trim());
  const expected = Buffer.from(secret);
  return given.length === expected.length && timingSafeEqual(given, expected);
}

// GET /api/inquiries?status=new&limit=50 — signed-in staff only.
export async function GET(request: Request) {
  const user = await getUser();
  if (!user) return NextResponse.json({ ok: false, error: "Sign in required." }, { status: 401 });

  const url = new URL(request.url);
  const status = url.searchParams.get("status") ?? "";
  if (status && !STATUSES.includes(status)) {
    return NextResponse.json({ ok: false, error: `status must be one of ${STATUSES.join(", ")}.` }, { status: 400 });
  }
  const limit = Math.min(200, Math.max(1, Number(url.searchParams.get("limit")) || 50));

  const rows = await query(
    "SELECT i.id, i.reference, b.company_name AS buyer, i.category, i.status, i.sla_deadline, i.created_at, " +
      "(SELECT count(*)::int FROM attachments a WHERE a.entity_type = 'inquiry' AND a.entity_id = i.id) AS attachments " +
      "FROM inquiries i LEFT JOIN buyers b ON b.id = i.buyer_id " +
      "WHERE ($1 = '' OR i.status = $1) ORDER BY i.created_at DESC LIMIT $2",
    [status, limit],
  );
  return NextResponse.json({ ok: true, inquiries: rows });
}

// POST /api/inquiries — creates an inquiry (SOP-01 step 1) for signed-in staff, e.g. one received by
// phone or WhatsApp, or for the website contact form (bearer secret). Requires an Idempotency-Key
// header; repeating a request returns the first inquiry. Accepts JSON, or multipart form data with
// up to 5 "attachments" files (4 MB in total), stored in Vercel Blob. After saving, the matching
// Egyptian suppliers get an anonymous RFQ (SOP-01 step 2, lib/rfq.ts).
export async function POST(request: Request) {
  const user = await getUser();
  const website = !user && websiteAuthorized(request);
  if (!user && !website) return NextResponse.json({ ok: false, error: "Sign in required." }, { status: 401 });
  const actor = user?.email ?? "website form";

  const origin = request.headers.get("origin");
  if (user && origin && origin !== new URL(request.url).origin) {
    return NextResponse.json({ ok: false, error: "Forbidden" }, { status: 403 });
  }

  const key = request.headers.get("idempotency-key") ?? "";
  if (!KEY.test(key)) {
    return NextResponse.json({ ok: false, error: "An Idempotency-Key header (8-128 characters) is required." }, { status: 400 });
  }

  const repeat = await query<InquiryOut>(
    "SELECT id, reference, status, sla_deadline, created_at FROM inquiries WHERE idempotency_key = $1",
    [key],
  );
  if (repeat.length) {
    // A repeated request never creates a second inquiry; it only retries an RFQ that failed.
    const rfq = await dispatchSupplierRfq(repeat[0].id);
    return NextResponse.json(
      { ok: true, replayed: true, inquiry: { ...repeat[0], status: rfq.status }, rfq },
      { status: 200 },
    );
  }

  let fields: Record<string, unknown> = {};
  let files: File[] = [];
  const type = request.headers.get("content-type") ?? "";
  try {
    if (type.includes("multipart/form-data")) {
      const form = await request.formData();
      for (const [k, v] of form.entries()) if (typeof v === "string") fields[k] = v;
      files = form.getAll("attachments").filter(isUploadedFile).filter((f) => f.size > 0);
    } else {
      const body = await request.json();
      if (!body || typeof body !== "object" || Array.isArray(body)) throw new Error("not an object");
      fields = body as Record<string, unknown>;
    }
  } catch {
    return NextResponse.json({ ok: false, error: "Send JSON or multipart form data." }, { status: 400 });
  }

  const company = s(fields.buyer_company, 200);
  const contact = s(fields.buyer_contact, 200);
  const email = normalizeEmail(s(fields.buyer_email, 254));
  const category = s(fields.category, 100);
  const details = s(fields.details, 10_000);
  const errors: string[] = [];
  if (!company) errors.push("buyer_company is required.");
  if (email && !EMAIL.test(email)) errors.push("buyer_email is not a valid email address.");
  if (!details) errors.push("details is required.");
  // A buyer request must name a product and a quantity and read as a request to buy. A supplier's
  // sales pitch submitted through this form is refused here, before the inquiry or any RFQ exists
  // (WEB-00034, 29 Dec 2026).
  if (details) {
    const intakeCheck = checkBuyerRequest({ details, category, product: s(fields.product, 200), quantity: s(fields.quantity, 200) });
    if (!intakeCheck.ok) errors.push(...intakeCheck.errors);
  }
  if (files.length > MAX_FILES) errors.push(`At most ${MAX_FILES} attachments.`);
  if (files.reduce((sum, f) => sum + f.size, 0) > MAX_UPLOAD_BYTES) errors.push("Attachments must total 4 MB or less.");
  for (const f of files) {
    const problem = checkFile(f) ?? (await checkFileContent(f));
    if (problem) errors.push(`${cleanFilename(f.name)}: ${problem}.`);
  }
  if (files.length && !hasBlobStorage()) errors.push("File storage is not configured.");
  // Isolated test records: a test address (example.test and the like) or a staff request with "test": true.
  const testFlag = !website && [true, "true", "1"].includes(fields.test as never);
  if (testFlag && !isTestAddress(email)) errors.push("Test inquiries need a test buyer_email (for example name@example.test).");
  const isTest = testFlag || isTestAddress(email);
  if (errors.length) return NextResponse.json({ ok: false, errors }, { status: 400 });

  // De-duplication: the same buyer, category and request within the window is merged, not created twice.
  const dedupHash = inquiryDedupHash(email || company, company, category || null, details);
  if (await workflowEnabled("intake_dedup")) {
    const duplicate = await findRecentDuplicate(dedupHash);
    if (duplicate) {
      await recordDuplicate(duplicate.id, actor, isTest);
      return NextResponse.json({ ok: true, duplicate: true, inquiry: duplicate }, { status: 200 });
    }
  }

  // Same buyer matching as the website feed: by email first, otherwise a new buyer row.
  let buyerId: string | null = null;
  if (email) {
    const found = await query<{ id: string }>(
      "SELECT id FROM buyers WHERE lower(email) = $1 AND is_test = $2 ORDER BY id LIMIT 1",
      [email, isTest],
    );
    buyerId = found[0]?.id ?? null;
  }
  if (!buyerId) {
    const created = await query<{ id: string }>(
      "INSERT INTO buyers (company_name, contact_name, email, notes, is_test) VALUES ($1, $2, $3, $4, $5) RETURNING id",
      [company, contact || null, email || null, website ? "Created from the website contact form." : `Created from a CRM API inquiry by ${actor}.`, isTest],
    );
    buyerId = created[0].id;
  }

  const inserted = await query<InquiryOut>(
    `INSERT INTO inquiries (id, reference, buyer_id, category, details, idempotency_key, dedup_hash, is_test)
     SELECT n.id, $5 || lpad(n.id::text, 5, '0'), $1, $2, $3, $4, $6, $7
     FROM (SELECT nextval(pg_get_serial_sequence('inquiries', 'id')) AS id) n
     ON CONFLICT (idempotency_key) DO NOTHING
     RETURNING id, reference, status, sla_deadline, created_at`,
    [buyerId, category || null, details, key, isTest ? "TEST-" : website ? "WEB-" : "CRM-", dedupHash, isTest],
  );
  if (!inserted.length) {
    // A parallel request with the same key created it first.
    const first = await query<InquiryOut>(
      "SELECT id, reference, status, sla_deadline, created_at FROM inquiries WHERE idempotency_key = $1",
      [key],
    );
    return NextResponse.json({ ok: true, replayed: true, inquiry: first[0] }, { status: 200 });
  }
  const inquiry = inserted[0];

  const stored: { id: string; filename: string }[] = [];
  const failed: string[] = [];
  for (const [i, f] of files.entries()) {
    const filename = cleanFilename(f.name);
    let blobUrl = "";
    try {
      const blob = await uploadToBlob("inquiry", inquiry.id, filename, Buffer.from(await f.arrayBuffer()), f.type || "application/octet-stream");
      blobUrl = blob.url;
      const rows = await query<{ id: string }>(
        "INSERT INTO attachments (entity_type, entity_id, document_type, original_filename, content_type, size_bytes, " +
          "blob_url, blob_pathname, idempotency_key, uploaded_by) VALUES ('inquiry', $1, $9, $2, $3, $4, $5, $6, $7, $8) " +
          "ON CONFLICT (idempotency_key) DO NOTHING RETURNING id",
        [inquiry.id, filename, f.type || "application/octet-stream", f.size, blob.url, blob.pathname, `${key}:file:${i}`, actor, website ? "Supply List" : "Buyer Document"],
      );
      if (rows.length) stored.push({ id: rows[0].id, filename });
    } catch (err) {
      if (blobUrl) await removeBlob(blobUrl);
      console.error("inquiries api: attachment failed", err instanceof Error ? err.message : String(err));
      failed.push(filename);
    }
  }

  await query("INSERT INTO activities (entity_type, entity_id, note, created_by) VALUES ('inquiry', $1, $2, $3)", [
    inquiry.id,
    `Inquiry ${inquiry.reference} created via ${website ? "the website form" : "API"}${stored.length ? ` with ${stored.length} file(s)` : ""}${failed.length ? `; ${failed.length} file(s) could not be stored` : ""}.`,
    actor,
  ]);

  const source = s(fields.source, 40);
  const feeInput = s(fields.fee_model, 30);
  const feeModel = FEE_MODELS.includes(feeInput) ? feeInput : null;
  const manual = website && MANUAL_SOURCES.includes(source);
  if (source || feeModel) {
    try {
      await ensureAgentColumns();
      const intake: Record<string, string> = {};
      for (const k of ["country", "product", "quantity", "port", "terms", "packing", "date", "channel"]) {
        const v = s(fields[k], 200);
        if (v) intake[k] = v;
      }
      await query("UPDATE inquiries SET source = $2, fee_model = $3, intake = $4 WHERE id = $1", [
        inquiry.id,
        source || null,
        feeModel,
        Object.keys(intake).length ? JSON.stringify(intake) : null,
      ]);
      await query("INSERT INTO activities (entity_type, entity_id, note, created_by) VALUES ('inquiry', $1, $2, $3)", [
        inquiry.id,
        `Source: ${source || "n/a"}. Fee model: ${feeModel ?? "not chosen yet"}.${manual ? " Supplier RFQ not sent automatically; review and introduce suppliers manually." : ""}`,
        actor,
      ]);
    } catch (err) {
      console.error("inquiries api: could not save source/fee model", err instanceof Error ? err.message : String(err));
    }
  }

  const rfq = manual ? { status: inquiry.status, result: "skipped_manual_review" } : await dispatchSupplierRfq(inquiry.id);

  return NextResponse.json(
    {
      ok: true,
      inquiry: { ...inquiry, status: rfq.status },
      rfq,
      attachments: stored.map((a) => ({ ...a, download: `/api/attachments/${a.id}` })),
      ...(failed.length ? { failed_attachments: failed } : {}),
    },
    { status: 201 },
  );
}
