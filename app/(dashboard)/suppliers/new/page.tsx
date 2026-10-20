import type { Metadata } from "next";
import Link from "next/link";
import { requireUser } from "@/auth";
import { PageHeader } from "@/components/DataTable";
import { FormError } from "@/components/BuyerForm";
import { SUPPLIER_ERRORS, SupplierForm } from "@/components/SupplierForm";
import { param, type SearchParams } from "@/lib/crm";
import { saveSupplier } from "../actions";

export const metadata: Metadata = { title: "Add supplier" };

export default async function NewSupplierPage({ searchParams }: { searchParams: Promise<SearchParams> }) {
  await requireUser();
  const sp = await searchParams;
  return (
    <div className="space-y-6">
      <Link href="/suppliers" className="text-sm text-nile-700 hover:underline">
        ← Suppliers
      </Link>
      <PageHeader title="Add supplier" description="Record only what the supplier has confirmed. Certifications are added on the supplier page with their expiry dates." />
      <FormError code={param(sp, "error", 20)} messages={SUPPLIER_ERRORS} />
      <div className="rounded-xl border border-stone-200 bg-white p-5 shadow-sm">
        <SupplierForm action={saveSupplier} supplier={{ status: "onboarding", categories: [] }} submitLabel="Create supplier" />
      </div>
    </div>
  );
}
