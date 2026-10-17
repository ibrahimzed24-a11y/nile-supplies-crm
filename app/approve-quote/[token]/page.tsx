import type { Metadata } from "next";
import type { ReactNode } from "react";
import { query } from "@/lib/db";
import { formatMoney } from "@/lib/quote";
import { hashToken, isToken } from "@/lib/tokens";

export const metadata: Metadata = { title: "Approve quotation", robots: { index: false, follow: false }, referrer: "no-referrer" };
export const dynamic = "force-dynamic";

type QuoteRow = {
  kind: string;
  pi_reference: string | null;
  total: string;
  currency: string;
  lead_time: string | null;
  valid_until: string | null;
  approval_expires_at: Date | null;
  approved_at: Date | null;
  inquiry_reference: string | null;
  category: string | null;
  company_name: string | null;
};

const ERRORS: Record<string, string> = {
  confirm: "Tick the box to confirm that you approve the quotation.",
  file_missing: "Attach the SWIFT receipt for your deposit.",
  file_too_large: "The receipt is larger than 4 MB. Please upload a smaller PDF or image.",
  file_type: "Upload the receipt as a PDF, JPG or PNG file.",
  storage: "We could not store your receipt. Please try again in a minute.",
  server: "Something went wrong while saving your approval. Please try again in a minute.",
};

function Shell({ children }: { children: ReactNode }) {
  return (
    <main className="flex min-h-screen items-start justify-center px-4 py-12">
      <div className="w-full max-w-xl">
        <div className="mb-6 text-center">
          <p className="text-xs font-semibold uppercase tracking-[0.2em] text-gold">Quotation approval</p>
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

export default async function ApproveQuotePage({
  params,
  searchParams,
}: {
  params: Promise<{ token: string }>;
  searchParams: Promise<{ error?: string; approved?: string }>;
}) {
  const { token } = await params;
  const { error, approved } = await searchParams;
  const invalid = <Message title="Link not valid" text="This approval link is not valid. Please use the link in our quotation email." />;
  if (!isToken(token)) return invalid;

  const hash = hashToken(token);
  const rows = await query<QuoteRow>(
    "SELECT 'proforma' AS kind, sq.pi_reference, sq.total, 'USD' AS currency, sq.lead_time, sq.valid_until::text AS valid_until, sq.approval_expires_at, sq.approved_at, " +
      "i.reference AS inquiry_reference, i.category, b.company_name FROM supplier_quotes sq JOIN inquiries i ON i.id = sq.inquiry_id " +
      "LEFT JOIN buyers b ON b.id = i.buyer_id WHERE sq.approval_token_hash = $1 AND sq.pi_sent_at IS NOT NULL",
    [hash],
  );
  // Quotes built from a supplier's emailed reply (7% markup) use the same portal.
  const quote =
    rows[0] ??
    (
      await query<QuoteRow>(
        "SELECT 'quote' AS kind, q.reference AS pi_reference, q.total, q.currency, q.lead_time, q.valid_until::text AS valid_until, q.approval_expires_at, q.approved_at, " +
          "i.reference AS inquiry_reference, i.category, b.company_name FROM quotes q JOIN inquiries i ON i.id = q.inquiry_id " +
          "LEFT JOIN buyers b ON b.id = i.buyer_id WHERE q.approval_token_hash = $1 AND q.sent_at IS NOT NULL",
        [hash],
      )
    )[0];
  if (!quote) return invalid;
  const proforma = quote.kind === "proforma";
  const title = proforma ? `Proforma Invoice ${quote.pi_reference}` : `Price Quote ${quote.pi_reference}`;
  const amount = `${quote.currency} ${formatMoney(Number(quote.total))}`;
  if (quote.approved_at)
    return (
      <Message
        title={approved ? "Thank you, your order is confirmed" : "Quotation already approved"}
        text={
          proforma
            ? "We have received your approval and SWIFT receipt. Your order is now with our supplier; we will keep you updated by email."
            : "We have received your approval and SWIFT receipt. We are placing your order and will keep you updated by email."
        }
      />
    );
  if (!quote.approval_expires_at || new Date(quote.approval_expires_at).getTime() <= Date.now())
    return (
      <Message
        title="Quotation expired"
        text={`This quotation is no longer valid. Please contact contact@nilesupplies.com for an updated ${proforma ? "proforma invoice" : "quote"}.`}
      />
    );

  return (
    <Shell>
      <h2 className="font-serif text-xl text-nile-900">{title}</h2>
      <dl className="mt-4 grid grid-cols-2 gap-3 text-sm">
        <div>
          <dt className="font-medium text-stone-700">Inquiry</dt>
          <dd className="text-stone-900">{quote.inquiry_reference}</dd>
        </div>
        <div>
          <dt className="font-medium text-stone-700">For</dt>
          <dd className="text-stone-900">{quote.company_name ?? "-"}</dd>
        </div>
        <div>
          <dt className="font-medium text-stone-700">{proforma ? "Total (goods and freight)" : "Total (inclusive of all sourcing fees)"}</dt>
          <dd className="text-lg font-semibold text-nile-900">{amount}</dd>
        </div>
        <div>
          <dt className="font-medium text-stone-700">Lead time</dt>
          <dd className="text-stone-900">{quote.lead_time ?? "-"}</dd>
        </div>
        <div>
          <dt className="font-medium text-stone-700">Category</dt>
          <dd className="text-stone-900">{quote.category ?? "-"}</dd>
        </div>
        <div>
          <dt className="font-medium text-stone-700">Valid until</dt>
          <dd className="text-stone-900">{quote.valid_until ?? "-"}</dd>
        </div>
      </dl>
      <p className="mt-3 text-xs text-stone-500">The full {proforma ? "proforma invoice" : "quote"} is attached to our email.</p>

      <form method="post" action={`/approve-quote/${token}/submit`} encType="multipart/form-data" className="mt-6 space-y-4">
        {error && ERRORS[error] ? (
          <p role="alert" className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">
            {ERRORS[error]}
          </p>
        ) : null}
        <label className="block text-sm">
          <span className="font-medium text-stone-700">SWIFT receipt for the deposit (PDF, JPG or PNG, up to 4 MB)</span>
          <input name="receipt" type="file" required accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" className="mt-1 block w-full text-sm" />
        </label>
        <label className="flex items-start gap-2 text-sm">
          <input name="approve" type="checkbox" value="yes" required className="mt-1" />
          <span className="text-stone-700">
            I approve {title} for {amount} and confirm the deposit was sent.
          </span>
        </label>
        <button className="w-full rounded-md bg-nile-900 px-4 py-2 text-sm font-semibold text-white hover:bg-nile-700">
          {proforma ? "Approve quotation" : "Confirm Order"}
        </button>
        <p className="text-xs text-stone-500">This link can be used once.</p>
      </form>
    </Shell>
  );
}
