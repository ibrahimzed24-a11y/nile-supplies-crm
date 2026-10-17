import type { Metadata } from "next";
import type { ReactNode } from "react";
import { query } from "@/lib/db";
import { detail, parseInquiryDetails } from "@/lib/inquiry-details";
import { FREIGHT_PERCENT } from "@/lib/quote";
import { SUPPLIER_QUOTABLE, anonymousItems } from "@/lib/supplier-quote";
import { hashToken, isToken } from "@/lib/tokens";
import { submitSupplierQuote } from "./actions";

export const metadata: Metadata = { title: "Supplier quotation", robots: { index: false, follow: false }, referrer: "no-referrer" };
export const dynamic = "force-dynamic";
export const maxDuration = 60;

type LinkRow = {
  expires_at: Date;
  used_at: Date | null;
  revoked_at: Date | null;
  inquiry_reference: string | null;
  category: string | null;
  status: string;
  details: string | null;
  company_name: string | null;
  contact_name: string | null;
  buyer_email: string | null;
  atoll: string | null;
  supplier_company: string | null;
  quoted: boolean;
};

const ERRORS: Record<string, string> = {
  base_price: "Enter the base price as a positive amount in USD, for example 12500 or 12500.50.",
  lead_time: "Enter the lead time, for example 21 days from deposit.",
  validity: "Enter how many days the price is valid, from 1 to 90.",
  server: "We could not save your quote. Please try again in a minute.",
};

function Shell({ children }: { children: ReactNode }) {
  return (
    <main className="flex min-h-screen items-start justify-center px-4 py-12">
      <div className="w-full max-w-xl">
        <div className="mb-6 text-center">
          <p className="text-xs font-semibold uppercase tracking-[0.2em] text-gold">Request for quotation</p>
          <h1 className="mt-2 font-serif text-3xl text-nile-900">Nile Supplies</h1>
        </div>
        <div className="rounded-xl border border-stone-200 bg-white p-6 shadow-sm">{children}</div>
      </div>
    </main>
  );
}

function Message({ title, text }: { title: string; text: string }) {
  return (
    <Shell>
      <h2 className="font-serif text-xl text-nile-900">{title}</h2>
      <p className="mt-2 text-sm text-stone-600">{text}</p>
    </Shell>
  );
}

export default async function SupplierQuotePage({
  params,
  searchParams,
}: {
  params: Promise<{ token: string }>;
  searchParams: Promise<{ error?: string; submitted?: string }>;
}) {
  const { token } = await params;
  const { error, submitted } = await searchParams;
  if (!isToken(token)) return <Message title="Link not valid" text="This quotation link is not valid. Please use the link from our email." />;

  const rows = await query<LinkRow>(
    "SELECT l.expires_at, l.used_at, l.revoked_at, i.reference AS inquiry_reference, i.category, i.status, i.details, " +
      "b.company_name, b.contact_name, b.email AS buyer_email, b.atoll, s.company_name AS supplier_company, " +
      "EXISTS (SELECT 1 FROM supplier_quotes sq WHERE sq.inquiry_id = l.inquiry_id) AS quoted " +
      "FROM supplier_quote_links l JOIN inquiries i ON i.id = l.inquiry_id JOIN suppliers s ON s.id = l.supplier_id " +
      "LEFT JOIN buyers b ON b.id = i.buyer_id WHERE l.token_hash = $1",
    [hashToken(token)],
  );
  const link = rows[0];
  if (!link) return <Message title="Link not valid" text="This quotation link is not valid. Please use the link from our email." />;
  if (link.used_at)
    return (
      <Message
        title={submitted ? "Thank you, your quote was received" : "Quote already submitted"}
        text="Your price has been saved and this link can no longer be used. We will send you a purchase order if the buyer confirms."
      />
    );
  if (link.revoked_at || new Date(link.expires_at).getTime() <= Date.now())
    return <Message title="Link expired" text="This quotation link has expired. Please contact contact@nilesupplies.com for a new one." />;
  if (link.quoted || !SUPPLIER_QUOTABLE.includes(link.status))
    return <Message title="Request closed" text="This request for quotation is closed. Thank you for your time." />;

  const parsed = parseInquiryDetails(link.details);
  const items = anonymousItems(link);
  const requiredBy = detail(parsed, "Required by");
  const reference = link.inquiry_reference ?? "RFQ";

  return (
    <Shell>
      <h2 className="font-serif text-xl text-nile-900">Quotation for {reference}</h2>
      <p className="mt-1 text-sm text-stone-600">
        For {link.supplier_company ?? "your company"}. This link can be used once and expires on{" "}
        {new Date(link.expires_at).toISOString().slice(0, 10)}.
      </p>

      <dl className="mt-5 space-y-3 text-sm">
        {link.category ? (
          <div>
            <dt className="font-medium text-stone-700">Category</dt>
            <dd className="text-stone-900">{link.category}</dd>
          </div>
        ) : null}
        {requiredBy ? (
          <div>
            <dt className="font-medium text-stone-700">Required by</dt>
            <dd className="text-stone-900">{requiredBy}</dd>
          </div>
        ) : null}
        <div>
          <dt className="font-medium text-stone-700">Requested items</dt>
          <dd className="mt-1 whitespace-pre-wrap rounded-md bg-stone-50 p-3 text-stone-900">{items || "See the list in our email."}</dd>
        </div>
      </dl>

      <form action={submitSupplierQuote} className="mt-6 space-y-4">
        {error && ERRORS[error] ? (
          <p role="alert" className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">
            {ERRORS[error]}
          </p>
        ) : null}
        <input type="hidden" name="token" value={token} />
        <label className="block text-sm">
          <span className="font-medium text-stone-700">Base Price (USD, total for all items, ex-works)</span>
          <input
            name="base_price"
            inputMode="decimal"
            required
            pattern="[0-9][0-9,]*(\.[0-9]{1,2})?"
            placeholder="12500.00"
            className="mt-1 block w-full rounded-md border border-stone-300 px-3 py-2 outline-none focus:border-nile-700 focus:ring-2 focus:ring-nile-100"
          />
        </label>
        <label className="block text-sm">
          <span className="font-medium text-stone-700">Lead Time</span>
          <input
            name="lead_time"
            required
            minLength={2}
            maxLength={200}
            placeholder="21 days from deposit"
            className="mt-1 block w-full rounded-md border border-stone-300 px-3 py-2 outline-none focus:border-nile-700 focus:ring-2 focus:ring-nile-100"
          />
        </label>
        <label className="block text-sm">
          <span className="font-medium text-stone-700">Validity (days)</span>
          <input
            name="validity_days"
            type="number"
            required
            min={1}
            max={90}
            defaultValue={14}
            className="mt-1 block w-full rounded-md border border-stone-300 px-3 py-2 outline-none focus:border-nile-700 focus:ring-2 focus:ring-nile-100"
          />
        </label>
        <p className="text-xs text-stone-500">
          Quote your own price only; sea freight ({FREIGHT_PERCENT}% allowance) is arranged by Nile Supplies. You can submit once.
        </p>
        <button className="w-full rounded-md bg-nile-900 px-4 py-2 text-sm font-semibold text-white hover:bg-nile-700">
          Submit quote
        </button>
      </form>
    </Shell>
  );
}
