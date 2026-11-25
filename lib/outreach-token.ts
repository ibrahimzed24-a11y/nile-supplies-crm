import { timingSafeEqual } from "node:crypto";
import { cleanEnv } from "@/lib/email";

// Bearer token for the outreach agent (env OUTREACH_API_TOKEN). Constant-time compare; unset means closed.
export function tokenOk(request: Request) {
  const want = cleanEnv(process.env.OUTREACH_API_TOKEN);
  const got = (request.headers.get("authorization") ?? "").replace(/^Bearer\s+/i, "").trim();
  if (!want || want.length < 24 || !got) return false;
  const a = Buffer.from(want), b = Buffer.from(got);
  return a.length === b.length && timingSafeEqual(a, b);
}
