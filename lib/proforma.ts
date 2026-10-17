import { PDFDocument, StandardFonts, rgb, type PDFFont } from "pdf-lib";
import { formatMoney, formatQuantity, type QuoteTotals } from "@/lib/quote";

export type ProformaInput = {
  reference: string;
  inquiryReference: string;
  issuedAt: Date;
  validUntil: string;
  buyer: { company: string; contact: string; email: string; location: string };
  shipping: string;
  payment: string;
  leadTime: string;
  notes: string;
  quote: QuoteTotals;
};

const INK = rgb(0.12, 0.12, 0.12);
const GREEN = rgb(0.078, 0.239, 0.141);
const GREY = rgb(0.42, 0.42, 0.4);
const RULE = rgb(0.84, 0.84, 0.8);
const BAND = rgb(0.953, 0.965, 0.949);
const PAGE_W = 595.28;
const PAGE_H = 841.89;
const MARGIN = 48;

// The standard PDF fonts only cover Latin-1; other characters are replaced so the PDF always renders.
export function latin(text: string) {
  return text
    .replace(/[‘’]/g, "'")
    .replace(/[“”]/g, '"')
    .replace(/[–—]/g, "-")
    .replace(/[^\x20-\x7e\xa0-\xff]/g, "?");
}

export function fit(text: string, font: PDFFont, size: number, width: number) {
  let t = latin(text);
  if (font.widthOfTextAtSize(t, size) <= width) return t;
  while (t.length > 1 && font.widthOfTextAtSize(t + "...", size) > width) t = t.slice(0, -1);
  return t + "...";
}

export function wrap(text: string, font: PDFFont, size: number, width: number): string[] {
  const out: string[] = [];
  for (const paragraph of latin(text).split("\n")) {
    let line = "";
    for (const word of paragraph.split(/\s+/).filter(Boolean)) {
      const next = line ? `${line} ${word}` : word;
      if (font.widthOfTextAtSize(next, size) <= width) line = next;
      else {
        if (line) out.push(line);
        line = fit(word, font, size, width);
      }
    }
    out.push(line);
  }
  return out;
}

