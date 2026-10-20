"use server";

import { revalidatePath } from "next/cache";
import { redirect } from "next/navigation";
import { getAdmin, requireUser } from "@/auth";
import { query } from "@/lib/db";
import { runSelfTest } from "@/lib/workflow-selftest";
import {
  INCOTERMS, OFFER_SOURCES, WORKFLOWS, addOffer, changeInquiryStatus, createOrderFromInquiry, logWorkflow, purgeTestRecords,
  recordEta, recordTemperature, refreshAlerts, setWorkflow, workflowEnabled, type WorkflowKey,
} from "@/lib/workflows";

const ID = /^\d{1,18}$/;
const str = (f: FormData, k: string, max = 500) => String(f.get(k) ?? "").trim().slice(0, max);
const num = (v: string) => (v === "" ? null : Number(v));
const fail = (msg: string) => msg.replace(/[^\w .,:()'-]/g, " ").slice(0, 200);

async function admin() {
  const user = await getAdmin();
  if (!user) redirect("/workflows?error=" + encodeURIComponent("Only an admin can do this."));
  return user;
}

export async function toggleWorkflow(formData: FormData) {
  const user = await admin();
  const key = str(formData, "key") as WorkflowKey;
  if (!WORKFLOWS.some((w) => w.key === key)) redirect("/workflows");
  const on = str(formData, "enabled") === "1";
  await setWorkflow(key, on, user.email);
  revalidatePath("/workflows");
  redirect("/workflows?saved=" + key);
}

export async function runWorkflowSelfTest() {
  const user = await admin();
  const results = await runSelfTest(user.email);
  const failed = results.filter((r) => !r.ok).length;
  revalidatePath("/workflows");
  redirect("/workflows?selftest=" + (results.length - failed) + "-" + failed + "#log");
}

export async function purgeTests() {
  const user = await admin();
  try {
    await purgeTestRecords();
    await logWorkflow("intake_dedup", "info", "Test records purged", { actor: user.email });
  } catch (err) {
    await logWorkflow("intake_dedup", "failed", "Purge failed: " + (err instanceof Error ? err.message : err), { actor: user.email });
    redirect("/workflows?error=" + encodeURIComponent("Purge failed, see the log."));
  }
  revalidatePath("/workflows");
  redirect("/workflows?purged=1");
}

export async function refreshAlertsNow() {
  const user = await requireUser();
  await refreshAlerts(user.email);
  revalidatePath("/workflows");
  revalidatePath("/dashboard");
  redirect("/workflows?refreshed=1#alerts");
}

export async function acknowledgeAlert(formData: FormData) {
  const user = await requireUser();
  const id = str(formData, "id");
  if (ID.test(id)) await query("UPDATE crm_alerts SET acknowledged_at = now(), acknowledged_by = $2 WHERE id = $1", [id, user.email]);
  revalidatePath("/workflows");
  redirect("/workflows#alerts");
}

// --- Inquiry page -----------------------------------------------------------------------------------
export async function setInquiryStatus(formData: FormData) {
  const user = await requireUser();
  const id = str(formData, "inquiry_id");
  if (!ID.test(id)) redirect("/inquiries");
  const back = "/inquiries/" + id;
  if (!(await workflowEnabled("status_transitions"))) redirect(back + "?wf_error=" + encodeURIComponent("Status transitions are not active.") + "#workflow");
  const r = await changeInquiryStatus(id, str(formData, "from"), str(formData, "to"), user.email);
  if (!r.ok) redirect(back + "?wf_error=" + encodeURIComponent(fail(r.error)) + "#workflow");
  revalidatePath(back);
  redirect(back + "?wf_saved=status#workflow");
}

export async function saveOffer(formData: FormData) {
  const user = await requireUser();
  const id = str(formData, "inquiry_id");
  if (!ID.test(id)) redirect("/inquiries");
  const back = "/inquiries/" + id;
  const err = (m: string) => redirect(back + "?wf_error=" + encodeURIComponent(m) + "#offers");
  if (!(await workflowEnabled("quote_comparison"))) err("Quote comparison is not active.");
  const supplierId = str(formData, "supplier_id");
  const currency = str(formData, "currency", 3).toUpperCase();
  const amount = Number(str(formData, "amount"));
  const incoterm = str(formData, "incoterm");
  const source = str(formData, "source");
  const lead = num(str(formData, "lead_time_days"));
  const validUntil = str(formData, "valid_until") || null;
  if (!ID.test(supplierId)) err("Choose the supplier that sent the offer.");
  if (!/^[A-Z]{3}$/.test(currency)) err("Currency must be a 3-letter code.");
  if (!(amount > 0) || amount > 1e11) err("Enter the amount exactly as the supplier quoted it.");
  if (!INCOTERMS.includes(incoterm)) err("Choose the Incoterm the supplier quoted.");
  if (!OFFER_SOURCES.includes(source)) err("Choose where the offer came from.");
  if (lead !== null && !(Number.isInteger(lead) && lead >= 0 && lead <= 365)) err("Lead time must be 0-365 days.");
  if (validUntil && !/^\d{4}-\d{2}-\d{2}$/.test(validUntil)) err("Valid-until must be a date.");
  const inq = await query<{ is_test: boolean }>("SELECT is_test FROM inquiries WHERE id = $1", [id]);
  if (!inq[0]) redirect("/inquiries");
  const saved = await addOffer({
    inquiryId: id, supplierId, currency, amount, incoterm, leadTimeDays: lead, validUntil,
    moq: str(formData, "moq", 200) || null, notes: str(formData, "notes", 1000) || null, source, isTest: inq[0].is_test, actor: user.email,
  });
  if (!saved) err("This offer is already recorded.");
  await logWorkflow("quote_comparison", "ok", "Supplier offer recorded", { entityType: "inquiry", entityId: id, isTest: inq[0].is_test, actor: user.email });
  revalidatePath(back);
  redirect(back + "?wf_saved=offer#offers");
}

export async function createOrder(formData: FormData) {
  const user = await getAdmin();
  const id = str(formData, "inquiry_id");
  if (!ID.test(id)) redirect("/inquiries");
  const back = "/inquiries/" + id;
  if (!user) redirect(back + "?wf_error=" + encodeURIComponent("Only an admin can create an order.") + "#offers");
  if (!(await workflowEnabled("order_tracking"))) redirect(back + "?wf_error=" + encodeURIComponent("Order tracking is not active.") + "#offers");
  if (str(formData, "deposit_confirmed") !== "1") redirect(back + "?wf_error=" + encodeURIComponent("Confirm that the buyer accepted and the deposit was received.") + "#offers");
  const offerId = str(formData, "offer_id");
  const r = await createOrderFromInquiry(id, ID.test(offerId) ? offerId : null, user.email);
  if (!r.ok) redirect(back + "?wf_error=" + encodeURIComponent(fail(r.error)) + "#offers");
  revalidatePath("/orders");
  redirect("/orders/" + r.id);
}

// --- Order page -------------------------------------------------------------------------------------
export async function saveEta(formData: FormData) {
  const user = await requireUser();
  const id = str(formData, "order_id");
  if (!ID.test(id)) redirect("/orders");
  const back = "/orders/" + id;
  const err = (m: string) => redirect(back + "?wf_error=" + encodeURIComponent(m) + "#logistics");
  if (!(await workflowEnabled("logistics_records"))) err("ETA and temperature records are not active.");
  const eta = str(formData, "eta") || null;
  const source = str(formData, "source");
  if (eta && !/^\d{4}-\d{2}-\d{2}$/.test(eta)) err("ETA must be a date.");
  if (!["supplier", "carrier", "staff"].includes(source)) err("Say who gave the ETA.");
  await recordEta(id, eta, source, str(formData, "note", 500) || null, user.email);
  revalidatePath(back);
  redirect(back + "?wf_saved=eta#logistics");
}

export async function saveTemperature(formData: FormData) {
  const user = await requireUser();
  const id = str(formData, "order_id");
  if (!ID.test(id)) redirect("/orders");
  const back = "/orders/" + id;
  const err = (m: string) => redirect(back + "?wf_error=" + encodeURIComponent(m) + "#logistics");
  if (!(await workflowEnabled("logistics_records"))) err("ETA and temperature records are not active.");
  const at = str(formData, "recorded_at");
  const t = num(str(formData, "temperature_c"));
  const min = num(str(formData, "min_c"));
  const max = num(str(formData, "max_c"));
  if (!at || Number.isNaN(Date.parse(at))) err("Enter when the reading was taken.");
  if (t === null || !(t >= -60 && t <= 60)) err("Temperature must be between -60 and 60 C, as read from the logger.");
  if ((min !== null && Number.isNaN(min)) || (max !== null && Number.isNaN(max)) || (min !== null && max !== null && min > max)) err("Check the allowed range.");
  await recordTemperature({ orderId: id, recordedAt: new Date(at).toISOString(), temperatureC: t!, minC: min, maxC: max,
    location: str(formData, "location", 200) || null, loggerId: str(formData, "logger_id", 100) || null, note: str(formData, "note", 500) || null, actor: user.email });
  await logWorkflow("logistics_records", "ok", "Temperature reading recorded", { entityType: "order", entityId: id, actor: user.email });
  revalidatePath(back);
  redirect(back + "?wf_saved=temperature#logistics");
}
