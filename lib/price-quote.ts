import { PDFDocument, StandardFonts, rgb, type PDFFont } from "pdf-lib";
import { fit, latin, wrap } from "@/lib/proforma";
import { formatMoney } from "@/lib/quote";

// The clean price quote sent to the buyer: only scrubbed item lines and marked-up prices under the
// Nile Supplies letterhead. Nothing from the supplier's file (logo, letterhead, metadata) is carried over.
export type PriceQuoteInput = {
  reference: string;
  inquiryReference: string;
  issuedAt: Date;
  category: string;
  currency: string;
  lines: string[];
  terms: string[];
  total: number;
};

const INK = rgb(0.12, 0.12, 0.12);
const GREEN = rgb(0.078, 0.239, 0.141);
const GREY = rgb(0.42, 0.42, 0.4);
const RULE = rgb(0.84, 0.84, 0.8);
const BAND = rgb(0.953, 0.965, 0.949);
const PAGE_W = 595.28;
const PAGE_H = 841.89;
const MARGIN = 48;
const HAS_ARABIC = /[؀-ۿݐ-ݿﭐ-﷿ﹰ-﻿]/;
const ARABIC = /[؀-ۿݐ-ݿﭐ-﷿ﹰ-﻿]+/g;

// The standard fonts cannot draw Arabic: those words are dropped and an item line is numbered instead.
function printable(line: string, label: string) {
  if (!HAS_ARABIC.test(line)) return line;
  const rest = line.replace(ARABIC, " ").replace(/\s{2,}/g, " ").replace(/^[\s,;:|-]+/, "").trim();
  return label ? `${label}${rest ? `: ${rest}` : ""}` : rest;
}

export async function buildPriceQuotePdf(input: PriceQuoteInput): Promise<Uint8Array> {
  const pdf = await PDFDocument.create();
  pdf.setTitle(`Price Quote ${input.reference}`);
  pdf.setAuthor("Nile Supplies");
  pdf.setCreator("Nile Supplies");
  pdf.setProducer("Nile Supplies");
  pdf.setSubject(`Price quote for inquiry ${input.inquiryReference}`);
  pdf.setKeywords([input.inquiryReference]);
  pdf.setCreationDate(input.issuedAt);
  pdf.setModificationDate(input.issuedAt);
  const regular = await pdf.embedFont(StandardFonts.Helvetica);
  const bold = await pdf.embedFont(StandardFonts.HelveticaBold);
  const width = PAGE_W - 2 * MARGIN;

  let page = pdf.addPage([PAGE_W, PAGE_H]);
  let y = 0;
  const draw = (s: string, x: number, size = 9.5, font: PDFFont = regular, color = INK) => {
    page.drawText(latin(s), { x, y, size, font, color });
  };
  const drawRight = (s: string, inset: number, size = 9.5, font: PDFFont = regular, color = INK) => {
    const t = latin(s);
    page.drawText(t, { x: PAGE_W - MARGIN - inset - font.widthOfTextAtSize(t, size), y, size, font, color });
  };
  const letterhead = () => {
    page.drawRectangle({ x: 0, y: PAGE_H - 8, width: PAGE_W, height: 8, color: GREEN });
    y = PAGE_H - MARGIN - 6;
    draw("Nile Supplies", MARGIN, 20, bold, GREEN);
    drawRight("PRICE QUOTE", 0, 13, bold, GREEN);
    y -= 16;
    draw("Cairo, Egypt | contact@nilesupplies.com | www.nilesupplies.com", MARGIN, 8.5, regular, GREY);
    y -= 12;
    page.drawLine({ start: { x: MARGIN, y }, end: { x: PAGE_W - MARGIN, y }, thickness: 0.8, color: RULE });
    y -= 22;
  };
  const room = (height: number) => {
    if (y - height < MARGIN + 30) {
      page = pdf.addPage([PAGE_W, PAGE_H]);
      letterhead();
    }
  };
  letterhead();

  const facts: [string, string][] = [
    ["Quote", input.reference],
    ["Inquiry", input.inquiryReference],
    ["Date", input.issuedAt.toISOString().slice(0, 10)],
    ["Category", input.category || "-"],
    ["Currency", input.currency],
  ];
  for (const [label, value] of facts) {
    draw(label, MARGIN, 9, bold, GREY);
    draw(fit(value, regular, 9.5, width - 90), MARGIN + 90);
    y -= 14;
  }
  y -= 10;

  draw("Items and prices", MARGIN, 11, bold, GREEN);
  y -= 16;
  input.lines.forEach((line, i) => {
    for (const part of wrap(printable(line, `Item ${i + 1}`), regular, 9.5, width - 12)) {
      room(14);
      draw(part, MARGIN + 6);
      y -= 13;
    }
    y -= 4;
  });

  room(44);
  y -= 6;
  page.drawRectangle({ x: MARGIN, y: y - 9, width, height: 27, color: BAND });
  draw("Total (inclusive of all sourcing fees)", MARGIN + 8, 10.5, bold, GREEN);
  drawRight(`${input.currency} ${formatMoney(input.total)}`, 8, 10.5, bold, GREEN);
  y -= 38;

  const terms = input.terms.map((t) => printable(t, "")).filter(Boolean);
  if (terms.length) {
    room(30);
    draw("Availability and terms", MARGIN, 11, bold, GREEN);
    y -= 16;
    for (const term of terms) {
      for (const part of wrap(term, regular, 9.5, width - 12)) {
        room(14);
        draw(part, MARGIN + 6);
        y -= 13;
      }
      y -= 3;
    }
  }

  const pages = pdf.getPages();
  pages.forEach((p, i) => {
    p.drawText(latin(`Prices include all sourcing fees and are subject to order confirmation. Page ${i + 1} of ${pages.length}`), {
      x: MARGIN,
      y: MARGIN - 20,
      size: 7.5,
      font: regular,
      color: GREY,
    });
  });
  return pdf.save();
}
