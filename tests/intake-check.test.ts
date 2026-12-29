import { describe, expect, it } from "vitest";
import { checkBuyerRequest, hasQuantity, readsAsSellerPitch } from "@/lib/intake-check";

// The exact submission that was relayed to 41 Egyptian suppliers on 29 Dec 2026 (WEB-00034): a
// spice trader's sales pitch typed into the buyer form, with no product requested and no quantity.
const WEB_00034 = `Phone / WhatsApp: +8618926532490

Noticed Nile Supplies Sourcing Desk brings dried fruits and pantry nuts to Spain accounts across wholesale distribution.

Our Garlic Powder and Cumin Powder lines benchmark cleanly on mesh grade, pouch size, and bulk sack weight. Specification sheets list exact unit weights and case counts.

On your Spain routes, would 5 kg kitchen bags or standard supermarket spice bottles fit better?

Blue Coral Halal Food | www.your-halal-food.com | sales@your-halal-food.com | WhatsApp: +86 18926532490`;

describe("checkBuyerRequest", () => {
  it("refuses the WEB-00034 seller pitch", () => {
    const result = checkBuyerRequest({ details: WEB_00034 });
    expect(result.ok).toBe(false);
    expect(result.errors[0]).toMatch(/offer to sell/i);
  });

  it("accepts a real English enquiry", () => {
    const result = checkBuyerRequest({
      details:
        "We need 5 MT of fresh strawberries, packed in 250 g punnets, FOB Alexandria, delivered to Shenzhen by 15 January. Please quote your best price per MT.",
    });
    expect(result.ok).toBe(true);
    expect(result.errors).toEqual([]);
  });

  it("accepts a real Arabic enquiry with Arabic-Indic digits", () => {
    const result = checkBuyerRequest({
      details: "نحتاج ٥ أطنان من نوى التمر المجدول المغسول، تعبئة ٢٥ كجم، تسليم ميناء فيزينجام. نرجو إرسال عرض سعر فوب للطن.",
    });
    expect(result.ok).toBe(true);
  });

  it("asks for a quantity when the request has none", () => {
    const result = checkBuyerRequest({
      details: "We are looking for Egyptian garlic powder for our retail chain in Spain. Please quote your best offer.",
    });
    expect(result.ok).toBe(false);
    expect(result.errors.join(" ")).toMatch(/quantity/i);
  });

  it("refuses a request that is too short to be a request", () => {
    expect(checkBuyerRequest({ details: "hi" }).ok).toBe(false);
  });

  it("refuses an outright supplier offer", () => {
    const result = checkBuyerRequest({
      details:
        "We are an Egyptian exporter and we can supply dried fruits to your customers. Our MOQ is 5 MT and our price list is attached. Please find attached our catalogue.",
    });
    expect(result.ok).toBe(false);
  });

  it("still accepts a buyer who writes about our company", () => {
    const result = checkBuyerRequest({
      details: "Our company needs 2 containers of frozen strawberries for Jeddah. Please send your best price FOB Alexandria.",
    });
    expect(result.ok).toBe(true);
  });

  it("uses the quantity field when the message leaves it out", () => {
    const result = checkBuyerRequest({
      details: "We need fresh strawberries for our retail chain in Spain. Please quote your best price.",
      quantity: "5 MT",
    });
    expect(result.ok).toBe(true);
  });
});

describe("hasQuantity", () => {
  it("reads metric, packing and container quantities", () => {
    expect(hasQuantity("5 MT of date pits")).toBe(true);
    expect(hasQuantity("200 cartons")).toBe(true);
    expect(hasQuantity("one 20 ft container")).toBe(true);
    expect(hasQuantity("٣ أطنان")).toBe(true);
    expect(hasQuantity("we need dates")).toBe(false);
  });
});

describe("readsAsSellerPitch", () => {
  it("flags an offer to sell and not a request to buy", () => {
    expect(readsAsSellerPitch(WEB_00034)).toBe(true);
    expect(readsAsSellerPitch("We need 5 MT of garlic powder. Please quote.")).toBe(false);
  });
});
