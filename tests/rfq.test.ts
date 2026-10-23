import { describe, expect, it } from "vitest";
import { arCategory, enCategory, groupSuppliers, parseRfqItems, redactBuyer } from "@/lib/rfq";

describe("parseRfqItems", () => {
  it("parses item lines whose bracket holds a known category", () => {
    const { items, notes } = parseRfqItems(
      "- Tomatoes (Fresh Produce): 5 Metric Tons (MT) | Note: ASAP delivery\n- Mangoes (Fresh Produce): 2 Cartons",
    );
    expect(items).toEqual([
      { name: "Tomatoes", category: "Fresh Produce", quantity: "5 Metric Tons (MT)" },
      { name: "Mangoes", category: "Fresh Produce", quantity: "2 Cartons" },
    ]);
    expect(notes).toEqual(["Tomatoes: ASAP delivery"]);
  });

  it("drops contact lines and keeps other lines as buyer notes", () => {
    const { notes } = parseRfqItems("Phone: +20 120 345 5111\nPlease deliver cold.\nemail: buyer@example.test");
    expect(notes).toEqual(["Please deliver cold."]);
  });

  it("treats a line with an unknown category as a note", () => {
    const { items, notes } = parseRfqItems("- Widgets (Space Toys): 5 kg");
    expect(items).toEqual([]);
    expect(notes).toEqual(["- Widgets (Space Toys): 5 kg"]);
  });

  it("ignores headings and blank lines", () => {
    const { notes, items } = parseRfqItems("Procurement Pocket Items:\n\nNotes:\n- Onions (Dry Goods): 10 kg");
    expect(items).toHaveLength(1);
    expect(notes).toEqual([]);
  });
});

describe("redactBuyer", () => {
  it("removes emails, links and phone numbers", () => {
    const out = redactBuyer("Contact buyer@resort.test or https://resort.test/x or +20 120 345 5111", []);
    expect(out).not.toContain("buyer@resort.test");
    expect(out).not.toContain("resort.test/x");
    expect(out).not.toContain("+20 120 345 5111");
    expect(out).toContain("[removed]");
  });
  it("removes the given identifiers wherever they appear", () => {
    const out = redactBuyer("For Sunshine Resort only, invoice to Sunshine Resort", ["Sunshine Resort"]);
    expect(out).not.toContain("Sunshine Resort");
  });
  it("leaves ordinary request text intact", () => {
    expect(redactBuyer("We need 5 tons of oranges", [])).toBe("We need 5 tons of oranges");
  });
});

describe("groupSuppliers", () => {
  const rows = [
    { email: "a@farm.test", company_name: "Farm A", category: "Fresh Produce" },
    { email: "b@farm.test", company_name: "Farm B", category: "Fresh Produce, Dry Goods" },
    { email: "c@farm.test", company_name: "Farm C", category: "Beverages" },
  ];
  const items = [
    { name: "Tomatoes", category: "Fresh Produce", quantity: "5 kg" },
    { name: "Rice", category: "Dry Goods", quantity: "2 kg" },
  ];

  it("splits suppliers into groups by the categories they cover", () => {
    const groups = groupSuppliers(rows, ["fresh produce", "dry goods"], items);
    // A covers only Fresh Produce; B covers both, so they get different emails.
    expect(groups).toHaveLength(2);
    expect(groups[0].categories).toEqual(["fresh produce"]);
    expect(groups[0].suppliers.map((s) => s.email)).toEqual(["a@farm.test"]);
    expect(groups[0].items.map((i) => i.name)).toEqual(["Tomatoes"]);
    expect(groups[1].categories).toEqual(["dry goods", "fresh produce"]);
    expect(groups[1].suppliers.map((s) => s.email)).toEqual(["b@farm.test"]);
    expect(groups[1].items.map((i) => i.name).sort()).toEqual(["Rice", "Tomatoes"]);
  });

  it("skips suppliers covering none of the inquiry categories", () => {
    const groups = groupSuppliers(rows, ["fresh produce"], items);
    expect(groups).toHaveLength(1);
    expect(groups[0].suppliers.map((s) => s.email)).toEqual(["a@farm.test", "b@farm.test"]);
    expect(groups[0].items.map((i) => i.name)).toEqual(["Tomatoes"]);
  });
});

describe("category translation", () => {
  it("translates known categories both ways and passes others through", () => {
    expect(arCategory("Fresh Produce")).toBe("الخضروات والفواكه الطازجة");
    expect(enCategory("fresh produce")).toBe("Fresh Produce");
    expect(enCategory("Unknown Category")).toBe("Unknown Category");
  });
});
