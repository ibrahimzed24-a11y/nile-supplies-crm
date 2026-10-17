"use client";

import { useMemo, useState } from "react";
import { useFormStatus } from "react-dom";
import { calculateQuote, formatMoney, parseAmount } from "@/lib/quote";

type Line = { description: string; quantity: string; unit: string; price: string };

const EMPTY_LINE: Line = { description: "", quantity: "", unit: "", price: "" };
const input = "w-full rounded-md border border-stone-300 bg-white px-2 py-1.5 text-sm focus:border-nile-700 focus:outline-none";
const labelText = "mb-1 block text-xs font-semibold uppercase tracking-wide text-stone-500";

function SubmitButton() {
  const { pending } = useFormStatus();
  return (
    <button
      type="submit"
      disabled={pending}
      className="rounded-md bg-nile-900 px-4 py-2 text-sm font-medium text-white hover:bg-nile-700 disabled:opacity-60"
    >
      {pending ? "Saving quote…" : "Save quote and generate proforma invoice"}
    </button>
  );
}

export function QuoteForm({
  action,
  inquiryId,
  idempotencyKey,
}: {
  action: (formData: FormData) => Promise<void>;
  inquiryId: string;
  idempotencyKey: string;
}) {
  const [lines, setLines] = useState<Line[]>([{ ...EMPTY_LINE }]);
  const [freight, setFreight] = useState("");
  const [margin, setMargin] = useState("");

  // Live preview only; the server recalculates every amount before saving.
  const preview = useMemo(() => {
    const valid = lines
      .map((l) => ({
        description: l.description,
        quantity: parseAmount(l.quantity) ?? 0,
        unit: l.unit,
        basePrice: parseAmount(l.price) ?? 0,
      }))
      .filter((l) => l.quantity > 0);
    return calculateQuote(valid, parseAmount(freight) ?? 0, parseAmount(margin) ?? 0);
  }, [lines, freight, margin]);

  const update = (index: number, key: keyof Line, value: string) =>
    setLines((prev) => prev.map((line, i) => (i === index ? { ...line, [key]: value } : line)));

  return (
    <form action={action} className="space-y-4">
      <input type="hidden" name="inquiry_id" value={inquiryId} />
      <input type="hidden" name="idempotency_key" value={idempotencyKey} />

      <div className="overflow-x-auto">
        <table className="min-w-full text-sm">
          <thead>
            <tr className="text-left">
              <th className={labelText + " pr-2"}>Item</th>
              <th className={labelText + " w-28 pr-2"}>Quantity</th>
              <th className={labelText + " w-24 pr-2"}>Unit</th>
              <th className={labelText + " w-36 pr-2"}>Base price / unit (USD)</th>
              <th className="w-10" />
            </tr>
          </thead>
          <tbody>
            {lines.map((line, i) => (
              <tr key={i}>
                <td className="py-1 pr-2">
                  <input name="line_description" value={line.description} onChange={(e) => update(i, "description", e.target.value)} required maxLength={200} className={input} placeholder="e.g. Fresh oranges, Valencia, 15 kg carton" />
                </td>
                <td className="py-1 pr-2">
                  <input name="line_quantity" value={line.quantity} onChange={(e) => update(i, "quantity", e.target.value)} required inputMode="decimal" className={input} />
                </td>
                <td className="py-1 pr-2">
                  <input name="line_unit" value={line.unit} onChange={(e) => update(i, "unit", e.target.value)} maxLength={20} className={input} placeholder="carton" />
                </td>
                <td className="py-1 pr-2">
                  <input name="line_price" value={line.price} onChange={(e) => update(i, "price", e.target.value)} required inputMode="decimal" className={input} placeholder="EXW / FOB" />
                </td>
                <td className="py-1">
                  {lines.length > 1 ? (
                    <button type="button" onClick={() => setLines((prev) => prev.filter((_, j) => j !== i))} className="rounded px-2 py-1 text-stone-500 hover:bg-stone-100" aria-label="Remove item">
                      ×
                    </button>
                  ) : null}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
        <button type="button" onClick={() => setLines((prev) => (prev.length < 40 ? [...prev, { ...EMPTY_LINE }] : prev))} className="mt-2 rounded-md border border-stone-300 px-3 py-1.5 text-sm text-stone-700 hover:bg-stone-50">
          Add item
        </button>
      </div>

      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <label>
          <span className={labelText}>Freight (USD)</span>
          <input name="freight" value={freight} onChange={(e) => setFreight(e.target.value)} required inputMode="decimal" className={input} />
        </label>
        <label>
          <span className={labelText}>Margin (%)</span>
          <input name="margin_percent" value={margin} onChange={(e) => setMargin(e.target.value)} required inputMode="decimal" className={input} />
        </label>
        <label>
          <span className={labelText}>Valid for (days)</span>
          <input name="validity_days" type="number" min={1} max={90} required className={input} placeholder="e.g. 14" />
        </label>
        <label>
          <span className={labelText}>Lead time</span>
          <input name="lead_time" maxLength={120} className={input} placeholder="e.g. 3 weeks from PO" />
        </label>
      </div>
      <label className="block">
        <span className={labelText}>Notes on the proforma (optional)</span>
        <textarea name="notes" rows={3} maxLength={1000} className={input} />
      </label>

      <dl className="grid gap-x-6 gap-y-1 rounded-lg bg-sand p-4 text-sm sm:grid-cols-2">
        <dt className="text-stone-600">Base cost (EXW/FOB)</dt>
        <dd className="text-right font-medium">{formatMoney(preview.baseSubtotal)}</dd>
        <dt className="text-stone-600">Margin</dt>
        <dd className="text-right font-medium">{formatMoney(preview.marginAmount)}</dd>
        <dt className="text-stone-600">Goods price to buyer</dt>
        <dd className="text-right font-medium">{formatMoney(preview.goodsTotal)}</dd>
        <dt className="text-stone-600">Freight</dt>
        <dd className="text-right font-medium">{formatMoney(preview.freight)}</dd>
        <dt className="font-semibold text-nile-900">Total (USD)</dt>
        <dd className="text-right font-serif text-xl text-nile-900">{formatMoney(preview.total)}</dd>
      </dl>

      <SubmitButton />
    </form>
  );
}
