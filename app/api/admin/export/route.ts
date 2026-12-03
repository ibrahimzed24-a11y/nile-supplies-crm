import { NextResponse } from "next/server";
import { getAdmin } from "@/auth";
import { query } from "@/lib/db";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";
export const maxDuration = 60;

// Read-only admin export of buyers, follow-up tasks and buyer outreach history.
// GET /api/admin/export?part=summary|buyers|tasks|dispatches (admin session required, nothing is changed).
export async function GET(request: Request) {
  const admin = await getAdmin();
  if (!admin) return NextResponse.json({ ok: false, error: "Admin sign-in required." }, { status: 403 });
  const part = new URL(request.url).searchParams.get("part") ?? "summary";
  const headers = { "Cache-Control": "no-store" };

  if (part === "buyers") {
    const rows = await query("SELECT * FROM buyers ORDER BY id");
    return NextResponse.json({ ok: true, count: rows.length, rows }, { headers });
  }
  if (part === "tasks") {
    const rows = await query("SELECT * FROM buyer_tasks ORDER BY id");
    return NextResponse.json({ ok: true, count: rows.length, rows }, { headers });
  }
  if (part === "suppliers") {
    const rows = await query("SELECT * FROM suppliers ORDER BY id");
    return NextResponse.json({ ok: true, count: rows.length, rows }, { headers });
  }
  if (part === "inquiries") {
    const rows = await query("SELECT * FROM inquiries ORDER BY id");
    return NextResponse.json({ ok: true, count: rows.length, rows }, { headers });
  }
  if (part === "dispatches") {
    const rows = await query("SELECT * FROM email_dispatches WHERE entity_type = 'buyer' ORDER BY id");
    return NextResponse.json({ ok: true, count: rows.length, rows }, { headers });
  }

  const valid = "email ~ '^[^@\\s]+@[^@\\s]+\\.[^@\\s]+$'";
  const one = async (sql: string) => (await query(sql))[0];
  const summary = {
    totals: await one(
      `SELECT count(*)::int AS contacts, count(DISTINCT lower(btrim(company_name)))::int AS companies,
        count(*) FILTER (WHERE email IS NOT NULL AND ${valid})::int AS with_valid_email,
        count(DISTINCT lower(email)) FILTER (WHERE email IS NOT NULL AND ${valid})::int AS distinct_valid_emails,
        count(*) FILTER (WHERE is_test)::int AS test_rows, count(*) FILTER (WHERE duplicate_of IS NOT NULL)::int AS duplicates,
        count(*) FILTER (WHERE outreach_status IS NOT NULL)::int AS outreach_started,
        count(*) FILTER (WHERE phone IS NOT NULL AND btrim(phone) <> '')::int AS with_phone,
        min(created_at) AS first_created, max(created_at) AS last_created FROM buyers`,
    ),
    by_country: await query("SELECT country, count(*)::int AS n, count(*) FILTER (WHERE email IS NOT NULL)::int AS with_email FROM buyers GROUP BY 1 ORDER BY 2 DESC"),
    by_type: await query("SELECT property_type, count(*)::int AS n FROM buyers GROUP BY 1 ORDER BY 2 DESC LIMIT 20"),
    by_status: await query("SELECT status, count(*)::int AS n FROM buyers GROUP BY 1 ORDER BY 2 DESC"),
    by_outreach: await query("SELECT outreach_status, count(*)::int AS n, min(last_contact_date)::text AS first, max(last_contact_date)::text AS last FROM buyers GROUP BY 1 ORDER BY 2 DESC"),
    outreach_with_valid_email: await one(`SELECT count(*)::int AS n FROM buyers WHERE outreach_status IS NOT NULL AND email IS NOT NULL AND ${valid}`),
    tasks: await query("SELECT status, count(*)::int AS n, min(due_date)::text AS first_due, max(due_date)::text AS last_due FROM buyer_tasks GROUP BY 1"),
    dispatches: await query("SELECT kind, status, count(*)::int AS n, min(created_at)::text AS first, max(created_at)::text AS last FROM email_dispatches WHERE entity_type = 'buyer' GROUP BY 1, 2"),
    linked: await one(
      "SELECT (SELECT count(DISTINCT buyer_id)::int FROM inquiries WHERE buyer_id IS NOT NULL) AS buyers_with_inquiries, (SELECT count(DISTINCT buyer_id)::int FROM orders WHERE buyer_id IS NOT NULL) AS buyers_with_orders",
    ),
  };
  return NextResponse.json({ ok: true, summary }, { headers });
}
