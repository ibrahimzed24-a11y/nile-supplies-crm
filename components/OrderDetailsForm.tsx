import Link from "next/link";
import { safeQuery } from "@/lib/db";
import { Card, Notice } from "@/components/Attachments";
import { dateOnly } from "@/lib/crm";
import { updateOrderDetails } from "@/app/(dashboard)/orders/[id]/actions";

export const ORDER_DETAIL_MESSAGES: Record<string, string> = {
  supplier: "Choose an active or onboarding supplier from the list.",
  supplier_clear: "A supplier cannot be removed once set. Choose a different supplier instead.",
  eta: "Enter a valid ETA date.",
  eta_range: "The ETA cannot be before the order date or more than 18 months after it.",
  eta_clear: "The ETA cannot be removed once set. Enter the new date instead.",
  save_failed: "The order details could not be saved. Please try again.",
};

const input = "w-full rounded-md border border-stone-300 bg-white px-2 py-1.5 text-sm";

// Supplier and ETA for an order. Both are required before the PO and shipping milestones.
export async function OrderDetailsForm({ orderId, sp }: { orderId: string; sp: Record<string, string | string[] | undefined> }) {
  const [order, suppliers] = await Promise.all([
    safeQuery<{ supplier_id: string | null; eta: Date | string | null }>("SELECT supplier_id, eta FROM orders WHERE id = $1", [orderId]),
    safeQuery<{ id: string; company_name: string; status: string }>(
      "SELECT id, company_name, status FROM suppliers WHERE status <> 'paused' OR id = (SELECT supplier_id FROM orders WHERE id = $1) ORDER BY company_name",
      [orderId],
    ),
  ]);
  const o = order.rows[0];
  if (!o) return null;
  const error = typeof sp.details_error === "string" ? sp.details_error : "";
  return (
    <Card title="Supplier and ETA" id="details">
      {sp.details === "1" ? <Notice tone="success">Order details saved.</Notice> : null}
      {error ? <Notice tone="error">{ORDER_DETAIL_MESSAGES[error] ?? "The order details were not saved."}</Notice> : null}
      {!o.supplier_id || !o.eta ? (
        <p className="mb-3 text-sm text-red-700">
          {[!o.supplier_id ? "No supplier assigned" : "", !o.eta ? "no ETA set" : ""].filter(Boolean).join(", ")}. A supplier is required from
          “PO Issued” onward and an ETA before “Shipped”.
        </p>
      ) : null}
      <form action={updateOrderDetails} className="grid gap-3 sm:grid-cols-2">
        <input type="hidden" name="order_id" value={orderId} />
        <label className="text-sm">
          <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-stone-500">Supplier</span>
          <select name="supplier_id" defaultValue={o.supplier_id ?? ""} className={input}>
            <option value="">Not assigned</option>
            {suppliers.rows.map((s) => (
              <option key={s.id} value={s.id}>
                {s.company_name}
                {s.status === "active" ? "" : ` (${s.status})`}
              </option>
            ))}
          </select>
        </label>
        <label className="text-sm">
          <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-stone-500">ETA (arrival at destination port)</span>
          <input type="date" name="eta" defaultValue={dateOnly(o.eta)} className={input} />
        </label>
        <div className="flex flex-wrap items-center gap-3 sm:col-span-2">
          <button type="submit" className="rounded-md bg-nile-900 px-4 py-2 text-sm font-medium text-white hover:bg-nile-700">
            Save supplier and ETA
          </button>
          <Link href="#documents" className="text-sm text-nile-700 hover:underline">
            Upload milestone evidence or temperature logs →
          </Link>
        </div>
      </form>
    </Card>
  );
}
