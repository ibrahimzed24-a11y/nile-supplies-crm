import { describe, expect, it } from "vitest";
import { isAllowedEmail, normalizeEmail } from "@/lib/access";

describe("normalizeEmail", () => {
  it("trims and lowercases strings", () => {
    expect(normalizeEmail("  Person@NileSupplies.COM ")).toBe("person@nilesupplies.com");
  });
  it("returns empty string for non-strings", () => {
    expect(normalizeEmail(undefined)).toBe("");
    expect(normalizeEmail(42)).toBe("");
    expect(normalizeEmail(null)).toBe("");
  });
});

describe("isAllowedEmail (exact @nilesupplies.com only)", () => {
  it("accepts addresses on the exact domain", () => {
    expect(isAllowedEmail("person@nilesupplies.com")).toBe(true);
    expect(isAllowedEmail("Person@NileSupplies.com")).toBe(true);
    expect(isAllowedEmail("  person@nilesupplies.com  ")).toBe(true);
    expect(isAllowedEmail("first.last+tag@nilesupplies.com")).toBe(true);
  });

  it("rejects subdomains of the allowed domain", () => {
    expect(isAllowedEmail("person@crm.nilesupplies.com")).toBe(false);
    expect(isAllowedEmail("person@sub.nilesupplies.com")).toBe(false);
  });

  it("rejects look-alikes and other domains", () => {
    expect(isAllowedEmail("person@nilesupplies.com.evil.com")).toBe(false);
    expect(isAllowedEmail("person@nilesupplies.co")).toBe(false);
    expect(isAllowedEmail("person@xn--nilesupplies-2ab.com")).toBe(false);
    expect(isAllowedEmail("person@gmail.com")).toBe(false);
    expect(isAllowedEmail("person@nilesupplies.comm")).toBe(false);
  });

  it("rejects malformed values", () => {
    expect(isAllowedEmail("")).toBe(false);
    expect(isAllowedEmail("nilesupplies.com")).toBe(false);
    expect(isAllowedEmail("@nilesupplies.com")).toBe(false); // empty local part
    expect(isAllowedEmail("person@")).toBe(false);
    expect(isAllowedEmail("person@@nilesupplies.com")).toBe(false);
    expect(isAllowedEmail("two words@nilesupplies.com")).toBe(false);
    expect(isAllowedEmail(undefined)).toBe(false);
  });
});
