import { timingSafeEqual } from "node:crypto";
import { NextResponse } from "next/server";
import { cleanEnv } from "@/lib/email";

// Same protection as the website's cron routes: Vercel Cron calls the path with
// "Authorization: Bearer <CRON_SECRET>". Returns a response when the request is not allowed.
export function cronUnauthorized(request: Request) {
  const secret = cleanEnv(process.env.CRON_SECRET);
  if (!secret) {
    console.error("cron: CRON_SECRET is not set; refusing to run.");
    return NextResponse.json({ ok: false, error: "CRON_SECRET is not configured." }, { status: 500 });
  }
  const given = Buffer.from(request.headers.get("authorization") ?? "");
  const expected = Buffer.from(`Bearer ${secret}`);
  if (given.length !== expected.length || !timingSafeEqual(given, expected)) {
    return NextResponse.json({ ok: false, error: "Unauthorized" }, { status: 401 });
  }
  return null;
}
