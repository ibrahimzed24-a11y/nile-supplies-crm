import type { Metadata } from "next";
import Link from "next/link";
import { requireUser } from "@/auth";
import { safeQuery } from "@/lib/db";
import { DataTable, PageHeader, formatCell, type Column } from "@/components/DataTable";

export const metadata: Metadata = { title: "Inquiries" };

const CLOSED = ["won", "lost", "closed"];

const columns: Column[] = [
  {
    key: "reference",
    label: "Reference",
    render: (row) => (
      <Link href={`/inquiries/${String(row.id)}`} className="font-medium text-nile-700 hover:underline">
        {formatCell(row.reference ?? `#${String(row.id)}`)}
      </Link>
    ),
  },
  { key: "buyer", label: "Buyer" },
  { key: "category", label: "Category" },
  { key: "status", label: "Status" },
  {
    key: "sla_deadline",
    label: "SLA deadline",
    render: (row) => {
      const deadline = row.sla_deadline;
      if (!(deadline instanceof Date)) return formatCell(deadline);
      const overdue = deadline.getTime() < Date.now() && !CLOSED.includes(String(row.status));
      return (
        <span className={overdue ? "font-medium text-red-700" : undefined}>
          {deadline.toISOString().slice(0, 16).replace("T", " ") + " UTC"}
        </span>
      );
    },
  },
  { key: "created_at", label: "Received" },
];

export default async function InquiriesPage() {
  await requireUser();
  const { rows, error } = await safeQuery(
    "SELECT i.id, i.reference, b.company_name AS buyer, i.category, i.status, i.sla_deadline, i.created_at " +
      "FROM inquiries i LEFT JOIN buyers b ON b.id = i.buyer_id ORDER BY i.created_at DESC LIMIT 200",
  );

  return (
    <div className="space-y-6">
      <PageHeader title="Inquiries" description="Buyer requests and their 48-hour response deadline." />
      <DataTable columns={columns} rows={rows} error={error} empty="No inquiries yet." />
    </div>
  );
}
