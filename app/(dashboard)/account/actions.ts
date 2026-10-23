"use server";

import bcrypt from "bcryptjs";
import { redirect } from "next/navigation";
import { requireUser } from "@/auth";
import { query } from "@/lib/db";

const MIN_LENGTH = 12;
const MAX_BYTES = 72; // bcrypt's limit

// Signed-in staff change their own password: current password required, new password
// 12-72 bytes (bcrypt truncates beyond 72), confirmed twice. The hash is replaced in
// place; existing sessions keep working until they expire.
export async function changePassword(formData: FormData) {
  const user = await requireUser();
  const field = (name: string) => {
    const value = formData.get(name);
    return typeof value === "string" ? value : "";
  };
  const current = field("current");
  const next = field("next");
  const confirm = field("confirm");

  if (!current) redirect("/account?error=current");
  if (next.length < MIN_LENGTH || Buffer.byteLength(next, "utf8") > MAX_BYTES) redirect("/account?error=length");
  if (next !== confirm) redirect("/account?error=match");

  const email = user.email.toLowerCase();
  const rows = await query<{ password_hash: string | null }>("SELECT password_hash FROM crm_users WHERE lower(email) = $1", [email]);
  const hash = rows[0]?.password_hash;
  // Same message for "wrong current password" and "no password on file" (accounts created
  // without one can only sign in once an admin sets it).
  if (!hash || !(await bcrypt.compare(current, hash))) redirect("/account?error=current");

  try {
    await query("UPDATE crm_users SET password_hash = $2 WHERE lower(email) = $1", [email, await bcrypt.hash(next, 12)]);
  } catch (err) {
    console.error("account: password change failed", err instanceof Error ? err.message : String(err));
    redirect("/account?error=failed");
  }
  redirect("/account?changed=1");
}
