import type { Metadata } from "next";
import { requireUser } from "@/auth";
import { safeQuery } from "@/lib/db";
import { DataTable, PageHeader, formatCell, type Column } from "@/components/DataTable";
import { FilterBar } from "@/components/Filters";
import { ORDER_STAGES } from "@/lib/orders";
import { dateOnly, daysFromToday, likePattern, param, type SearchParams } from "@/lib/crm";

export const metadata: Metadata = { title: "Orders" };

const columns: Column[] = [
  { key: "reference", label: "Reference", render: (row) => <span className="font-medium text-nile-700">{formatCell(row.reference ?? `#${String(row.id)}`)}</span> },
  { key: "buyer", label: "Buyer" },
  {
    key: "supplier",
    label: "Supplier",
    render: (row) => (row.supplier ? formatCell(row.supplier) : <span className="font-medium text-red-700">Missing</span>),
  },
  { key: "shipment_stage", label: "Stage" },
  { key: "value_usd", label: "Value (USD)" },
  {
    key: "eta",
    label: "ETA",
    render: (row) => {
      if (!row.eta) return row.shipment_stage === "Delivered" ? "—" : <span className="font-medium text-red-700">Missing</span>;
      const late = row.shipment_stage !== "Delivered" && (daysFromToday(row.eta) ?? 0) < 0;
      return <span className={late ? "font-medium text-red-700" : undefined}>{dateOnly(row.eta) + (late ? " · overdue" : "")}</span>;
    },
  },
];

export default async function OrdersPage({ searchParams }: { searchParams: Promise<SearchParams> }) {
  await requireUser();
  const sp = await searchParams;
  const q = param(sp, "q");
  const stageParam = param(sp, "stage", 40);
  const stage = stageParam === "active" || ORDER_STAGES.includes(stageParam) ? stageParam : "";
  const issue = param(sp, "issue", 20) === "missing" ? "missing" : "";

  const where: string[] = [];
  const values: unknown[] = [];
  if (q) {
    values.push(likePattern(q));
    const n = values.length;
    where.push(`(o.reference ILIKE $${n} OR b.company_name ILIKE $${n} OR s.company_name ILIKE $${n})`);
  }
  if (stage === "active") where.push("o.shipment_stage <> 'Delivered'");
  else if (stage) {
    values.push(stage);
    where.push(`o.shipment_stage = $${values.length}`);
  }
  if (issue) where.push("o.shipment_stage <> 'Delivered' AND (o.supplier_id IS NULL OR o.eta IS NULL OR o.eta < current_date)");

  const { rows, error } = await safeQuery(
    "SELECT o.id, o.reference, b.company_name AS buyer, s.company_name AS supplier, o.shipment_stage, o.value_usd, o.eta " +
      "FROM orders o LEFT JOIN buyers b ON b.id = o.buyer_id LEFT JOIN suppliers s ON s.id = o.supplier_id " +
      (where.length ? "WHERE " + where.join(" AND ") + " " : "") +
      "ORDER BY o.created_at DESC LIMIT 200",
    values,
  );

  return (
    <div className="space-y-6">
      <PageHeader title="Orders" description="Purchase orders from PO to delivery. Click a row to open it." />
      <FilterBar
        action="/orders"
        q={q}
        placeholder="Order reference, buyer or supplier"
        count={error ? undefined : rows.length}
        selects={[
          {
            name: "stage",
            label: "Stage",
            value: stage,
            options: [{ value: "active", label: "All active" }, ...ORDER_STAGES.map((s) => ({ value: s, label: s }))],
          },
          { name: "issue", label: "Issues", value: issue, options: [{ value: "missing", label: "Missing supplier or ETA, or late" }] },
        ]}
      />
      <DataTable columns={columns} rows={rows} error={error} empty="No orders match these filters." rowHref={(row) => `/orders/${String(row.id)}`} />
    </div>
  );
}
