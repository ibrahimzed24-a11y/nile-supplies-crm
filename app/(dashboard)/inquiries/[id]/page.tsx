import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { randomUUID } from "node:crypto";
import { requireUser } from "@/auth";
import { safeQuery } from "@/lib/db";
import { DbNotice } from "@/components/DataTable";
import { AttachmentTable, Card, Notice, UPLOAD_MESSAGES, UploadForm } from "@/components/Attachments";
import { QuoteForm } from "@/components/QuoteForm";
import { ATTACHMENT_COLUMNS, INQUIRY_DOCUMENT_TYPES, type AttachmentRow } from "@/lib/files";
import { detail, parseInquiryDetails } from "@/lib/inquiry-details";
import { formatMoney } from "@/lib/quote";
import { saveQuote } from "./actions";

export const metadata: Metadata = { title: "Inquiry" };

const CLOSED = ["won", "lost", "closed"];
const QUOTABLE = ["new", "awaiting_supplier_pricing", "quoting", "quoted"];
const STATUS_LABELS: Record<string, string> = {
  new: "New",
  awaiting_supplier_pricing: "Awaiting Supplier Pricing",
  quoting: "Quoting",
  quoted: "Quoted",
  won: "Won",
  lost: "Lost",
  closed: "Closed",
};

const QUOTE_MESSAGES: Record<string, string> = {
  invalid: "Check the quote: every item needs a description, a quantity above zero and a base price; freight and margin must be numbers.",
  status: "This inquiry can no longer be quoted.",
  storage: "File storage is not available right now, so the proforma invoice could not be saved. The status was not changed.",
  pdf: "The proforma invoice could not be generated. The status was not changed.",
  save_failed: "The quote could not be saved. The status was not changed; please try again.",
};

type InquiryRow = {
  id: string;
  reference: string | null;
  category: string | null;
  details: string | null;
  status: string;
  sla_deadline: Date;
  created_at: Date;
  buyer_id: string | null;
  company_name: string | null;
  contact_name: string | null;
  email: string | null;
  phone: string | null;
  property_type: string | null;
  atoll: string | null;
  country: string | null;
};

type RfqRow = { status: string; recipient: string | null; error: string | null; attempts: number; updated_at: Date };

// Labels the website wrote for the file names; the files themselves are listed under Attached files.
const FILE_LABELS = ["Attached files", "Attachments"];

type QuoteRow = {
  id: string;
  reference: string;
  total: string;
  freight: string;
  margin_percent: string;
  valid_until: Date | string;
  created_by: string | null;
  created_at: Date;
  attachment_id: string | null;
};

function utc(value: Date) {
  return value.toISOString().slice(0, 16).replace("T", " ") + " UTC";
}

function timeLeft(deadline: Date) {
  const ms = deadline.getTime() - Date.now();
  const hours = Math.floor(Math.abs(ms) / 3_600_000);
  const minutes = Math.floor((Math.abs(ms) % 3_600_000) / 60_000);
  const span = hours > 0 ? `${hours} h ${minutes} min` : `${minutes} min`;
  return ms >= 0 ? `${span} left` : `overdue by ${span}`;
}

function Field({ label, value }: { label: string; value: string | null | undefined }) {
  return (
    <div>
      <dt className="text-xs font-semibold uppercase tracking-wide text-stone-500">{label}</dt>
      <dd className="mt-0.5 text-sm text-stone-800">{value || "—"}</dd>
    </div>
  );
}

