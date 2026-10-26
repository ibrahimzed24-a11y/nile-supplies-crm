import { NextResponse } from "next/server";
import { getUser } from "@/auth";
import { audit } from "@/lib/audit";
import { query } from "@/lib/db";
import { allowHit } from "@/lib/rate-limit";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

// Idempotent buyer import. JSON body: { rows: [{ company_name, email, contact_name?, job_title?,
// phone?, property_type?, atoll?, country?, notes? }], dry_run? }. Signed-in staff only.
// One live record per inbox: a row whose email is already on file (or repeated in the batch) is
// skipped, never updated, so running the same file twice changes nothing. Up to 500 rows a call.

const MAX_ROWS = 500;
const EMAIL = /^[^@\s]+@[^@\s]+\.[^@\s]+$/;
const FIELDS = ["company_name", "contact_name", "job_title", "email", "phone", "property_type", "atoll", "country", "notes"] as const;
type Field = (typeof FIELDS)[number];
type Row = Record<Field, string | null>;

function clean(value: unknown, max = 300) {
  const s = value == null ? "" : String(value).trim();
  return s ? s.slice(0, max) : null;
}

export async function POST(request: Request) {
  const user = await getUser();
  if (!user) return NextResponse.json({ ok: false, error: "Sign in first." }, { status: 401 });
  const origin = request.headers.get("origin");
  if (origin && origin !== new URL(request.url).origin) return NextResponse.json({ ok: false, error: "Forbidden" }, { status: 403 });
  if (!(await allowHit("buyer_import", user.email.toLowerCase(), 10, 60))) {
    return NextResponse.json({ ok: false, error: "Too many imports this minute." }, { status: 429, headers: { "Retry-After": "60" } });
  }

  let body: { rows?: unknown; dry_run?: unknown };
  try {
    body = await request.json();
  } catch {
    return NextResponse.json({ ok: false, error: "Expected a JSON body." }, { status: 400 });
  }
  if (!Array.isArray(body.rows) || body.rows.length === 0) return NextResponse.json({ ok: false, error: "rows must be a non-empty array." }, { status: 400 });
  if (body.rows.length > MAX_ROWS) return NextResponse.json({ ok: false, error: `At most ${MAX_ROWS} rows per call.` }, { status: 413 });
  const dryRun = body.dry_run === true;

  const invalid: { index: number; reason: string }[] = [];
  const seen = new Set<string>();
  const rows: Row[] = [];
  let repeated = 0;
  body.rows.forEach((raw, index) => {
    const r = (raw && typeof raw === "object" ? raw : {}) as Record<string, unknown>;
    const row = Object.fromEntries(FIELDS.map((f) => [f, clean(r[f], f === "notes" ? 2000 : 300)])) as Row;
    row.email = row.email ? row.email.toLowerCase() : null;
    if (!row.company_name) return invalid.push({ index, reason: "company_name is required" });
    if (!row.email || !EMAIL.test(row.email)) return invalid.push({ index, reason: "a valid email is required" });
    if (seen.has(row.email)) {
      repeated++;
      return;
    }
    seen.add(row.email);
    rows.push(row);
  });

  const emails = rows.map((r) => r.email as string);
  const existing = emails.length
    ? await query<{ e: string }>("SELECT DISTINCT lower(email) AS e FROM buyers WHERE lower(email) = ANY($1::text[]) AND NOT is_test", [emails])
    : [];
  const onFile = new Set(existing.map((x) => x.e));
  const fresh = rows.filter((r) => !onFile.has(r.email as string));

  let inserted: { id: string; email: string }[] = [];
  if (!dryRun && fresh.length) {
    const col = (f: Field) => fresh.map((r) => r[f]);
    // ON CONFLICT on the live-email unique index makes a concurrent import of the same row a no-op.
    inserted = await query<{ id: string; email: string }>(
      "INSERT INTO buyers (company_name, contact_name, job_title, email, phone, property_type, atoll, country, notes, status) " +
        "SELECT company_name, contact_name, job_title, email, phone, property_type, atoll, coalesce(country, 'Maldives'), notes, 'prospect' " +
        "FROM unnest($1::text[], $2::text[], $3::text[], $4::text[], $5::text[], $6::text[], $7::text[], $8::text[], $9::text[]) " +
        "AS r(company_name, contact_name, job_title, email, phone, property_type, atoll, country, notes) " +
        "ON CONFLICT (lower(email)) WHERE email IS NOT NULL AND NOT is_test AND duplicate_of IS NULL DO NOTHING RETURNING id::text, email",
      FIELDS.map(col),
    );
  }

  const result = {
    ok: true,
    dry_run: dryRun,
    received: body.rows.length,
    would_insert: dryRun ? fresh.length : undefined,
    inserted: dryRun ? 0 : inserted.length,
    skipped_existing: onFile.size + (dryRun ? 0 : fresh.length - inserted.length),
    skipped_repeated_in_batch: repeated,
    invalid,
    ids: inserted.map((r) => r.id),
  };
  await audit({
    actor: user.email,
    action: dryRun ? "buyers.import.dry_run" : "buyers.import",
    entityType: "buyer",
    detail: { received: result.received, inserted: result.inserted, skipped_existing: result.skipped_existing, invalid: invalid.length },
  });
  return NextResponse.json(result);
}
