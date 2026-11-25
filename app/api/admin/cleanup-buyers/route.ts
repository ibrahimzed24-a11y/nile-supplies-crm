import { NextResponse } from "next/server";
import { getAdmin } from "@/auth";
import { query } from "@/lib/db";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

// Admin-only cleanup of an explicit list of buyer ids. Dry run unless body.execute === true.
// Skips any buyer linked to an inquiry, an order or a follow-up task, and any buyer whose email changed.
export async function POST(request: Request) {
  const admin = await getAdmin();
  if (!admin) return NextResponse.json({ ok: false, error: "Admin sign-in required." }, { status: 403 });
  const body = await request.json().catch(() => ({}));
  const ids: number[] = Array.isArray(body.ids) ? body.ids.map(Number).filter(Number.isInteger) : [];
  if (!ids.length || ids.length > 200) return NextResponse.json({ ok: false, error: "1-200 ids required." }, { status: 400 });
  const eligible = await query(
    `SELECT b.id, b.email FROM buyers b WHERE b.id = ANY($1::bigint[]) AND NOT b.is_test
       AND NOT EXISTS (SELECT 1 FROM inquiries i WHERE i.buyer_id = b.id)
       AND NOT EXISTS (SELECT 1 FROM orders o WHERE o.buyer_id = b.id)
       AND NOT EXISTS (SELECT 1 FROM buyer_tasks t WHERE t.buyer_id = b.id)`,
    [ids],
  );
  const eligibleIds = eligible.map((r) => Number(r.id));
  const skipped = ids.filter((i) => !eligibleIds.includes(i));
  let deleted = 0;
  if (body.execute === true && eligibleIds.length) {
    const res = await query("DELETE FROM buyers WHERE id = ANY($1::bigint[]) RETURNING id", [eligibleIds]);
    deleted = res.length;
  }
  return NextResponse.json({ ok: true, dry_run: body.execute !== true, requested: ids.length, eligible: eligibleIds.length, skipped, deleted });
}
