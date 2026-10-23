"use server";

import bcrypt from "bcryptjs";
import { revalidatePath } from "next/cache";
import { redirect } from "next/navigation";
import { getAdmin } from "@/auth";
import { query } from "@/lib/db";
import { isAllowedEmail, normalizeEmail } from "@/lib/access";

const MIN_LENGTH = 12;
const MAX_BYTES = 72;
const ROLES = ["admin", "staff"];

const field = (formData: FormData, name: string) => {
  const value = formData.get(name);
  return typeof value === "string" ? value : "";
};

// Admin-only: creates a staff or admin account. Same rules as the table's CHECK
// constraint (exact @nilesupplies.com address) and the invitation signup (12-72 chars).
export async function createUser(formData: FormData) {
  const admin = await getAdmin();
  if (!admin) redirect("/admin/users?error=denied");

  const name = field(formData, "name").trim();
  const email = normalizeEmail(field(formData, "email"));
  const password = field(formData, "password");
  const role = field(formData, "role");

  if (!name || name.length > 100) redirect("/admin/users?error=name");
  if (!isAllowedEmail(email) || email.length > 254) redirect("/admin/users?error=email");
  if (password.length < MIN_LENGTH || Buffer.byteLength(password, "utf8") > MAX_BYTES) redirect("/admin/users?error=password");
  if (!ROLES.includes(role)) redirect("/admin/users?error=role");

  try {
    await query("INSERT INTO crm_users (email, name, role, password_hash) VALUES ($1, $2, $3, $4)", [
      email,
      name,
      role,
      await bcrypt.hash(password, 12),
    ]);
  } catch (err) {
    const code = (err as { code?: string }).code;
    if (code === "23505") redirect("/admin/users?error=taken");
    console.error("users: create failed", err instanceof Error ? err.message : String(err));
    redirect("/admin/users?error=failed");
  }
  revalidatePath("/admin/users");
  redirect("/admin/users?created=1");
}

// Admin-only: revokes or restores access. Takes effect on the target's next request
// (requireUser/getUser re-check is_active on every request). An admin cannot deactivate
// or demote their own account.
export async function setUserActive(formData: FormData) {
  const admin = await getAdmin();
  if (!admin) redirect("/admin/users?error=denied");
  const id = field(formData, "id");
  const active = field(formData, "active") === "1";
  if (!/^\d{1,18}$/.test(id)) redirect("/admin/users?error=id");

  const rows = await query<{ email: string }>("SELECT email FROM crm_users WHERE id = $1", [id]);
  if (!rows[0]) redirect("/admin/users?error=id");
  if (rows[0].email.toLowerCase() === admin.email.toLowerCase()) redirect("/admin/users?error=self");

  try {
    await query("UPDATE crm_users SET is_active = $2 WHERE id = $1", [id, active]);
  } catch (err) {
    console.error("users: is_active change failed", err instanceof Error ? err.message : String(err));
    redirect("/admin/users?error=failed");
  }
  // Drop any throttle rows for the account so a freshly activated person starts clean.
  if (active) await query("DELETE FROM login_attempts WHERE scope = 'email' AND key = $1", [rows[0].email.toLowerCase()]);
  revalidatePath("/admin/users");
  redirect(`/admin/users?${active ? "activated" : "deactivated"}=1`);
}

// Admin-only: switches a person between staff and admin. An admin cannot change their own role.
export async function setUserRole(formData: FormData) {
  const admin = await getAdmin();
  if (!admin) redirect("/admin/users?error=denied");
  const id = field(formData, "id");
  const role = field(formData, "role");
  if (!/^\d{1,18}$/.test(id) || !ROLES.includes(role)) redirect("/admin/users?error=id");

  const rows = await query<{ email: string }>("SELECT email FROM crm_users WHERE id = $1", [id]);
  if (!rows[0]) redirect("/admin/users?error=id");
  if (rows[0].email.toLowerCase() === admin.email.toLowerCase()) redirect("/admin/users?error=self");

  try {
    await query("UPDATE crm_users SET role = $2 WHERE id = $1", [id, role]);
  } catch (err) {
    console.error("users: role change failed", err instanceof Error ? err.message : String(err));
    redirect("/admin/users?error=failed");
  }
  revalidatePath("/admin/users");
  redirect("/admin/users?role_saved=1");
}
