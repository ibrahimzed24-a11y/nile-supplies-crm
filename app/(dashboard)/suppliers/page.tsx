import type { Metadata } from "next";
import { requireUser } from "@/auth";
import { safeQuery } from "@/lib/db";
import { DataTable, PageHeader, type Column } from "@/components/DataTable";

export const metadata: Metadata = { title: "Suppliers" };

const columns: Column[] = [
  { key: "company_name", label: "Company" },
  { key: "contact_name", label: "Contact" },
  { key: "category", label: "Category" },
  { key: "governorate", label: "Governorate" },
  { key: "certifications", label: "Certifications" },
  { key: "status", label: "Status" },
];

export default async function SuppliersPage() {
  await requireUser();
  const { rows, error } = await safeQuery(
    "SELECT id, company_name, contact_name, category, governorate, certifications, status FROM suppliers ORDER BY company_name LIMIT 200",
  );

  return (
    <div className="space-y-6">
      <PageHeader title="Suppliers" description="Egyptian growers, packers and exporters in the network." />
      <DataTable columns={columns} rows={rows} error={error} empty="No suppliers yet." />
    </div>
  );
}
