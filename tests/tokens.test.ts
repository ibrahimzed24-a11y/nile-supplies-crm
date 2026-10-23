import { describe, expect, it } from "vitest";
import { approvalUrl, hashToken, isToken, newToken, supplierQuoteUrl } from "@/lib/tokens";

describe("isToken (v4 UUID only)", () => {
  it("accepts freshly generated v4 UUIDs", () => {
    for (let i = 0; i < 20; i++) {
      const { token } = newToken();
      expect(isToken(token)).toBe(true);
    }
  });
  it("rejects other UUID versions and junk", () => {
    expect(isToken("123e4567-e89b-12d3-a456-426614174000")).toBe(false); // v1
    expect(isToken("123e4567-e89b-42d3-4266-426614174000")).toBe(false); // variant nibble must be 8/9/a/b
    expect(isToken("not-a-uuid")).toBe(false);
    expect(isToken("")).toBe(false);
    expect(isToken(null)).toBe(false);
    expect(isToken(123)).toBe(false);
    // Path traversal / injection attempts never pass as tokens.
    expect(isToken("../../../etc/passwd")).toBe(false);
    expect(isToken("123e4567-e89b-42d3-a456-426614174000' OR '1'='1")).toBe(false);
  });
});

describe("hashToken", () => {
  it("returns the same 64-char lowercase hex digest for the same token", () => {
    const { token, hash } = newToken();
    expect(hashToken(token)).toBe(hash);
    expect(hash).toMatch(/^[0-9a-f]{64}$/);
  });
  it("is case-insensitive on the token (URLs may be typed in any case)", () => {
    const { token } = newToken();
    expect(hashToken(token.toUpperCase())).toBe(hashToken(token.toLowerCase()));
  });
  it("produces different hashes for different tokens", () => {
    expect(newToken().hash).not.toBe(newToken().hash);
  });
});

describe("link builders", () => {
  it("builds the supplier link on the CRM origin", () => {
    const { token } = newToken();
    expect(supplierQuoteUrl(token)).toBe(`https://crm.nilesupplies.com/supplier-quote/${token}`);
  });
  it("builds the buyer approval link on the website origin", () => {
    const { token } = newToken();
    expect(approvalUrl(token)).toBe(`https://nilesupplies.com/approve-quote/${token}`);
  });
});
