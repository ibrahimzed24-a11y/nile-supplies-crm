import type { Metadata } from "next";
import Link from "next/link";
import { requireUser } from "@/auth";
import { PageHeader } from "@/components/DataTable";
import { BUYER_ERRORS, BuyerForm, FormError } from "@/components/BuyerForm";
import { param, type SearchParams } from "@/lib/crm";
import { saveBuyer } from "../actions";

export const metadata: Metadata = { title: "Add buyer" };

export default async function NewBuyerPage({ searchParams }: { searchParams: Promise<SearchParams> }) {
  await requireUser();
  const sp = await searchParams;
  return (
    <div className="space-y-6">
      <Link href="/buyers" className="text-sm text-nile-700 hover:underline">
        ← Buyers
      </Link>
      <PageHeader title="Add buyer" description="One record per contact. Use the same company name for colleagues at the same resort." />
      <FormError code={param(sp, "error", 20)} messages={BUYER_ERRORS} />
      <div className="rounded-xl border border-stone-200 bg-white p-5 shadow-sm">
        <BuyerForm action={saveBuyer} buyer={{ status: "prospect", country: "Maldives" }} submitLabel="Create buyer" />
      </div>
    </div>
  );
}
