import type { Metadata } from "next";
import { OrderLogistics } from "@/components/OrderLogistics";
import Link from "next/link";
import { notFound } from "next/navigation";
import { randomUUID } from "node:crypto";
import { getAdmin } from "@/auth";
import { safeQuery } from "@/lib/db";
import { DbNotice } from "@/components/DataTable";
import { AttachmentTable, Card, Notice, UPLOAD_MESSAGES, UploadForm } from "@/components/Attachments";
import { ATTACHMENT_COLUMNS, ORDER_DOCUMENT_TYPES, type AttachmentRow } from "@/lib/files";
import { ORDER_STAGES } from "@/lib/orders";
import { formatMoney } from "@/lib/quote";
import { issuePo, updateMilestone } from "./actions";
import { OrderDetailsForm } from "@/components/OrderDetailsForm";

export const metadata: Metadata = { title: "Order" };

type OrderRow = {
  id: string;
  reference: string | null;
  inquiry_id: string | null;
  inquiry_reference: string | null;
  shipment_stage: string;
  value_usd: string | null;
  eta: Date | null;
  delivered_at: Date | null;
  created_at: Date;
  updated_at: Date;
  buyer: string | null;
  buyer_email: string | null;
  supplier: string | null;
  supplier_email: string | null;
  supplier_quote_id: string | null;
  po_sent_at: Date | null;
};

type ActivityRow = { note: string; created_by: string | null; created_at: Date };

const MILESTONE_MESSAGES: Record<string, string> = {
  supplier_required: "Assign a supplier in the Supplier and ETA card before moving the order to PO Issued or later.",
  eta_required: "Set an ETA in the Supplier and ETA card before marking the order Shipped.",
  stage: "Choose one of the listed milestones.",
  date: "The delivery time must be a valid date and time that is not in the future.",
  save_failed: "The milestone could not be saved. Please try again.",
};

const PO_MESSAGES: Record<string, [string, "success" | "error"]> = {
  sent: ["Purchase order emailed to the supplier and the order set to PO Issued.", "success"],
  already_sent: ["The purchase order was already sent; nothing was sent again.", "success"],
  in_progress: ["The purchase order is being sent right now; refresh in a minute.", "success"],
  failed: ["The purchase order could not be sent. The order stays at Deposit Received; see the activity and try again.", "error"],
  forbidden: ["Only administrators can issue purchase orders.", "error"],
};


function utc(value: Date) {
  return value.toISOString().slice(0, 16).replace("T", " ") + " UTC";
}

function Field({ label, value }: { label: string; value: string | null | undefined }) {
  return (
    <div>
      <dt className="text-xs font-semibold uppercase tracking-wide text-stone-500">{label}</dt>
      <dd className="mt-0.5 text-sm text-stone-800">{value || "—"}</dd>
    </div>
  );
}

