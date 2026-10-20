"use server";

import { revalidatePath } from "next/cache";
import { redirect } from "next/navigation";
import { getAdmin, requireUser } from "@/auth";
import { query } from "@/lib/db";
import { ORDER_STAGES } from "@/lib/orders";
import { issuePurchaseOrder } from "@/lib/supplier-quote";

// SOP-04: moves an order through its logistics milestones and logs each change.
export async function updateMilestone(formData: FormData) {
  const user = await requireUser();
  const orderId = String(formData.get("order_id") ?? "").trim();
  if (!/^\d{1,18}$/.test(orderId)) redirect("/orders");
  const back = `/orders/${orderId}`;

  const stage = String(formData.get("stage") ?? "");
  if (!ORDER_STAGES.includes(stage)) redirect(`${back}?milestone_error=stage`);

  // A PO needs a supplier, and a shipment needs an ETA, before the milestone can be recorded.
  const current = await query<{ supplier_id: string | null; eta: string | null }>(
    "SELECT supplier_id::text AS supplier_id, eta::text AS eta FROM orders WHERE id = $1",
    [orderId],
  );
  if (!current[0]) redirect("/orders");
  if (ORDER_STAGES.indexOf(stage) >= ORDER_STAGES.indexOf("PO Issued") && !current[0].supplier_id) {
    redirect(`${back}?milestone_error=supplier_required#details`);
  }
  if (stage === "Shipped" && !current[0].eta) redirect(`${back}?milestone_error=eta_required#details`);

  const rawDelivered = String(formData.get("delivered_at") ?? "").trim();
  let deliveredAt: string | null = null;
  if (stage === "Delivered" && rawDelivered) {
    const parsed = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(rawDelivered) ? new Date(`${rawDelivered}:00Z`) : null;
    if (!parsed || Number.isNaN(parsed.getTime()) || parsed.getTime() > Date.now() + 60_000) {
      redirect(`${back}?milestone_error=date`);
    }
    deliveredAt = parsed.toISOString();
  }
  const note = String(formData.get("note") ?? "").trim().slice(0, 300);

  let found = false;
  try {
    // delivered_at keeps its first value while the order stays Delivered, so re-saving does not
    // move the post-delivery window; leaving Delivered clears it.
    const rows = await query<{ id: string }>(
      `WITH upd AS (
         UPDATE orders SET shipment_stage = $2,
           delivered_at = CASE
             WHEN $2 <> 'Delivered' THEN NULL
             WHEN $3::timestamptz IS NOT NULL THEN $3::timestamptz
             ELSE COALESCE(delivered_at, now())
           END,
           updated_at = now()
         WHERE id = $1
         RETURNING id
       )
       INSERT INTO activities (entity_type, entity_id, note, created_by)
       SELECT 'order', id, $4, $5 FROM upd
       RETURNING entity_id AS id`,
      [orderId, stage, deliveredAt, `Milestone: ${stage}${note ? ` (${note})` : ""}`, user.email],
    );
    found = rows.length > 0;
  } catch (err) {
    console.error("orders: milestone update failed", err instanceof Error ? err.message : String(err));
    redirect(`${back}?milestone_error=save_failed`);
  }
  if (!found) redirect("/orders");

  revalidatePath(back);
  revalidatePath("/orders");
  redirect(`${back}?milestone=1`);
}

// Re-sends the purchase order for an order created from an approved supplier quote when the PO
// email failed. The email slot is claimed first, so a PO that went out is never sent twice.
export async function issuePo(formData: FormData) {
  const admin = await getAdmin();
  const orderId = String(formData.get("order_id") ?? "").trim();
  if (!/^\d{1,18}$/.test(orderId)) redirect("/orders");
  const back = `/orders/${orderId}`;
  if (!admin) redirect(`${back}?po=forbidden#po`);
  const step = await issuePurchaseOrder(orderId, admin.email);
  revalidatePath(back);
  revalidatePath("/orders");
  redirect(`${back}?po=${step.result}#po`);
}


// Assigns the supplier and the ETA. Neither can be cleared once set, the supplier must not be
// paused, and the ETA must fall between the order date and 18 months after it.
export async function updateOrderDetails(formData: FormData) {
  const user = await requireUser();
  const orderId = String(formData.get("order_id") ?? "").trim();
  if (!/^\d{1,18}$/.test(orderId)) redirect("/orders");
  const back = `/orders/${orderId}`;
  const fail = (code: string): never => redirect(`${back}?details_error=${code}#details`);

  const supplierId = String(formData.get("supplier_id") ?? "").trim();
  const eta = String(formData.get("eta") ?? "").trim();
  if (supplierId && !/^\d{1,18}$/.test(supplierId)) fail("supplier");
  if (eta) {
    const parsed = /^\d{4}-\d{2}-\d{2}$/.test(eta) ? new Date(`${eta}T00:00:00Z`) : null;
    if (!parsed || Number.isNaN(parsed.getTime()) || parsed.toISOString().slice(0, 10) !== eta) fail("eta");
  }

  const rows = await query<{ supplier_id: string | null; eta: string | null; created: string; supplier_ok: boolean; supplier_name: string | null }>(
    "SELECT o.supplier_id::text AS supplier_id, o.eta::text AS eta, o.created_at::date::text AS created, " +
      "($2::bigint IS NULL OR EXISTS (SELECT 1 FROM suppliers s WHERE s.id = $2::bigint AND (s.status <> 'paused' OR s.id = o.supplier_id))) AS supplier_ok, " +
      "(SELECT company_name FROM suppliers WHERE id = $2::bigint) AS supplier_name FROM orders o WHERE o.id = $1",
    [orderId, supplierId || null],
  );
  const cur = rows[0];
  if (!cur) redirect("/orders");
  if (!supplierId && cur.supplier_id) fail("supplier_clear");
  if (!cur.supplier_ok) fail("supplier");
  if (!eta && cur.eta) fail("eta_clear");
  if (eta) {
    const latest = new Date(`${cur.created}T00:00:00Z`);
    latest.setUTCMonth(latest.getUTCMonth() + 18);
    if (eta < cur.created || eta > latest.toISOString().slice(0, 10)) fail("eta_range");
  }

  const changes = [
    supplierId !== (cur.supplier_id ?? "") ? `supplier: ${cur.supplier_name ?? "none"}` : "",
    eta !== (cur.eta ?? "") ? `ETA: ${eta}` : "",
  ].filter(Boolean);
  if (changes.length) {
    let saved = true;
    try {
      await query("UPDATE orders SET supplier_id = $2::bigint, eta = $3::date, updated_at = now() WHERE id = $1", [orderId, supplierId || null, eta || null]);
      await query("INSERT INTO activities (entity_type, entity_id, note, created_by) VALUES ('order', $1, $2, $3)", [
        orderId,
        `Order details updated (${changes.join(", ")})`,
        user.email,
      ]);
    } catch (err) {
      console.error("orders: details update failed", err instanceof Error ? err.message : String(err));
      saved = false;
    }
    if (!saved) fail("save_failed");
  }
  revalidatePath(back);
  revalidatePath("/orders");
  revalidatePath("/dashboard");
  redirect(`${back}?details=1#details`);
}
