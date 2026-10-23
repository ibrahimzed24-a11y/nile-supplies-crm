import { describe, expect, it } from "vitest";
import {
  checkFile,
  checkFileContent,
  cleanFilename,
  contentDisposition,
  fileExtension,
  inlineType,
} from "@/lib/files";

const file = (bytes: number[] | string, name: string, size?: number) =>
  new File([typeof bytes === "string" ? bytes : new Uint8Array(bytes)], name, {
    type: "application/octet-stream",
    ...(size !== undefined ? { size } : {}),
  });

describe("fileExtension", () => {
  it("lowercases the last extension", () => {
    expect(fileExtension("Report.PDF")).toBe(".pdf");
    expect(fileExtension("a.b.c.png")).toBe(".png");
  });
  it("returns empty string when there is none", () => {
    expect(fileExtension("README")).toBe("");
  });
});

describe("checkFile (name and size rules)", () => {
  it("accepts a normal file of an allowed type", () => {
    expect(checkFile({ name: "invoice.pdf", size: 100 })).toBeNull();
    expect(checkFile({ name: "list.xlsx", size: 100 })).toBeNull();
    expect(checkFile({ name: "photo.JPEG", size: 100 })).toBeNull();
  });
  it("rejects empty, oversized and wrong-type files", () => {
    expect(checkFile({ name: "invoice.pdf", size: 0 })).toBe("empty_file");
    expect(checkFile({ name: "", size: 10 })).toBe("empty_file");
    expect(checkFile({ name: "big.pdf", size: 4 * 1024 * 1024 + 1 })).toBe("file_too_large");
    expect(checkFile({ name: "page.html", size: 10 })).toBe("file_type");
    expect(checkFile({ name: "tool.exe", size: 10 })).toBe("file_type");
    expect(checkFile({ name: "noext", size: 10 })).toBe("file_type");
  });
});

describe("checkFileContent (magic bytes must match the extension)", () => {
  const PNG = [0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a];
  const JPEG = [0xff, 0xd8, 0xff, 0xe0, 0, 0, 0, 0];
  const PDF = [0x25, 0x50, 0x44, 0x46, 0x2d, 0x31, 0x2e, 0x34]; // %PDF-1.4
  const ZIP = [0x50, 0x4b, 0x03, 0x04, 0, 0, 0, 0]; // xlsx/docx
  const OLE = [0xd0, 0xcf, 0x11, 0xe0, 0xa1, 0xb1, 0x1a, 0xe1]; // xls/doc

  it("accepts genuine files", async () => {
    expect(await checkFileContent(file(PNG, "a.png"))).toBeNull();
    expect(await checkFileContent(file(JPEG, "a.jpg"))).toBeNull();
    expect(await checkFileContent(file(PDF, "a.pdf"))).toBeNull();
    expect(await checkFileContent(file(ZIP, "a.xlsx"))).toBeNull();
    expect(await checkFileContent(file(OLE, "a.xls"))).toBeNull();
    expect(await checkFileContent(file("col1,col2\n1,2\n", "a.csv"))).toBeNull();
  });

  it("rejects an executable wearing a document extension", async () => {
    expect(await checkFileContent(file(PDF, "evil.png"))).toBe("file_content");
    expect(await checkFileContent(file("<html><script>", "fake.pdf"))).toBe("file_content");
    expect(await checkFileContent(file([0x4d, 0x5a, 0x90, 0, 0, 0, 0, 0], "setup.xlsx"))).toBe("file_content"); // MZ exe
  });

  it("rejects unknown extensions and unreadable content", async () => {
    expect(await checkFileContent(file(PDF, "page.html"))).toBe("file_type");
    expect(await checkFileContent(file([], "empty.pdf"))).toBe("file_content");
  });
});

describe("cleanFilename", () => {
  it("strips control characters and slashes but keeps the name", () => {
    expect(cleanFilename("invoice 2026.pdf")).toBe("invoice 2026.pdf");
    expect(cleanFilename("a/b\\c.pdf")).toBe("a_b_c.pdf");
    expect(cleanFilename("bad\u0000name\u001f.pdf")).toBe("bad_name_.pdf");
  });
  it("falls back to 'file' and bounds the length", () => {
    expect(cleanFilename("")).toBe("file");
    expect(cleanFilename("\u0000\u0001").length).toBeLessThanOrEqual(201);
    expect(cleanFilename("x".repeat(400)).length).toBeLessThanOrEqual(200);
  });
});

describe("contentDisposition (RFC 6266)", () => {
  it("keeps ASCII names verbatim and adds a UTF-8 form", () => {
    const header = contentDisposition("report.pdf");
    expect(header).toBe('attachment; filename="report.pdf"; filename*=UTF-8\'\'report.pdf');
  });
  it("escapes quotes and keeps non-ASCII names usable", () => {
    const header = contentDisposition("سند.pdf", "inline");
    expect(header.startsWith("inline; ")).toBe(true);
    expect(header).toContain('filename*=UTF-8\'\'%D8%B3%D9%86%D8%AF.pdf');
    expect(header).not.toContain('"سند.pdf"'); // raw non-ASCII never lands in the fallback
  });
});

describe("inlineType", () => {
  it("opens only PDFs and images in a tab", () => {
    expect(inlineType("a.pdf")).toBe("application/pdf");
    expect(inlineType("a.png")).toBe("image/png");
    expect(inlineType("a.JPEG")).toBe("image/jpeg");
    expect(inlineType("a.xlsx")).toBeNull();
    expect(inlineType("a.csv")).toBeNull();
  });
});
