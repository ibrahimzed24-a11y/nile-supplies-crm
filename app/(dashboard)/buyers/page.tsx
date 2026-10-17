import type { Metadata } from "next";
import { requireUser } from "@/auth";
import { safeQuery } from "@/lib/db";
import { DataTable, PageHeader, type Column } from "@/components/DataTable";

export const metadata: Metadata = { title: "Buyers" };

const columns: Column[] = [
  { key: "company_name", label: "Company" },
  { key: "contact_name", label: "Contact" },
  { key: "property_type", label: "Property" },
  { key: "atoll", label: "Atoll" },
  { key: "country", label: "Country" },
  { key: "status", label: "Status" },
];

export default async function BuyersPage() {
  await requireUser();
  const { rows, error } = await safeQuery(
    "SELECT id, company_name, contact_name, property_type, atoll, country, status FROM buyers ORDER BY company_name LIMIT 200",
  );

  return (
    <div className="space-y-6">
      <PageHeader title="Buyers" description="Resorts, hotels and wholesalers we source for." />
      <DataTable columns={columns} rows={rows} error={error} empty="No buyers yet." />
    </div>
  );
}
