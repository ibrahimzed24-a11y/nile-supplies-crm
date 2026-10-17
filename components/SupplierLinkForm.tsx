"use client";

import { useActionState } from "react";

export type SupplierLinkState = { error: string | null; url: string | null; emailed: string | null };

type Supplier = { id: string; company_name: string; email: string | null };

// Admin form on the inquiry page: issues a single-use supplier quote link. The link is shown once,
// right after it is created, because only its hash is stored.
export function SupplierLinkForm({
  action,
  inquiryId,
  suppliers,
}: {
  action: (state: SupplierLinkState, formData: FormData) => Promise<SupplierLinkState>;
  inquiryId: string;
  suppliers: Supplier[];
}) {
  const [state, formAction, pending] = useActionState(action, { error: null, url: null, emailed: null });

  return (
    <form action={formAction} className="space-y-3">
      <input type="hidden" name="inquiry_id" value={inquiryId} />
      <div className="grid gap-3 sm:grid-cols-3">
        <label className="block text-sm sm:col-span-2">
          <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-stone-500">Supplier</span>
          <select name="supplier_id" required className="w-full rounded-md border border-stone-300 bg-white px-2 py-1.5 text-sm">
            {suppliers.map((s) => (
              <option key={s.id} value={s.id}>
                {s.company_name}
                {s.email ? ` · ${s.email}` : " · no email"}
              </option>
            ))}
          </select>
        </label>
        <label className="block text-sm">
          <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-stone-500">Link expires in (days)</span>
          <input name="expires_days" type="number" min={1} max={30} defaultValue={7} required className="w-full rounded-md border border-stone-300 bg-white px-2 py-1.5 text-sm" />
        </label>
      </div>
      <label className="flex items-center gap-2 text-sm text-stone-700">
        <input type="checkbox" name="send_email" value="yes" defaultChecked />
        Email the link to the supplier (buyer details are never included)
      </label>
      <button
        type="submit"
        disabled={pending}
        className="rounded-md bg-nile-900 px-4 py-2 text-sm font-medium text-white hover:bg-nile-700 disabled:opacity-60"
      >
        {pending ? "Creating…" : "Create supplier quote link"}
      </button>
      {state.error ? <p className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{state.error}</p> : null}
      {state.url ? (
        <div className="rounded-md bg-nile-100 px-3 py-2 text-sm text-nile-900">
          <p>
            Link created{state.emailed ? ` and emailed to ${state.emailed}` : ""}. It is shown only now; older unused links for
            this supplier were revoked.
          </p>
          <input readOnly value={state.url} onFocus={(e) => e.currentTarget.select()} className="mt-2 w-full rounded border border-stone-300 bg-white px-2 py-1 font-mono text-xs" />
        </div>
      ) : null}
    </form>
  );
}
