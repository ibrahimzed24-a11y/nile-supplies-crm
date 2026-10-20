import { PRODUCT_CATEGORIES, SUPPLIER_STATUSES, SUPPLIER_STATUS_LABELS } from "@/lib/crm";

export type SupplierValues = {
  id?: string;
  company_name?: string | null;
  contact_name?: string | null;
  email?: string | null;
  phone?: string | null;
  categories?: string[] | null;
  governorate?: string | null;
  status?: string | null;
  capacity?: string | null;
  lead_time_min_days?: number | null;
  lead_time_max_days?: number | null;
  notes?: string | null;
};

export const SUPPLIER_ERRORS: Record<string, string> = {
  company: "Company name is required.",
  category: "Choose at least one product category.",
  email: "That email address does not look valid.",
  phone: "That phone number does not look valid.",
  status: "Choose a status from the list.",
  lead_time: "Lead times must be whole days between 0 and 365, and the minimum cannot exceed the maximum.",
  duplicate: "A supplier with this email already exists.",
  save_failed: "The supplier could not be saved. Nothing was changed; please try again.",
  cert_name: "Certification name is required.",
  cert_dates: "Enter a valid expiry date; the issue date, if given, must be on or before it.",
  cert_failed: "The certification could not be saved. Please try again.",
};

const input = "w-full rounded-md border border-stone-300 bg-white px-2 py-1.5 text-sm";
const label = "mb-1 block text-xs font-semibold uppercase tracking-wide text-stone-500";

export function SupplierForm({ action, supplier, submitLabel }: { action: (formData: FormData) => Promise<void>; supplier: SupplierValues; submitLabel: string }) {
  const chosen = supplier.categories ?? [];
  const categories = [...PRODUCT_CATEGORIES, ...chosen.filter((c) => !PRODUCT_CATEGORIES.includes(c))];
  return (
    <form action={action} className="grid gap-4 sm:grid-cols-2">
      {supplier.id ? <input type="hidden" name="id" value={supplier.id} /> : null}
      <label className="text-sm">
        <span className={label}>Company *</span>
        <input name="company_name" required maxLength={200} defaultValue={supplier.company_name ?? ""} className={input} />
      </label>
      <label className="text-sm">
        <span className={label}>Status</span>
        <select name="status" defaultValue={supplier.status ?? "onboarding"} className={input}>
          {SUPPLIER_STATUSES.map((s) => (
            <option key={s} value={s}>
              {SUPPLIER_STATUS_LABELS[s]}
            </option>
          ))}
        </select>
      </label>
      <fieldset className="text-sm sm:col-span-2">
        <legend className={label}>Product categories *</legend>
        <div className="flex flex-wrap gap-4">
          {categories.map((c) => (
            <label key={c} className="flex items-center gap-2">
              <input type="checkbox" name="categories" value={c} defaultChecked={chosen.includes(c)} />
              {c}
            </label>
          ))}
        </div>
      </fieldset>
      <label className="text-sm">
        <span className={label}>Contact name</span>
        <input name="contact_name" maxLength={200} defaultValue={supplier.contact_name ?? ""} className={input} />
      </label>
      <label className="text-sm">
        <span className={label}>Governorate</span>
        <input name="governorate" maxLength={80} defaultValue={supplier.governorate ?? ""} className={input} />
      </label>
      <label className="text-sm">
        <span className={label}>Email</span>
        <input type="email" name="email" maxLength={254} defaultValue={supplier.email ?? ""} className={input} />
      </label>
      <label className="text-sm">
        <span className={label}>Phone</span>
        <input type="tel" name="phone" maxLength={30} defaultValue={supplier.phone ?? ""} className={input} />
      </label>
      <label className="text-sm sm:col-span-2">
        <span className={label}>Capacity (as stated by the supplier)</span>
        <input name="capacity" maxLength={300} placeholder="e.g. 2 x 40ft reefer containers per month" defaultValue={supplier.capacity ?? ""} className={input} />
      </label>
      <label className="text-sm">
        <span className={label}>Lead time, minimum (days)</span>
        <input type="number" name="lead_time_min_days" min={0} max={365} defaultValue={supplier.lead_time_min_days ?? ""} className={input} />
      </label>
      <label className="text-sm">
        <span className={label}>Lead time, maximum (days)</span>
        <input type="number" name="lead_time_max_days" min={0} max={365} defaultValue={supplier.lead_time_max_days ?? ""} className={input} />
      </label>
      <label className="text-sm sm:col-span-2">
        <span className={label}>Notes</span>
        <textarea name="notes" rows={3} maxLength={4000} defaultValue={supplier.notes ?? ""} className={input} />
      </label>
      <div className="sm:col-span-2">
        <button type="submit" className="rounded-md bg-nile-900 px-4 py-2 text-sm font-medium text-white hover:bg-nile-700">
          {submitLabel}
        </button>
      </div>
    </form>
  );
}
