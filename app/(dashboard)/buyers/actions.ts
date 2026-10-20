"use server";

import { revalidatePath } from "next/cache";
import { redirect } from "next/navigation";
import { requireUser } from "@/auth";
import { query } from "@/lib/db";
import { BUYER_STATUSES, EMAIL_PATTERN, ID, PHONE_PATTERN, formText } from "@/lib/crm";
import { DATE_PATTERN, OUTREACH_STATUSES } from "@/components/BuyerForm";
import { sendEmail1 } from "@/lib/outreach";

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
    outreach: formText(formData, "outreach_status", 60),
    contactDate: formText(formData, "last_contact_date", 10),
  };
  const fail = (code: string): never => redirect(`${back}?error=${code}${id ? "#edit" : ""}`);
  if (!v.company) fail("company");
  if (v.email && !EMAIL_PATTERN.test(v.email)) fail("email");
  if (v.phone && !PHONE_PATTERN.test(v.phone)) fail("phone");
  if (!BUYER_STATUSES.includes(v.status)) fail("status");
  if (v.outreach && !OUTREACH_STATUSES.includes(v.outreach)) fail("outreach");
  if (v.contactDate && !DATE_PATTERN.test(v.contactDate)) fail("contact_date");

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
      const params = [v.company, v.contact || null, v.title || null, v.email || null, v.phone || null, v.type || null, v.atoll || null, v.country, v.status, v.notes || null, v.outreach || null, v.contactDate || null];
      const rows = id
        ? await query<{ id: string }>(
            "UPDATE buyers SET company_name = $1, contact_name = $2, job_title = $3, email = $4, phone = $5, property_type = $6, " +
              "atoll = $7, country = $8, status = $9, notes = $10, outreach_status = $11, last_contact_date = $12::date, updated_at = now() WHERE id = $13 RETURNING id",
            [...params, id],
          )
        : await query<{ id: string }>(
            "INSERT INTO buyers (company_name, contact_name, job_title, email, phone, property_type, atoll, country, status, notes, outreach_status, last_contact_date) " +
              "VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11, $12::date) RETURNING id",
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

// Adds a follow-up task to a buyer. The task is logged on the buyer's activity.
export async function addBuyerTask(formData: FormData) {
  const user = await requireUser();
  const id = formText(formData, "buyer_id", 20);
  if (!ID.test(id)) redirect("/buyers");
  const title = formText(formData, "title", 200);
  const due = formText(formData, "due_date", 10);
  if (!title || !DATE_PATTERN.test(due)) redirect(`/buyers/${id}?error=task#tasks`);
  try {
    await query("INSERT INTO buyer_tasks (buyer_id, title, due_date, created_by) VALUES ($1, $2, $3::date, $4)", [id, title, due, user.email]);
    await query("INSERT INTO activities (entity_type, entity_id, note, created_by) VALUES ('buyer', $1, $2, $3)", [id, `Task added: ${title} (due ${due})`, user.email]);
  } catch (err) {
    console.error("buyers: task save failed", err instanceof Error ? err.message : String(err));
    redirect(`/buyers/${id}?error=task#tasks`);
  }
  revalidatePath(`/buyers/${id}`);
  revalidatePath("/tasks");
  redirect(`/buyers/${id}?saved=1#tasks`);
}

// Marks a follow-up task done, then returns to where the button was pressed.
export async function completeBuyerTask(formData: FormData) {
  const user = await requireUser();
  const taskId = formText(formData, "task_id", 20);
  const back = formText(formData, "back", 40) === "tasks" ? "tasks" : "buyer";
  if (!ID.test(taskId)) redirect("/tasks");
  let buyerId = "";
  try {
    const rows = await query<{ buyer_id: string; title: string }>(
      "UPDATE buyer_tasks SET status = 'done', completed_at = now() WHERE id = $1 AND status = 'open' RETURNING buyer_id, title",
      [taskId],
    );
    buyerId = rows[0]?.buyer_id ?? "";
    if (buyerId) {
      await query("INSERT INTO activities (entity_type, entity_id, note, created_by) VALUES ('buyer', $1, $2, $3)", [buyerId, `Task done: ${rows[0].title}`, user.email]);
    }
  } catch (err) {
    console.error("buyers: task complete failed", err instanceof Error ? err.message : String(err));
  }
  revalidatePath("/tasks");
  if (buyerId) revalidatePath(`/buyers/${buyerId}`);
  redirect(back === "tasks" || !buyerId ? "/tasks" : `/buyers/${buyerId}#tasks`);
}

// Sends outreach Email 1 to this buyer; on success the record and a follow-up task are updated.
export async function sendBuyerEmail1(formData: FormData) {
  const user = await requireUser();
  const id = formText(formData, "buyer_id", 20);
  if (!ID.test(id)) redirect("/buyers");
  let outcome = "failed";
  try {
    const result = await sendEmail1(id, user.email);
    outcome = result.ok ? "sent" : "failed";
  } catch (err) {
    console.error("buyers: Email 1 failed", err instanceof Error ? err.message : String(err));
    outcome = "sync_failed";
  }
  revalidatePath("/buyers");
  revalidatePath(`/buyers/${id}`);
  revalidatePath("/tasks");
  redirect(`/buyers/${id}?email1=${outcome}`);
}
