"use server";

import { revalidatePath } from "next/cache";
import { redirect } from "next/navigation";
import { requireUser } from "@/auth";
import { query } from "@/lib/db";
import { BUYER_STATUSES, EMAIL_PATTERN, ID, PHONE_PATTERN, formText } from "@/lib/crm";

// Creates a buyer contact, or updates one when the form carries an id. Every save is logged.
export async function saveBuyer(formData: FormData) {
  const user = await requireUser();
  const id = formText(formData, "id", 20);
  if (id && !ID.test(id)) redirect("/buyers");
  const back = id ? `/buyers/${id}` : "/buyers/new";

  const v = {
    company: formText(formData, "company_name", 200),
    contact: formText(formData, "contact_name", 200),
    title: formText(formData, "job_title", 120),
    email: formText(formData, "email", 254).toLowerCase(),
    phone: formText(formData, "phone", 30),
    type: formText(formData, "property_type", 80),
    atoll: formText(formData, "atoll", 120),
    country: formText(formData, "country", 80) || "Maldives",
    status: formText(formData, "status", 20),
    notes: formText(formData, "notes", 4000),
  };
  const fail = (code: string): never => redirect(`${back}?error=${code}${id ? "#edit" : ""}`);
  if (!v.company) fail("company");
  if (v.email && !EMAIL_PATTERN.test(v.email)) fail("email");
  if (v.phone && !PHONE_PATTERN.test(v.phone)) fail("phone");
  if (!BUYER_STATUSES.includes(v.status)) fail("status");

  let savedId = id;
  let duplicate = false;
  try {
    if (v.email) {
      const dup = await query<{ id: string }>(
        "SELECT id FROM buyers WHERE lower(email) = $1 AND ($2::bigint IS NULL OR id <> $2::bigint) LIMIT 1",
        [v.email, id || null],
      );
      duplicate = dup.length > 0;
    }
    if (!duplicate) {
      const params = [v.company, v.contact || null, v.title || null, v.email || null, v.phone || null, v.type || null, v.atoll || null, v.country, v.status, v.notes || null];
      const rows = id
        ? await query<{ id: string }>(
            "UPDATE buyers SET company_name = $1, contact_name = $2, job_title = $3, email = $4, phone = $5, property_type = $6, " +
              "atoll = $7, country = $8, status = $9, notes = $10, updated_at = now() WHERE id = $11 RETURNING id",
            [...params, id],
          )
        : await query<{ id: string }>(
            "INSERT INTO buyers (company_name, contact_name, job_title, email, phone, property_type, atoll, country, status, notes) " +
              "VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10) RETURNING id",
            params,
          );
      savedId = rows[0]?.id ?? "";
      if (savedId) {
        await query("INSERT INTO activities (entity_type, entity_id, note, created_by) VALUES ('buyer', $1, $2, $3)", [
          savedId,
          id ? "Buyer details updated" : "Buyer created",
          user.email,
        ]);
      }
    }
  } catch (err) {
    console.error("buyers: save failed", err instanceof Error ? err.message : String(err));
    fail("save_failed");
  }
  if (duplicate) fail("duplicate");
  if (!savedId) redirect("/buyers");

  revalidatePath("/buyers");
  revalidatePath(`/buyers/${savedId}`);
  redirect(`/buyers/${savedId}?saved=1`);
}
