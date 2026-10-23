import { describe, expect, it } from "vitest";
import {
  FREIGHT_PERCENT,
  MARKUP_PERCENT,
  calculateQuote,
  calculateSupplierPricing,
  formatMoney,
  formatQuantity,
  parseAmount,
} from "@/lib/quote";

describe("calculateSupplierPricing (freight 10%, markup 15% on base + freight)", () => {
  it("prices a round base exactly", () => {
    const p = calculateSupplierPricing(1000);
    expect(p.basePrice).toBe(1000);
    expect(p.freight).toBe(100); // 10% of 1000
    expect(p.subtotal).toBe(1100);
    expect(p.markupAmount).toBe(165); // 15% of 1100
    expect(p.total).toBe(1265);
    expect(p.buyerGoods).toBe(1150); // 1000 × 1.15, goods line on the proforma
    expect(p.buyerFreight).toBe(115); // 100 × 1.15, freight line on the proforma
    // The buyer total is exactly base + freight + markup: goods + freight always reconcile.
    expect(p.buyerGoods + p.buyerFreight).toBe(p.total);
    expect(FREIGHT_PERCENT).toBe(10);
    expect(MARKUP_PERCENT).toBe(15);
  });

  it("rounds each step in cents, never drifting more than a cent", () => {
    const p = calculateSupplierPricing(999.99);
    expect(p.freight).toBe(100); // round(9999.9 cents) = 10000 cents
    expect(p.subtotal).toBe(1099.99);
    expect(p.markupAmount).toBe(165); // round(16499.85 cents) = 16500 cents
    expect(p.total).toBe(1264.99);
    expect(p.buyerGoods + p.buyerFreight).toBe(p.total);
  });

  it("keeps small prices positive", () => {
    const p = calculateSupplierPricing(0.01);
    expect(p.total).toBeGreaterThan(0);
    expect(p.buyerGoods + p.buyerFreight).toBe(p.total);
  });
});

describe("calculateQuote (margin per unit, freight once at the end)", () => {
  it("applies the margin to each line and adds freight once", () => {
    const q = calculateQuote([{ description: "Tomatoes", quantity: 5, unit: "kg", basePrice: 10 }], 20, 15);
    expect(q.lines[0].unitPrice).toBe(11.5); // 10 × 1.15
    expect(q.lines[0].amount).toBe(57.5); // 11.5 × 5
    expect(q.lines[0].baseAmount).toBe(50);
    expect(q.baseSubtotal).toBe(50);
    expect(q.marginAmount).toBe(7.5);
    expect(q.goodsTotal).toBe(57.5);
    expect(q.freight).toBe(20);
    expect(q.total).toBe(77.5);
  });

  it("sums multiple lines without floating-point drift", () => {
    const q = calculateQuote(
      [
        { description: "A", quantity: 3, unit: "kg", basePrice: 0.1 },
        { description: "B", quantity: 7, unit: "kg", basePrice: 2.33 },
      ],
      0,
      0,
    );
    expect(q.baseSubtotal).toBe(16.61); // 0.30 + 16.31
    expect(q.total).toBe(16.61);
  });
});

describe("parseAmount", () => {
  it("accepts plain decimals and thousands separators", () => {
    expect(parseAmount("1250")).toBe(1250);
    expect(parseAmount("3.75")).toBe(3.75);
    expect(parseAmount("1,250.50")).toBe(1250.5);
    expect(parseAmount(" 42 ")).toBe(42);
  });
  it("rejects everything else", () => {
    expect(parseAmount("")).toBeNull();
    expect(parseAmount(null)).toBeNull();
    expect(parseAmount(undefined)).toBeNull();
    expect(parseAmount("-5")).toBeNull();
    expect(parseAmount("1.23456")).toBeNull(); // more than 4 decimals
    expect(parseAmount("12abc")).toBeNull();
    expect(parseAmount("$5")).toBeNull();
  });
});

describe("formatting", () => {
  it("formats money with two decimals and grouping", () => {
    expect(formatMoney(1234.5)).toBe("1,234.50");
    expect(formatMoney(0)).toBe("0.00");
  });
  it("formats quantities with up to four decimals", () => {
    expect(formatQuantity(1500)).toBe("1,500");
    expect(formatQuantity(2.34567)).toBe("2.3457");
  });
});
