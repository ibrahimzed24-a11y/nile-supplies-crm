// Website inquiries store their form as "Label: value" lines, then "Message:" and the requested items.
export type InquiryDetails = {
  fields: [string, string][];
  message: string;
  contactName: string;
  contactEmail: string;
};

export function parseInquiryDetails(details: string | null): InquiryDetails {
  const text = (details ?? "").replace(/\r\n/g, "\n");
  const marker = text.search(/^Message:\s*$/m);
  const head = marker >= 0 ? text.slice(0, marker) : text;
  const fields: [string, string][] = [];
  const free: string[] = [];
  for (const line of head.split("\n")) {
    const m = line.match(/^([A-Za-z][A-Za-z ]{1,40}):\s*(.*)$/);
    if (m) fields.push([m[1].trim(), m[2].trim()]);
    else if (line.trim()) free.push(line.trim());
  }
  const message = marker >= 0 ? text.slice(marker).replace(/^Message:\s*\n?/, "").trim() : free.join("\n");
  const contact = fields.find(([k]) => k === "Contact")?.[1] ?? "";
  const cm = contact.match(/^(.*?)\s*<([^>]+)>$/);
  return {
    fields,
    message,
    contactName: cm ? cm[1] : contact,
    contactEmail: cm ? cm[2] : "",
  };
}

export function detail(d: InquiryDetails, label: string) {
  return d.fields.find(([k]) => k.toLowerCase() === label.toLowerCase())?.[1] ?? "";
}