// SOP-01 step 4 / SOP-06 step 1: the proforma invoice sent to the buyer.
export async function buildProformaPdf(input: ProformaInput): Promise<Uint8Array> {
  const pdf = await PDFDocument.create();
  pdf.setTitle(`Proforma Invoice ${input.reference}`);
  pdf.setAuthor("Nile Supplies");
  pdf.setCreationDate(input.issuedAt);
  const regular = await pdf.embedFont(StandardFonts.Helvetica);
  const bold = await pdf.embedFont(StandardFonts.HelveticaBold);

  let page = pdf.addPage([PAGE_W, PAGE_H]);
  let y = PAGE_H - MARGIN;

  const draw = (s: string, x: number, size = 9.5, font: PDFFont = regular, color = INK) => {
    page.drawText(latin(s), { x, y, size, font, color });
  };
  const drawRight = (s: string, right: number, size = 9.5, font: PDFFont = regular, color = INK) => {
    const t = latin(s);
    page.drawText(t, { x: right - font.widthOfTextAtSize(t, size), y, size, font, color });
  };
  const rule = (thickness = 0.6) => {
    page.drawLine({ start: { x: MARGIN, y }, end: { x: PAGE_W - MARGIN, y }, thickness, color: RULE });
  };
  const newPage = () => {
    page = pdf.addPage([PAGE_W, PAGE_H]);
    y = PAGE_H - MARGIN;
  };

  // Letterhead
  draw("Nile Supplies", MARGIN, 20, bold, GREEN);
  drawRight("PROFORMA INVOICE", PAGE_W - MARGIN, 14, bold, GREEN);
  y -= 15;
  draw("Cairo, Egypt  |  contact@nilesupplies.com  |  www.nilesupplies.com", MARGIN, 8.5, regular, GREY);
  y -= 14;
  rule(1);
  y -= 22;

  // Buyer and document details
  const top = y;
  draw("BILL TO", MARGIN, 8, bold, GREY);
  y -= 14;
  const buyerLines = [input.buyer.company, input.buyer.contact, input.buyer.email, input.buyer.location].filter(Boolean);
  for (const line of buyerLines) {
    page.drawText(fit(line, regular, 10, 250), { x: MARGIN, y, size: 10, font: regular, color: INK });
    y -= 13;
  }
  const leftBottom = y;
  y = top;
  const meta: [string, string][] = [
    ["Proforma No.", input.reference],
    ["Inquiry", input.inquiryReference],
    ["Issue date", input.issuedAt.toISOString().slice(0, 10)],
    ["Valid until", input.validUntil],
    ["Currency", "USD"],
  ];
  for (const [label, value] of meta) {
    draw(label, 330, 9, bold, GREY);
    drawRight(value, PAGE_W - MARGIN);
    y -= 13;
  }
  y = Math.min(leftBottom, y) - 10;

  // Terms
  const terms: [string, string][] = [];
  if (input.shipping) terms.push(["Shipping / Incoterms", input.shipping]);
  if (input.payment) terms.push(["Payment terms", input.payment]);
  if (input.leadTime) terms.push(["Lead time", input.leadTime]);
  for (const [label, value] of terms) {
    draw(label, MARGIN, 9, bold, GREY);
    page.drawText(fit(value, regular, 9.5, PAGE_W - MARGIN * 2 - 120), { x: MARGIN + 120, y, size: 9.5, font: regular, color: INK });
    y -= 13;
  }
  y -= 12;

  // Items
  const col = { no: MARGIN + 2, desc: MARGIN + 22, qty: 372, unit: 380, price: 478, amount: PAGE_W - MARGIN };
  const header = () => {
    page.drawRectangle({ x: MARGIN, y: y - 5, width: PAGE_W - MARGIN * 2, height: 18, color: BAND });
    draw("#", col.no, 8.5, bold, GREEN);
    draw("Description", col.desc, 8.5, bold, GREEN);
    drawRight("Qty", col.qty, 8.5, bold, GREEN);
    draw("Unit", col.unit, 8.5, bold, GREEN);
    drawRight("Unit price", col.price, 8.5, bold, GREEN);
    drawRight("Amount", col.amount, 8.5, bold, GREEN);
    y -= 20;
  };
  header();
  input.quote.lines.forEach((line, i) => {
    const descLines = wrap(line.description, regular, 9.5, col.qty - 50 - col.desc);
    const height = descLines.length * 12 + 6;
    if (y - height < 140) {
      newPage();
      header();
    }
    draw(String(i + 1), col.no);
    drawRight(formatQuantity(line.quantity), col.qty);
    page.drawText(fit(line.unit, regular, 9.5, 60), { x: col.unit, y, size: 9.5, font: regular, color: INK });
    drawRight(formatMoney(line.unitPrice), col.price);
    drawRight(formatMoney(line.amount), col.amount);
    descLines.forEach((d, j) => {
      page.drawText(d, { x: col.desc, y: y - j * 12, size: 9.5, font: regular, color: INK });
    });
    y -= height;
    rule();
    y -= 12;
  });

  // Totals
  if (y < 170) newPage();
  y -= 4;
  const totals: [string, string, boolean][] = [
    ["Goods subtotal", formatMoney(input.quote.goodsTotal), false],
    ["Freight", formatMoney(input.quote.freight), false],
    ["Total (USD)", formatMoney(input.quote.total), true],
  ];
  for (const [label, value, strong] of totals) {
    const size = strong ? 11 : 9.5;
    const font = strong ? bold : regular;
    const color = strong ? GREEN : INK;
    draw(label, 360, size, font, color);
    drawRight(value, col.amount, size, font, color);
    y -= strong ? 18 : 14;
  }

  // Notes
  if (input.notes) {
    y -= 8;
    if (y < 90) newPage();
    draw("Notes", MARGIN, 9, bold, GREY);
    y -= 13;
    for (const line of wrap(input.notes, regular, 9.5, PAGE_W - MARGIN * 2)) {
      if (y < 70) newPage();
      draw(line, MARGIN);
      y -= 12;
    }
  }

  const pages = pdf.getPages();
  pages.forEach((p, i) => {
    const footer = latin(
      `Nile Supplies  |  Proforma invoice ${input.reference}  |  Prices in USD, valid until ${input.validUntil}  |  Page ${i + 1} of ${pages.length}`,
    );
    p.drawText(footer, { x: MARGIN, y: 30, size: 7.5, font: regular, color: GREY });
  });

  return pdf.save();
}
