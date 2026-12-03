import { NextResponse } from "next/server";
import { getAdmin } from "@/auth";
import { query } from "@/lib/db";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

// One-off cleanup: list, then remove, follow-up tasks that are past their due date.
// GET  -> { ok, count, tasks }
// POST ?confirm=delete-overdue -> deletes exactly those rows and returns { ok, deleted }
// Admin session required. Touches buyer_tasks only; buyers, contacts, suppliers and workflows are untouched.
export async function GET() {
  const admin = await getAdmin();
  if (!admin) return NextResponse.json({ ok: false, error: "Admin sign-in required." }, { status: 403 });
  const rows = await query<{ id: string; title: string; due_date: string; company_name: string | null }>(
    "SELECT t.id::text AS id, t.title, to_char(t.due_date, 'YYYY-MM-DD') AS due_date, b.company_name " +
      "FROM buyer_tasks t LEFT JOIN buyers b ON b.id = t.buyer_id " +
      "WHERE t.status = 'open' AND t.due_date < CURRENT_DATE ORDER BY t.due_date, t.id",
  );
  return NextResponse.json({ ok: true, count: rows.length, tasks: rows }, { headers: { "Cache-Control": "no-store" } });
}

export async function POST(request: Request) {
  const admin = await getAdmin();
  if (!admin) return NextResponse.json({ ok: false, error: "Admin sign-in required." }, { status: 403 });
  const confirm = new URL(request.url).searchParams.get("confirm");
  if (confirm !== "delete-overdue") return NextResponse.json({ ok: false, error: "confirm=delete-overdue required." }, { status: 400 });
  const rows = await query<{ id: string }>(
    "DELETE FROM buyer_tasks WHERE status = 'open' AND due_date < CURRENT_DATE RETURNING id::text AS id",
  );
  return NextResponse.json({ ok: true, deleted: rows.length, by: admin.email ?? null }, { headers: { "Cache-Control": "no-store" } });
}