export default async function OrderPage({
  params,
  searchParams,
}: {
  params: Promise<{ id: string }>;
  searchParams: Promise<Record<string, string | string[] | undefined>>;
}) {
  const admin = await getAdmin();
  const { id } = await params;
  const sp = await searchParams;
  if (!/^\d{1,18}$/.test(id)) notFound();

  const { rows, error } = await safeQuery<OrderRow>(
    "SELECT o.id, o.reference, o.inquiry_id, i.reference AS inquiry_reference, o.shipment_stage, o.value_usd, o.eta, " +
      "o.delivered_at, o.created_at, o.updated_at, o.supplier_quote_id, o.po_sent_at, b.company_name AS buyer, b.email AS buyer_email, " +
      "s.company_name AS supplier, s.email AS supplier_email " +
      "FROM orders o LEFT JOIN inquiries i ON i.id = o.inquiry_id LEFT JOIN buyers b ON b.id = o.buyer_id " +
      "LEFT JOIN suppliers s ON s.id = o.supplier_id WHERE o.id = $1",
    [id],
  );
  if (error) return <DbNotice error={error} />;
  const order = rows[0];
  if (!order) notFound();

  const [attachments, activity] = await Promise.all([
    safeQuery<AttachmentRow>(
      `SELECT ${ATTACHMENT_COLUMNS} FROM attachments WHERE entity_type = 'order' AND entity_id = $1 ORDER BY created_at DESC`,
      [id],
    ),
    safeQuery<ActivityRow>(
      "SELECT note, created_by, created_at FROM activities WHERE entity_type = 'order' AND entity_id = $1 ORDER BY created_at DESC LIMIT 50",
      [id],
    ),
  ]);

  // When each milestone was reached: the latest "Milestone: X" activity, the order's creation for
  // the first stage, and delivered_at for delivery.
  const reached = new Map<string, Date>();
  for (const a of [...activity.rows].reverse()) {
    const m = a.note.match(/^Milestone: (.+?)(?: \(|$)/);
    if (m && ORDER_STAGES.includes(m[1])) reached.set(m[1], a.created_at);
  }
  if (!reached.has(ORDER_STAGES[0])) reached.set(ORDER_STAGES[0], order.created_at);
  if (order.delivered_at) reached.set("Delivered", order.delivered_at);
  const current = Math.max(0, ORDER_STAGES.indexOf(order.shipment_stage));
  const milestoneError = typeof sp.milestone_error === "string" ? sp.milestone_error : "";
  const uploadError = typeof sp.upload_error === "string" ? sp.upload_error : "";

  return (
    <div className="space-y-6">
      <div>
        <Link href="/orders" className="text-sm text-nile-700 hover:underline">
          ← All orders
        </Link>
        <h1 className="mt-1 font-serif text-2xl text-nile-900">{order.reference ?? `Order #${order.id}`}</h1>
        <p className="mt-1 text-sm text-stone-600">
          {order.buyer ?? "No buyer"} · {order.supplier ?? "No supplier"} · current milestone: {order.shipment_stage}
        </p>
      </div>

      {sp.milestone ? <Notice tone="success">Milestone updated.</Notice> : null}
      {milestoneError ? <Notice tone="error">{MILESTONE_MESSAGES[milestoneError] ?? "The milestone was not saved."}</Notice> : null}
      {sp.uploaded ? <Notice tone="success">Document uploaded to the vault.</Notice> : null}
      {uploadError ? <Notice tone="error">{UPLOAD_MESSAGES[uploadError] ?? "The upload failed."}</Notice> : null}

      <div className="grid gap-6 lg:grid-cols-3">
        <Card title="Order">
          <dl className="space-y-3">
            <Field label="Buyer" value={[order.buyer, order.buyer_email].filter(Boolean).join(" · ")} />
            <Field label="Supplier" value={[order.supplier, order.supplier_email].filter(Boolean).join(" · ")} />
            <Field label="Value (USD)" value={order.value_usd === null ? null : formatMoney(Number(order.value_usd))} />
            <Field label="ETA" value={order.eta ? order.eta.toISOString().slice(0, 10) : null} />
            <div>
              <dt className="text-xs font-semibold uppercase tracking-wide text-stone-500">Inquiry</dt>
              <dd className="mt-0.5 text-sm">
                {order.inquiry_id ? (
                  <Link href={`/inquiries/${order.inquiry_id}`} className="text-nile-700 hover:underline">
                    {order.inquiry_reference ?? `#${order.inquiry_id}`}
                  </Link>
                ) : (
                  "—"
                )}
              </dd>
            </div>
          </dl>
        </Card>

        <Card title="Logistics milestones">
          <ol className="space-y-3">
            {ORDER_STAGES.map((stage, i) => {
              const done = i <= current;
              const at = reached.get(stage);
              return (
                <li key={stage} className="flex items-start gap-3">
                  <span
                    className={`mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-xs font-semibold ${
                      done ? "bg-nile-900 text-white" : "border border-stone-300 text-stone-400"
                    }`}
                  >
                    {done ? "✓" : i + 1}
                  </span>
                  <span className="text-sm">
                    <span className={done ? "font-medium text-nile-900" : "text-stone-500"}>{stage}</span>
                    {done && at ? <span className="block text-xs text-stone-500">{utc(at)}</span> : null}
                  </span>
                </li>
              );
            })}
          </ol>
        </Card>

        <OrderDetailsForm orderId={id} sp={sp} />
        <OrderLogistics id={id} sp={sp} />
        <Card title="Update milestone">
          <form action={updateMilestone} className="space-y-3">
            <input type="hidden" name="order_id" value={order.id} />
            <label className="block text-sm">
              <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-stone-500">Milestone</span>
              <select name="stage" defaultValue={order.shipment_stage} className="w-full rounded-md border border-stone-300 bg-white px-2 py-1.5 text-sm">
                {ORDER_STAGES.map((stage) => (
                  <option key={stage} value={stage}>
                    {stage}
                  </option>
                ))}
              </select>
            </label>
            <label className="block text-sm">
              <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-stone-500">
                Delivered at, UTC (only for Delivered; blank = now)
              </span>
              <input type="datetime-local" name="delivered_at" className="w-full rounded-md border border-stone-300 bg-white px-2 py-1.5 text-sm" />
            </label>
            <label className="block text-sm">
              <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-stone-500">Note (optional)</span>
              <input name="note" maxLength={300} className="w-full rounded-md border border-stone-300 bg-white px-2 py-1.5 text-sm" placeholder="e.g. B/L number, vessel, QC result" />
            </label>
            <button type="submit" className="rounded-md bg-nile-900 px-4 py-2 text-sm font-medium text-white hover:bg-nile-700">
              Save milestone
            </button>
          </form>
        </Card>
      </div>

      {order.supplier_quote_id ? (
        <Card title="Purchase order" id="po">
          {typeof sp.po === "string" && PO_MESSAGES[sp.po] ? <Notice tone={PO_MESSAGES[sp.po][1]}>{PO_MESSAGES[sp.po][0]}</Notice> : null}
          <p className="text-sm text-stone-700">
            {order.po_sent_at
              ? `Purchase order emailed to ${order.supplier_email ?? "the supplier"} on ${utc(order.po_sent_at)} at the supplier's base price.`
              : order.shipment_stage === "Deposit Received"
                ? "Deposit received from the buyer; the purchase order has not been sent to the supplier yet."
                : "No purchase order was sent from the CRM for this order."}
          </p>
          {!order.po_sent_at && order.shipment_stage === "Deposit Received" && admin ? (
            <form action={issuePo}>
              <input type="hidden" name="order_id" value={order.id} />
              <button type="submit" className="rounded-md bg-nile-900 px-4 py-2 text-sm font-medium text-white hover:bg-nile-700">
                Send purchase order to the supplier
              </button>
            </form>
          ) : null}
        </Card>
      ) : null}

      <Card title="Document vault" id="documents">
        {attachments.error ? <DbNotice error={attachments.error} /> : null}
        <div className="grid gap-6 lg:grid-cols-2">
          {ORDER_DOCUMENT_TYPES.map((type) => (
            <div key={type} className="space-y-2">
              <h3 className="text-sm font-semibold text-nile-900">{type}</h3>
              <AttachmentTable rows={attachments.rows.filter((a) => a.document_type === type)} empty={`No ${type} uploaded yet.`} />
              <UploadForm entityType="order" entityId={order.id} uploadKey={randomUUID()} fixedType={type} />
            </div>
          ))}
        </div>
      </Card>

      <Card title="Activity">
        {activity.rows.length ? (
          <ul className="divide-y divide-stone-100 text-sm">
            {activity.rows.map((a, i) => (
              <li key={i} className="py-2">
                <span className="text-stone-800">{a.note}</span>
                <span className="block text-xs text-stone-500">
                  {utc(a.created_at)} · {a.created_by ?? "system"}
                </span>
              </li>
            ))}
          </ul>
        ) : (
          <p className="text-sm text-stone-500">No activity yet.</p>
        )}
      </Card>
    </div>
  );
}
