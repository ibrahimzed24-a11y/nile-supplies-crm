// Quote arithmetic, shared by the quote form (live preview) and the server action.
// Amounts are handled in cents so totals never drift.

export type QuoteLineInput = { description: string; quantity: number; unit: string; basePrice: number };
export type QuoteLine = QuoteLineInput & { unitPrice: number; amount: number; baseAmount: number };
export type QuoteTotals = {
  lines: QuoteLine[];
  baseSubtotal: number;
  marginPercent: number;
  marginAmount: number;
  goodsTotal: number;
  freight: number;
  total: number;
};

const toCents = (n: number) => Math.round(n * 100);

// The margin is built into each buyer-facing unit price; freight is added once at the end.
export function calculateQuote(lines: QuoteLineInput[], freight: number, marginPercent: number): QuoteTotals {
  const factor = 1 + marginPercent / 100;
  let baseCents = 0;
  let goodsCents = 0;
  const priced = lines.map((line) => {
    const unitCents = Math.round(toCents(line.basePrice) * factor);
    const amountCents = Math.round(unitCents * line.quantity);
    const baseAmountCents = Math.round(toCents(line.basePrice) * line.quantity);
    baseCents += baseAmountCents;
    goodsCents += amountCents;
    return { ...line, unitPrice: unitCents / 100, amount: amountCents / 100, baseAmount: baseAmountCents / 100 };
  });
  const freightCents = toCents(freight);
  return {
    lines: priced,
    baseSubtotal: baseCents / 100,
    marginPercent,
    marginAmount: (goodsCents - baseCents) / 100,
    goodsTotal: goodsCents / 100,
    freight: freightCents / 100,
    total: (goodsCents + freightCents) / 100,
  };
}

// Plain non-negative decimal such as "1250" or "3.75"; returns null for anything else.
export function parseAmount(value: string | null | undefined): number | null {
  const v = (value ?? "").trim().replace(/,/g, "");
  if (!/^\d+(\.\d{1,4})?$/.test(v)) return null;
  return Number(v);
}

export function formatMoney(n: number) {
  return n.toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

export function formatQuantity(n: number) {
  return n.toLocaleString("en-US", { maximumFractionDigits: 4 });
}
