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

