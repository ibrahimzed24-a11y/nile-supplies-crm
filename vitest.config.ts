import path from "node:path";
import { defineConfig } from "vitest/config";

// Unit tests for the pure logic (pricing math, access rules, tokens, file validation,
// RFQ parsing). They run in plain Node — no database, no Next server.
export default defineConfig({
  resolve: {
    alias: { "@": path.resolve(import.meta.dirname) },
  },
  test: {
    environment: "node",
    include: ["tests/**/*.test.ts"],
  },
});
