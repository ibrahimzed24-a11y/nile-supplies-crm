import type { SendResult } from "@/lib/email";

// Test mode: no email leaves the CRM. It is on outside production (Vercel preview deployments and
// local runs share the production database and Resend key) and whenever CRM_TEST_MODE=1.
// In production, test records use addresses on reserved test domains (RFC 2606), which are never emailed.
const TEST_SUFFIXES = [".test", ".example", ".invalid", ".localhost"];
const TEST_DOMAINS = ["example.com", "example.org", "example.net"];

export function testModeOn() {
  return process.env.VERCEL_ENV !== "production" || (process.env.CRM_TEST_MODE ?? "").trim() === "1";
}

export function isTestAddress(email: string | null | undefined) {
  const domain = (email ?? "").trim().toLowerCase().split("@")[1] ?? "";
  if (!domain) return false;
  return TEST_SUFFIXES.some((s) => domain.endsWith(s)) || TEST_DOMAINS.some((d) => domain === d || domain.endsWith(`.${d}`));
}

// Returns a successful, clearly marked result instead of sending when the email must not go out:
// test mode is on, or every recipient is a test address. Returns null when the email may be sent.
export function suppressSend(recipients: string | string[], label: string): SendResult | null {
  const list = (Array.isArray(recipients) ? recipients : [recipients]).map((r) => (r ?? "").trim()).filter(Boolean);
  const test = testModeOn();
  if (!test && !(list.length > 0 && list.every(isTestAddress))) return null;
  console.log(
    "email suppressed",
    JSON.stringify({ label: label.slice(0, 120), recipients: list.length, reason: test ? "test mode" : "test recipients" }),
  );
  return { id: `suppressed:${Date.now().toString(36)}`, error: null };
}