export default async function InquiryPage({
  params,
  searchParams,
}: {
  params: Promise<{ id: string }>;
  searchParams: Promise<Record<string, string | string[] | undefined>>;
}) {
  await requireUser();
  const { id } = await params;
  const sp = await searchParams;
  if (!/^\d{1,18}$/.test(id)) notFound();

  const { rows, error } = await safeQuery<InquiryRow>(
    "SELECT i.id, i.reference, i.category, i.details, i.status, i.sla_deadline, i.created_at, i.buyer_id, " +
      "b.company_name, b.contact_name, b.email, b.phone, b.property_type, b.atoll, b.country " +
      "FROM inquiries i LEFT JOIN buyers b ON b.id = i.buyer_id WHERE i.id = $1",
    [id],
  );
  if (error) return <DbNotice error={error} />;
  const inquiry = rows[0];
  if (!inquiry) notFound();

  const [attachments, quotes, rfq] = await Promise.all([
    safeQuery<AttachmentRow>(
      `SELECT ${ATTACHMENT_COLUMNS} FROM attachments WHERE entity_type = 'inquiry' AND entity_id = $1 ORDER BY created_at DESC`,
      [id],
    ),
    safeQuery<QuoteRow>(
      "SELECT id, reference, total, freight, margin_percent, valid_until, created_by, created_at, attachment_id " +
        "FROM quotes WHERE inquiry_id = $1 ORDER BY created_at DESC",
      [id],
    ),
    safeQuery<RfqRow>(
      "SELECT status, recipient, error, attempts, updated_at FROM email_dispatches " +
        "WHERE kind = 'supplier_rfq' AND entity_type = 'inquiry' AND entity_id = $1 ORDER BY updated_at DESC LIMIT 1",
      [id],
    ),
  ]);

  const parsed = parseInquiryDetails(inquiry.details);
  const shown = parsed.fields.filter(([k]) => !["Company", "Contact", ...FILE_LABELS].includes(k));
  // File names an older website version listed without storing the file.
  const storedNames = new Set(attachments.rows.map((a) => a.original_filename));
  const missingFiles = FILE_LABELS.map((label) => detail(parsed, label))
    .join(",")
    .split(",")
    .map((name) => name.trim())
    .filter((name) => name && name !== "—" && !storedNames.has(name));
  const rfqDispatch = rfq.rows[0];
  const closed = CLOSED.includes(inquiry.status);
  const overdue = !closed && inquiry.sla_deadline.getTime() < Date.now();
  const statusLabel = STATUS_LABELS[inquiry.status] ?? inquiry.status;
  const uploadError = typeof sp.upload_error === "string" ? sp.upload_error : "";
  const quoteError = typeof sp.quote_error === "string" ? sp.quote_error : "";

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-start justify-between gap-4">
        <div>
          <Link href="/inquiries" className="text-sm text-nile-700 hover:underline">
            ← All inquiries
          </Link>
          <h1 className="mt-1 font-serif text-2xl text-nile-900">{inquiry.reference ?? `Inquiry #${inquiry.id}`}</h1>
          <p className="mt-1 text-sm text-stone-600">
            {inquiry.category ?? "Uncategorised"} · received {utc(inquiry.created_at)}
          </p>
        </div>
        <span
          className={`rounded-full px-3 py-1 text-sm font-medium ${
            inquiry.status === "quoted" ? "bg-gold/20 text-nile-900" : closed ? "bg-stone-200 text-stone-700" : "bg-nile-100 text-nile-900"
          }`}
        >
          {statusLabel}
        </span>
      </div>

      {sp.uploaded ? <Notice tone="success">File uploaded.</Notice> : null}
      {uploadError ? <Notice tone="error">{UPLOAD_MESSAGES[uploadError] ?? "The upload failed."}</Notice> : null}
      {sp.quoted ? <Notice tone="success">Quote saved, proforma invoice generated and the inquiry marked Quoted.</Notice> : null}
      {quoteError ? <Notice tone="error">{QUOTE_MESSAGES[quoteError] ?? "The quote could not be saved."}</Notice> : null}

      <div className="grid gap-6 lg:grid-cols-3">
        <Card title="Buyer">
          <dl className="space-y-3">
            <Field label="Company" value={inquiry.company_name} />
            <Field label="Contact" value={inquiry.contact_name || parsed.contactName} />
            <Field label="Email" value={inquiry.email || parsed.contactEmail} />
            <Field label="Phone" value={inquiry.phone} />
            <Field label="Property" value={[inquiry.property_type, inquiry.atoll, inquiry.country].filter(Boolean).join(" · ")} />
          </dl>
        </Card>

        <Card title="SLA">
          <dl className="space-y-3">
            <Field label="Deadline" value={utc(inquiry.sla_deadline)} />
            <div>
              <dt className="text-xs font-semibold uppercase tracking-wide text-stone-500">Time</dt>
              <dd className={`mt-0.5 text-sm font-medium ${overdue ? "text-red-700" : "text-nile-900"}`}>
                {closed ? `Closed (${statusLabel})` : inquiry.status === "quoted" ? "Quoted" : timeLeft(inquiry.sla_deadline)}
              </dd>
            </div>
            <Field label="Status" value={statusLabel} />
          </dl>
        </Card>

        <Card title="Request details">
          <dl className="space-y-3">
            {shown.length ? shown.map(([k, v]) => <Field key={k} label={k} value={v} />) : <Field label="Details" value="" />}
          </dl>
        </Card>
      </div>

      <Card title="Items requested">
        {parsed.message ? (
          <p className="whitespace-pre-wrap text-sm leading-6 text-stone-800">{parsed.message}</p>
        ) : (
          <p className="text-sm text-stone-500">No items were written in this inquiry.</p>
        )}
      </Card>

      <Card title="Attached files" id="attachments">
        {attachments.error ? (
          <DbNotice error={attachments.error} />
        ) : (
          <AttachmentTable
            rows={attachments.rows}
            empty="No files stored for this inquiry yet. Files sent with website inquiries before this update were emailed only; upload them here to keep them with the inquiry."
          />
        )}
        {missingFiles.length ? (
          <p className="text-sm text-stone-600">
            Listed in the inquiry but not stored (sent before file storage was connected, so only in the team email):{" "}
            {missingFiles.join(", ")}
          </p>
        ) : null}
        <UploadForm entityType="inquiry" entityId={inquiry.id} uploadKey={randomUUID()} documentTypes={INQUIRY_DOCUMENT_TYPES} />
      </Card>

      <Card title="Supplier RFQ" id="rfq">
        {rfqDispatch ? (
          <p className="text-sm text-stone-700">
            {rfqDispatch.status === "sent"
              ? "Anonymous quote request emailed"
              : rfqDispatch.status === "failed"
                ? "Anonymous quote request failed"
                : "Anonymous quote request in progress"}{" "}
            ({rfqDispatch.recipient ?? "suppliers"}, {utc(rfqDispatch.updated_at)}
            {rfqDispatch.attempts > 1 ? `, attempt ${rfqDispatch.attempts}` : ""})
            {rfqDispatch.error ? `: ${rfqDispatch.error}` : "."}
          </p>
        ) : (
          <p className="text-sm text-stone-500">
            No quote request has been sent to suppliers for this inquiry. It is sent automatically when an inquiry arrives
            and active Egyptian suppliers in the AVL match its category exactly.
          </p>
        )}
      </Card>

      <Card title="Quotes" id="quote">
        {quotes.error ? (
          <DbNotice error={quotes.error} />
        ) : quotes.rows.length ? (
          <ul className="divide-y divide-stone-100 text-sm">
            {quotes.rows.map((q) => (
              <li key={q.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                <span>
                  <span className="font-medium text-nile-900">{q.reference}</span> · USD {formatMoney(Number(q.total))} · margin{" "}
                  {Number(q.margin_percent)}% · freight {formatMoney(Number(q.freight))} · valid until{" "}
                  {q.valid_until instanceof Date ? q.valid_until.toISOString().slice(0, 10) : String(q.valid_until)} ·{" "}
                  {q.created_by ?? "—"}
                </span>
                {q.attachment_id ? (
                  <a href={`/api/attachments/${q.attachment_id}`} className="text-nile-700 underline-offset-2 hover:underline">
                    Download proforma invoice (PDF)
                  </a>
                ) : null}
              </li>
            ))}
          </ul>
        ) : (
          <p className="text-sm text-stone-500">No quote has been sent for this inquiry yet.</p>
        )}

        {QUOTABLE.includes(inquiry.status) ? (
          <div className="border-t border-stone-200 pt-4">
            <h3 className="mb-3 text-sm font-semibold text-nile-900">
              {quotes.rows.length ? "Send a revised quote" : "Prepare the quote"}
            </h3>
            <QuoteForm action={saveQuote} inquiryId={inquiry.id} idempotencyKey={randomUUID()} />
          </div>
        ) : null}
      </Card>
    </div>
  );
}
