// Only existing users on this exact email domain may sign in.
export const ALLOWED_EMAIL_DOMAIN = "nilesupplies.com";

export function normalizeEmail(value: unknown): string {
  return typeof value === "string" ? value.trim().toLowerCase() : "";
}

export function isAllowedEmail(value: unknown): boolean {
  const parts = normalizeEmail(value).split("@");
  return parts.length === 2 && parts[0].length > 0 && parts[1] === ALLOWED_EMAIL_DOMAIN;
}
