import { createHash, randomUUID } from "node:crypto";

// Links handed to suppliers and buyers carry a random v4 UUID. Only its SHA-256 is stored, so a
// database read never yields a working link; every lookup hashes the token from the URL.
const UUID_V4 = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;

export const CRM_BASE_URL = "https://crm.nilesupplies.com";
export const SITE_BASE_URL = "https://nilesupplies.com";

export function isToken(value: unknown): value is string {
  return typeof value === "string" && UUID_V4.test(value);
}

export function hashToken(token: string) {
  return createHash("sha256").update(token.toLowerCase()).digest("hex");
}

export function newToken() {
  const token = randomUUID();
  return { token, hash: hashToken(token) };
}

export function supplierQuoteUrl(token: string) {
  return `${CRM_BASE_URL}/supplier-quote/${token}`;
}

// nilesupplies.com redirects /approve-quote/* to the same path on the CRM.
export function approvalUrl(token: string) {
  return `${SITE_BASE_URL}/approve-quote/${token}`;
}
