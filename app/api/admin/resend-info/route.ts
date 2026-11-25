import { NextResponse } from "next/server";
import { Resend } from "resend";
import { getAdmin } from "@/auth";
import { cleanEnv } from "@/lib/email";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

// Admin-only, read-only: which domains and webhooks the CRM's own Resend key can see. Never returns the key.
export async function GET() {
  const admin = await getAdmin();
  if (!admin) return NextResponse.json({ ok: false, error: "Admin sign-in required." }, { status: 403 });
  const key = cleanEnv(process.env.RESEND_API_KEY);
  if (!key) return NextResponse.json({ ok: false, error: "RESEND_API_KEY not set" });
  const resend = new Resend(key);
  const d = (await resend.domains.list()) as unknown as { data?: { data?: { id: string; name: string; status: string; region?: string }[] }; error?: { message?: string } };
  const w = (await resend.webhooks.list()) as unknown as { data?: { data?: { id: string; endpoint: string; events?: string[]; status?: string }[] }; error?: { message?: string } };
  return NextResponse.json({ ok: true, domains: d.data?.data ?? null, domains_error: d.error?.message ?? null, webhooks: w.data?.data ?? null, webhooks_error: w.error?.message ?? null, from_env: process.env.RESEND_FROM_EMAIL ? "set" : "unset" });
}
