"use server";

import { createHash, createHmac, timingSafeEqual } from "node:crypto";
import bcrypt from "bcryptjs";
import { redirect } from "next/navigation";
import { getSql } from "@/lib/db";
import { isAllowedEmail, normalizeEmail } from "@/lib/access";

// Same rule as the CHECK constraint on crm_users.email: exactly @nilesupplies.com.
const EMAIL_PATTERN = /^[^@\s]+@nilesupplies\.com$/;

function sameValue(a: string, b: string): boolean {
  const left = createHash("sha256").update(a).digest();
  const right = createHash("sha256").update(b).digest();
  return timingSafeEqual(left, right);
}

// The invitation code is never stored: the database only keeps a keyed fingerprint of it.
function invitationFingerprint(code: string, secret: string): string {
  return createHmac("sha256", secret).update("admin-invitation:" + code).digest("hex");
}

function field(formData: FormData, name: string): string {
  const value = formData.get(name);
  return typeof value === "string" ? value : "";
}

export async function createAdminAccount(formData: FormData) {
  const name = field(formData, "name").trim();
  const email = normalizeEmail(field(formData, "email"));
  const password = field(formData, "password");
  const invitation = field(formData, "invitation").trim();

  let error: string | null = null;
  if (!name || name.length > 100) error = "invalid_name";
  else if (!isAllowedEmail(email) || !EMAIL_PATTERN.test(email) || email.length > 254) error = "invalid_email";
  else if (password.length < 12 || Buffer.byteLength(password, "utf8") > 72) error = "weak_password";
  else if (!invitation) error = "invalid_invitation";

  const expected = process.env.ADMIN_INVITATION_CODE;
  const secret = process.env.AUTH_SECRET;
  if (!error && (!expected || !secret)) {
    console.error("signup: admin invitations are not configured");
    error = "unavailable";
  }
  if (!error && !sameValue(invitation, expected!)) error = "invalid_invitation";
  if (error) redirect("/signup?error=" + error);

  const passwordHash = await bcrypt.hash(password, 12);
  const sql = getSql();

  // One transaction: the invitation is marked as used and the admin is created together.
  // The primary key on admin_invitation_uses rejects a second use, even under concurrent
  // requests, and a duplicate email rolls the whole transaction back.
  try {
    await sql.transaction([
      sql.query("INSERT INTO admin_invitation_uses (code_fingerprint, consumed_by) VALUES ($1, $2)", [
        invitationFingerprint(expected!, secret!),
        email,
      ]),
      sql.query("INSERT INTO crm_users (email, name, role, password_hash) VALUES ($1, $2, 'admin', $3)", [
        email,
        name,
        passwordHash,
      ]),
    ]);
  } catch (err) {
    const { code, constraint } = (err ?? {}) as { code?: string; constraint?: string };
    if (code === "23505" && constraint?.startsWith("admin_invitation_uses")) error = "invalid_invitation";
    else if (code === "23505") error = "email_taken";
    else {
      console.error("signup: account creation failed", code ?? "unknown");
      error = "failed";
    }
  }

  if (error) redirect("/signup?error=" + error);
  redirect("/login");
}
