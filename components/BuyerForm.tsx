import { BUYER_STATUSES, BUYER_STATUS_LABELS, BUYER_TYPES, dateOnly } from "@/lib/crm";

// Where a buyer stands in the cold email sequence, separate from the lifecycle status.
export const OUTREACH_STATUSES = [
  "Ready for Outreach",
  "Outreach - Email 1 Sent",
  "Outreach - Email 2 Sent",
  "Outreach - Email 3 Sent",
  "Outreach - Email 4 Sent",
  "Replied",
  "Do Not Contact",
];
export const DATE_PATTERN = /^\d{4}-\d{2}-\d{2}$/;

export type BuyerValues = {
  id?: string;
  company_name?: string | null;
  contact_name?: string | null;
  job_title?: string | null;
  email?: string | null;
  phone?: string | null;
  property_type?: string | null;
  atoll?: string | null;
  country?: string | null;
  status?: string | null;
  notes?: string | null;
  outreach_status?: string | null;
  last_contact_date?: Date | string | null;
};

export const BUYER_ERRORS: Record<string, string> = {
  company: "Company name is required.",
  email: "That email address does not look valid.",
  phone: "That phone number does not look valid.",
  status: "Choose a lifecycle status from the list.",
  outreach: "Choose an outreach status from the list.",
  contact_date: "Last contact date must be a valid date.",
  duplicate: "A buyer with this email already exists. Open that record instead of creating a second one.",
  save_failed: "The buyer could not be saved. Nothing was changed; please try again.",
};

const input = "w-full rounded-md border border-stone-300 bg-white px-2 py-1.5 text-sm";
const label = "mb-1 block text-xs font-semibold uppercase tracking-wide text-stone-500";

export function FormError({ code, messages }: { code: string; messages: Record<string, string> }) {
  if (!code) return null;
  return (
    <p role="alert" className="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800">
      {messages[code] ?? "Something went wrong."}
    </p>
  );
}

export function BuyerForm({ action, buyer, submitLabel }: { action: (formData: FormData) => Promise<void>; buyer: BuyerValues; submitLabel: string }) {
  const type = buyer.property_type ?? "";
  const types = type && !BUYER_TYPES.includes(type) ? [type, ...BUYER_TYPES] : BUYER_TYPES;
  const current = buyer.outreach_status ?? "";
  const outreach = current && !OUTREACH_STATUSES.includes(current) ? [current, ...OUTREACH_STATUSES] : OUTREACH_STATUSES;
  return (
    <form action={action} className="grid gap-4 sm:grid-cols-2">
      {buyer.id ? <input type="hidden" name="id" value={buyer.id} /> : null}
      <label className="text-sm">
        <span className={label}>Company *</span>
        <input name="company_name" required maxLength={200} defaultValue={buyer.company_name ?? ""} className={input} />
      </label>
      <label className="text-sm">
        <span className={label}>Buyer type</span>
        <select name="property_type" defaultValue={type} className={input}>
          <option value="">Not set</option>
          {types.map((t) => (
            <option key={t} value={t}>
              {t}
            </option>
          ))}
        </select>
      </label>
      <label className="text-sm">
        <span className={label}>Contact name</span>
        <input name="contact_name" maxLength={200} defaultValue={buyer.contact_name ?? ""} className={input} />
      </label>
      <label className="text-sm">
        <span className={label}>Job title</span>
        <input name="job_title" maxLength={120} defaultValue={buyer.job_title ?? ""} className={input} />
      </label>
      <label className="text-sm">
        <span className={label}>Email</span>
        <input type="email" name="email" maxLength={254} defaultValue={buyer.email ?? ""} className={input} />
      </label>
      <label className="text-sm">
        <span className={label}>Phone</span>
        <input type="tel" name="phone" maxLength={30} defaultValue={buyer.phone ?? ""} className={input} />
      </label>
      <label className="text-sm">
        <span className={label}>Atoll / island</span>
        <input name="atoll" maxLength={120} defaultValue={buyer.atoll ?? ""} className={input} />
      </label>
      <label className="text-sm">
        <span className={label}>Country</span>
        <input name="country" list="buyer-countries" required placeholder="Country" maxLength={80} defaultValue={buyer.country ?? ""} className={input} />
        <datalist id="buyer-countries">
          {["Saudi Arabia", "United Arab Emirates", "Kuwait", "Qatar", "Oman", "Bahrain", "Jordan", "Syria", "Libya", "Sudan", "Maldives"].map((c) => (
            <option key={c} value={c} />
          ))}
        </datalist>
      </label>
      <label className="text-sm">
        <span className={label}>Lifecycle status</span>
        <select name="status" defaultValue={buyer.status ?? "prospect"} className={input}>
          {BUYER_STATUSES.map((s) => (
            <option key={s} value={s}>
              {BUYER_STATUS_LABELS[s]}
            </option>
          ))}
        </select>
      </label>
      <label className="text-sm">
        <span className={label}>Outreach status</span>
        <select name="outreach_status" defaultValue={buyer.outreach_status ?? ""} className={input}>
          <option value="">Not started</option>
          {outreach.map((s) => (
            <option key={s} value={s}>
              {s}
            </option>
          ))}
        </select>
      </label>
      <label className="text-sm">
        <span className={label}>Last contact date</span>
        <input type="date" name="last_contact_date" defaultValue={dateOnly(buyer.last_contact_date)} className={input} />
      </label>
      <label className="text-sm sm:col-span-2">
        <span className={label}>Notes</span>
        <textarea name="notes" rows={3} maxLength={4000} defaultValue={buyer.notes ?? ""} className={input} />
      </label>
      <div className="sm:col-span-2">
        <button type="submit" className="rounded-md bg-nile-900 px-4 py-2 text-sm font-medium text-white hover:bg-nile-700">
          {submitLabel}
        </button>
      </div>
    </form>
  );
}
