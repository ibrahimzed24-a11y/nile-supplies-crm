"use server";

import { revalidatePath } from "next/cache";
import { redirect } from "next/navigation";
import { requireUser } from "@/auth";
import { query } from "@/lib/db";
import { EMAIL_PATTERN, ID, PHONE_PATTERN, SUPPLIER_STATUSES, formDate, formText } from "@/lib/crm";

function days(formData: FormData, name: string): number | null | undefined {
  const raw = formText(formData, name, 4);
  if (!raw) return null;
  if (!/^\d{1,3}$/.test(raw)) return undefined;
  const n = Number(raw);
  return n <= 365 ? n : undefined;
}

// Creates a supplier, or updates one when the form carries an id. The legacy single category
// column keeps the first category so older screens and the RFQ code still read a value.
export async function saveSupplier(formData: FormData) {
  const user = await requireUser();
  const id = formText(formData, "id", 20);
  if (id && !ID.test(id)) redirect("/suppliers");
  const back = id ? `/suppliers/${id}` : "/suppliers/new";
  const fail = (code: string): never => redirect(`${back}?error=${code}${id ? "#edit" : ""}`);

  const categories = [...new Set(formData.getAll("categories").map((c) => String(c).trim().slice(0, 80)).filter(Boolean))].slice(0, 12);
  const v = {
    company: formText(formData, "company_name", 200),
    contact: formText(formData, "contact_name", 200),
    email: formText(formData, "email", 254).toLowerCase(),
    phone: formText(formData, "phone", 30),
    governorate: formText(formData, "governorate", 80),
    status: formText(formData, "status", 20),
    capacity: formText(formData, "capacity", 300),
    notes: formText(formData, "notes", 4000),
    min: days(formData, "lead_time_min_days"),
    max: days(formData, "lead_time_max_days"),
  };
  if (!v.company) fail("company");
  if (!categories.length) fail("category");
  if (v.email && !EMAIL_PATTERN.test(v.email)) fail("email");
  if (v.phone && !PHONE_PATTERN.test(v.phone)) fail("phone");
  if (!SUPPLIER_STATUSES.includes(v.status)) fail("status");
  if (v.min === undefined || v.max === undefined || (v.min !== null && v.max !== null && v.min > v.max)) fail("lead_time");

  let savedId = id;
  let duplicate = false;
  try {
    if (v.email) {
      const dup = await query<{ id: string }>(
        "SELECT id FROM suppliers WHERE lower(email) = $1 AND ($2::bigint IS NULL OR id <> $2::bigint) LIMIT 1",
        [v.email, id || null],
      );
      duplicate = dup.length > 0;
    }
    if (!duplicate) {
      const params = [
        v.company, v.contact || null, v.email || null, v.phone || null, categories[0], categories, v.governorate || null,
        v.status, v.capacity || null, v.min ?? null, v.max ?? null, v.notes || null,
      ];
      const rows = id
        ? await query<{ id: string }>(
            "UPDATE suppliers SET company_name = $1, contact_name = $2, email = $3, phone = $4, category = $5, categories = $6::text[], " +
              "governorate = $7, status = $8, capacity = $9, lead_time_min_days = $10, lead_time_max_days = $11, notes = $12, " +
              "updated_at = now() WHERE id = $13 RETURNING id",
            [...params, id],
          )
        : await query<{ id: string }>(
            "INSERT INTO suppliers (company_name, contact_name, email, phone, category, categories, governorate, status, capacity, " +
              "lead_time_min_days, lead_time_max_days, notes) VALUES ($1, $2, $3, $4, $5, $6::text[], $7, $8, $9, $10, $11, $12) RETURNING id",
            params,
          );
      savedId = rows[0]?.id ?? "";
      if (savedId) {
        await query("INSERT INTO activities (entity_type, entity_id, note, created_by) VALUES ('supplier', $1, $2, $3)", [
          savedId,
          id ? "Supplier details updated" : "Supplier created",
          user.email,
        ]);
      }
    }
  } catch (err) {
    console.error("suppliers: save failed", err instanceof Error ? err.message : String(err));
    fail("save_failed");
  }
  if (duplicate) fail("duplicate");
  if (!savedId) redirect("/suppliers");

  revalidatePath("/suppliers");
  revalidatePath(`/suppliers/${savedId}`);
  revalidatePath("/dashboard");
  redirect(`/suppliers/${savedId}?saved=1`);
}

// Records a certification exactly as shown on the certificate the supplier provided.
export async function addCertification(formData: FormData) {
  const user = await requireUser();
  const supplierId = formText(formData, "supplier_id", 20);
  if (!ID.test(supplierId)) redirect("/suppliers");
  const back = `/suppliers/${supplierId}`;
  const fail = (code: string): never => redirect(`${back}?error=${code}#certifications`);

  const name = formText(formData, "name", 120);
  const issuedOn = formDate(formData, "issued_on");
  const expiresOn = formDate(formData, "expires_on");
  if (!name) fail("cert_name");
  if (issuedOn === null || !expiresOn || (issuedOn && issuedOn > expiresOn)) fail("cert_dates");

  let ok = false;
  try {
    const rows = await query<{ id: string }>(
      "INSERT INTO supplier_certifications (supplier_id, name, certificate_number, issued_by, issued_on, expires_on, notes, created_by) " +
        "SELECT id, $2, $3, $4, $5::date, $6::date, $7, $8 FROM suppliers WHERE id = $1 RETURNING id",
      [
        supplierId, name, formText(formData, "certificate_number", 120) || null, formText(formData, "issued_by", 200) || null,
        issuedOn || null, expiresOn, formText(formData, "notes", 1000) || null, user.email,
      ],
    );
    ok = rows.length > 0;
    if (ok) {
      await query("INSERT INTO activities (entity_type, entity_id, note, created_by) VALUES ('supplier', $1, $2, $3)", [
        supplierId,
        `Certification added: ${name} (expires ${expiresOn})`,
        user.email,
      ]);
    }
  } catch (err) {
    console.error("suppliers: certification failed", err instanceof Error ? err.message : String(err));
    fail("cert_failed");
  }
  if (!ok) redirect("/suppliers");
  revalidatePath(back);
  revalidatePath("/dashboard");
  redirect(`${back}?cert=1#certifications`);
}
