import { PDFDocument, StandardFonts, rgb, type PDFFont } from "pdf-lib";
import { fit, latin, wrap } from "@/lib/proforma";
import { formatMoney } from "@/lib/quote";

export type PurchaseOrderInput = {
  reference: string;
  orderReference: string;
  inquiryReference: string;
  issuedAt: Date;
  supplier: { company: string; contact: string; email: string };
  category: string;
  items: string;
  // The supplier's own base price, exactly as quoted: never the buyer price.
  basePrice: number;
  leadTime: string;
  quotedAt: Date;
  quoteValidUntil: string;
};

const INK = rgb(0.12, 0.12, 0.12);
const GREEN = rgb(0.078, 0.239, 0.141);
const GREY = rgb(0.42, 0.42, 0.4);
const RULE = rgb(0.84, 0.84, 0.8);
const BAND = rgb(0.953, 0.965, 0.949);
const PAGE_W = 595.28;
const PAGE_H = 841.89;
const MARGIN = 48;

// The purchase order Nile Supplies issues to the winning supplier once the buyer's deposit is in.
export async function buildPurchaseOrderPdf(input: PurchaseOrderInput): Promise<Uint8Array> {
  const pdf = await PDFDocument.create();
  pdf.setTitle(`Purchase Order ${input.reference}`);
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

  // Letterhead
  draw("Nile Supplies", MARGIN, 20, bold, GREEN);
  drawRight("PURCHASE ORDER", PAGE_W - MARGIN, 14, bold, GREEN);
  y -= 15;
  draw("Cairo, Egypt  |  contact@nilesupplies.com  |  www.nilesupplies.com", MARGIN, 8.5, regular, GREY);
  y -= 14;
  rule(1);
  y -= 22;

  // Supplier and document details
  const top = y;
  draw("SUPPLIER", MARGIN, 8, bold, GREY);
  y -= 14;
  for (const line of [input.supplier.company, input.supplier.contact, input.supplier.email].filter(Boolean)) {
    page.drawText(fit(line, regular, 10, 250), { x: MARGIN, y, size: 10, font: regular, color: INK });
    y -= 13;
  }
  const leftBottom = y;
  y = top;
  const meta: [string, string][] = [
    ["PO No.", input.reference],
    ["Order", input.orderReference],
    ["Request", input.inquiryReference],
    ["Issue date", input.issuedAt.toISOString().slice(0, 10)],
    ["Currency", "USD"],
  ];
  for (const [label, value] of meta) {
    draw(label, 330, 9, bold, GREY);
    drawRight(value, PAGE_W - MARGIN);
    y -= 13;
  }
  y = Math.min(leftBottom, y) - 10;

  const terms: [string, string][] = [
    ["Your quotation", `${input.quotedAt.toISOString().slice(0, 10)}, valid until ${input.quoteValidUntil}`],
    ["Lead time", input.leadTime],
    ["Category", input.category || "-"],
  ];
  for (const [label, value] of terms) {
    draw(label, MARGIN, 9, bold, GREY);
    page.drawText(fit(value, regular, 9.5, PAGE_W - MARGIN * 2 - 120), { x: MARGIN + 120, y, size: 9.5, font: regular, color: INK });
    y -= 13;
  }
  y -= 12;

  // Items: one line at the supplier's quoted base price.
  page.drawRectangle({ x: MARGIN, y: y - 5, width: PAGE_W - MARGIN * 2, height: 18, color: BAND });
  draw("Description", MARGIN + 4, 8.5, bold, GREEN);
  drawRight("Amount (USD)", PAGE_W - MARGIN - 4, 8.5, bold, GREEN);
  y -= 20;
  const descLines = wrap(input.items, regular, 9.5, PAGE_W - MARGIN * 2 - 130).slice(0, 40);
  drawRight(formatMoney(input.basePrice), PAGE_W - MARGIN - 4);
  for (const d of descLines) {
    if (y < 120) {
      page = pdf.addPage([PAGE_W, PAGE_H]);
      y = PAGE_H - MARGIN;
    }
    page.drawText(d, { x: MARGIN + 4, y, size: 9.5, font: regular, color: INK });
    y -= 12;
  }
  y -= 4;
  rule();
  y -= 18;
  if (y < 140) {
    page = pdf.addPage([PAGE_W, PAGE_H]);
    y = PAGE_H - MARGIN;
  }
  draw("Total (USD)", 360, 11, bold, GREEN);
  drawRight(formatMoney(input.basePrice), PAGE_W - MARGIN - 4, 11, bold, GREEN);
  y -= 30;

  draw("Instructions", MARGIN, 9, bold, GREY);
  y -= 13;
  for (const line of wrap(
    "Deposit received. Please begin processing this order immediately. Prepare the goods to the specification and quantities above at the price you quoted, keep us updated on production and quality, and confirm the ready date by replying to contact@nilesupplies.com.",
    regular,
    9.5,
    PAGE_W - MARGIN * 2,
  )) {
    draw(line, MARGIN);
    y -= 12;
  }

  const pages = pdf.getPages();
  pages.forEach((p, i) => {
    const footer = latin(`Nile Supplies  |  Purchase order ${input.reference}  |  Page ${i + 1} of ${pages.length}`);
    p.drawText(footer, { x: MARGIN, y: 30, size: 7.5, font: regular, color: GREY });
  });

  return pdf.save();
}
