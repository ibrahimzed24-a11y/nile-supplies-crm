import type { Metadata } from "next";
import Link from "next/link";
import { requireUser } from "@/auth";
import { safeQuery } from "@/lib/db";
import { DataTable, PageHeader, formatCell, type Column } from "@/components/DataTable";

export const metadata: Metadata = { title: "Orders" };

const columns: Column[] = [
  {
    key: "reference",
    label: "Reference",
    render: (row) => (
      <Link href={`/orders/${String(row.id)}`} className="font-medium text-nile-700 hover:underline">
        {formatCell(row.reference ?? `#${String(row.id)}`)}
      </Link>
    ),
  },
  { key: "buyer", label: "Buyer" },
  { key: "supplier", label: "Supplier" },
  { key: "shipment_stage", label: "Stage" },
  { key: "value_usd", label: "Value (USD)" },
  { key: "eta", label: "ETA" },
];

export default async function OrdersPage() {
  await requireUser();
  const { rows, error } = await safeQuery(
    "SELECT o.id, o.reference, b.company_name AS buyer, s.company_name AS supplier, o.shipment_stage, o.value_usd, o.eta " +
      "FROM orders o LEFT JOIN buyers b ON b.id = o.buyer_id LEFT JOIN suppliers s ON s.id = o.supplier_id " +
      "ORDER BY o.created_at DESC LIMIT 200",
  );

  return (
    <div className="space-y-6">
      <PageHeader title="Orders" description="Purchase orders from PO to delivery." />
      <DataTable columns={columns} rows={rows} error={error} empty="No orders yet." />
    </div>
  );
}
