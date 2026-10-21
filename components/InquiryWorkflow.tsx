import { query } from "@/lib/db";
import { buildEmail, enCategory, latinLeftovers, loadRfqInquiry, planSupplierRfq } from "@/lib/rfq";
import { INCOTERMS, OFFER_SOURCES, TRANSITIONS, listOffers, matchSuppliers, workflowEnabled } from "@/lib/workflows";
import { Card, Notice } from "@/components/Attachments";
import { Badge } from "@/components/Filters";
import { createOrder, saveOffer, setInquiryStatus } from "@/app/(dashboard)/workflows/actions";

const INPUT = "rounded-md border border-stone-300 bg-white px-2 py-1.5 text-sm";
const BUTTON = "rounded-md bg-nile-900 px-4 py-2 text-sm font-medium text-white hover:bg-nile-700";
const LABEL = "mb-1 block text-xs font-semibold uppercase tracking-wide text-stone-500";

type Inq = { id: string; reference: string | null; status: string; category: string | null; details: string | null; is_test: boolean;
  sla_deadline: string; first_response_deadline: string | null; first_response_at: string | null; duplicate_count: number;
  company_name: string | null; contact_name: string | null; email: string | null };

// Workflows 2-5 and 7 on the inquiry page. Each section only shows when its workflow is active.
export async function InquiryWorkflow({ id, sp }: { id: string; sp: Record<string, string | string[] | undefined> }) {
  const wfError = typeof sp.wf_error === "string" ? sp.wf_error : "";
  const wfSaved = typeof sp.wf_saved === "string";
  let inq: Inq | undefined;
  try {
    inq = (await query<Inq>(
      "SELECT i.id::text AS id, i.reference, i.status, i.category, i.details, i.is_test, i.sla_deadline::text AS sla_deadline, " +
        "i.first_response_deadline::text AS first_response_deadline, i.first_response_at::text AS first_response_at, i.duplicate_count, " +
        "b.company_name, b.contact_name, b.email FROM inquiries i LEFT JOIN buyers b ON b.id = i.buyer_id WHERE i.id = $1",
      [id],
    ))[0];
  } catch {
    return null; // migration 007 not applied yet
  }
  if (!inq) return null;
  const [sla, transitions, matching, comparison, ordering] = await Promise.all([
    workflowEnabled("sla_tracking"), workflowEnabled("status_transitions"), workflowEnabled("supplier_matching"),
    workflowEnabled("quote_comparison"), workflowEnabled("order_tracking"),
  ]);
  if (!sla && !transitions && !matching && !comparison && !ordering) return null;
  const now = Date.now();
  const due24 = inq.first_response_deadline ? Date.parse(inq.first_response_deadline) : null;
  const due48 = Date.parse(inq.sla_deadline);
  const open = ["new", "awaiting_supplier_pricing", "quoting"].includes(inq.status);
  const matches = matching ? await matchSuppliers(inq.category, inq.is_test, inq.details) : [];
  const offers = comparison || ordering ? await listOffers(id) : [];
  const suppliers = comparison
    ? await query<{ id: string; company_name: string }>("SELECT id::text AS id, company_name FROM suppliers WHERE is_test = $1 ORDER BY company_name", [inq.is_test])
    : [];
  // Dry run of the supplier RFQ: the same plan and emails the dispatch would send, nothing is sent.
  const rfqInquiry = matching ? await loadRfqInquiry(id) : null;
  const plan = rfqInquiry ? await planSupplierRfq(rfqInquiry) : null;
  const reference = inq.reference ?? "CRM-" + String(id).padStart(5, "0");
  const previews = plan
    ? plan.groups.map((g) => {
        const email = buildEmail({ reference, categories: g.categories, items: g.items, freeText: plan.freeText, requiredBy: plan.requiredBy, attached: 0 });
        return { group: g, email, latin: latinLeftovers(email, reference) };
      })
    : [];
  const records = matches.filter((m) => m.source === "supplier");
  const best = new Map<string, string>();
  for (const o of offers) {
    const k = o.currency + "|" + o.incoterm;
    if (!best.has(k)) best.set(k, o.id);
  }

  return (
    <div id="workflow" className="space-y-6">
      {wfError && <Notice tone="error">{wfError}</Notice>}
      {wfSaved && <Notice tone="success">Saved.</Notice>}
      {(sla || transitions) && (
        <Card title="Workflow status">
          {inq.is_test && <p className="mb-2 text-sm font-semibold text-amber-700">Isolated test record: never emailed, excluded from real matching.</p>}
          {sla && (
            <div className="flex flex-wrap gap-2 text-sm">
              <Badge tone={inq.first_response_at ? "green" : due24 && due24 < now ? "red" : "amber"}>
                {inq.first_response_at ? "24 h: responded" : due24 && due24 < now ? "24 h: first response overdue" : "24 h: first response due " + (inq.first_response_deadline ?? "").slice(0, 16)}
              </Badge>
              <Badge tone={!open ? "green" : due48 < now ? "red" : "amber"}>
                {!open ? "48 h: quote stage reached" : due48 < now ? "48 h: buyer quote overdue" : "48 h: buyer quote due " + inq.sla_deadline.slice(0, 16)}
              </Badge>
              {inq.duplicate_count > 0 && <Badge tone="stone">{"Duplicate submissions merged: " + inq.duplicate_count}</Badge>}
            </div>
          )}
          {transitions && (
            <form action={setInquiryStatus} className="mt-3 flex flex-wrap items-end gap-2">
              <input type="hidden" name="inquiry_id" value={id} />
              <input type="hidden" name="from" value={inq.status} />
              <label className="text-sm">
                <span className={LABEL}>{"Move from " + inq.status + " to"}</span>
                <select name="to" className={INPUT} required>
                  {(TRANSITIONS[inq.status] ?? []).map((t) => <option key={t} value={t}>{t}</option>)}
                </select>
              </label>
              <button className={BUTTON} disabled={!(TRANSITIONS[inq.status] ?? []).length}>Change status</button>
            </form>
          )}
        </Card>
      )}

      {matching && plan && (
        <Card title="Supplier matching and Arabic RFQ">
          {plan.groups.length === 0 ? (
            <p className="text-sm text-stone-500">
              {"No active approved supplier covers " + (plan.categories.map(enCategory).join(", ") || inq.category || "this category") + ". Add approved suppliers before sending an RFQ."}
            </p>
          ) : (
            <ul className="mb-3 space-y-2 text-sm">
              {plan.groups.map((g) => (
                <li key={g.categories.join("|")}>
                  <Badge tone="green">{"Approved list: " + g.suppliers.length + " supplier(s) receive the RFQ"}</Badge>{" "}
                  {"Cover " + g.categories.map(enCategory).join(", ") + ". Items sent: " +
                    (g.items.length ? g.items.map((i) => i.name).join(", ") : "the request as written (no item list)")}
                  <details className="mt-1">
                    <summary className="cursor-pointer text-xs text-nile-700">Show the suppliers</summary>
                    <p className="mt-1 text-xs text-stone-600">{g.suppliers.map((s) => s.company_name).join(", ")}</p>
                  </details>
                </li>
              ))}
            </ul>
          )}
          {plan.uncovered.length > 0 && (
            <p className="mb-2 text-sm text-amber-700">{"Not sent to any supplier, no approved supplier covers their category: " + plan.uncovered.map((i) => i.name + " (" + i.category + ")").join(", ")}</p>
          )}
          {plan.withheld.length > 0 && (
            <p className="mb-2 text-sm text-amber-700">{"Buyer notes left out of the supplier email (not in Arabic); pass them on yourself if they matter: " + plan.withheld.join(" | ")}</p>
          )}
          {plan.freeText && (
            <p className="mb-2 text-sm text-amber-700">This request has no item list, so suppliers get the buyer&apos;s wording as written, under an Arabic heading.</p>
          )}
          {records.length > 0 && (
            <ul className="mb-3 space-y-1 text-sm">
              {records.map((m) => (
                <li key={m.source + m.id}>
                  <Badge tone="stone">Supplier record: not on the RFQ list</Badge>{" "}
                  {m.company_name}
                  {m.lead_time ? " · lead time " + m.lead_time : ""}
                  {m.certs ? " · " + m.certs : ""}
                </li>
              ))}
            </ul>
          )}
          {previews.map((p) => (
            <details key={p.group.categories.join("|")} className="mt-2 text-sm">
              <summary className="cursor-pointer font-medium text-nile-700">
                {"Preview the Arabic RFQ for " + p.group.suppliers.length + " supplier(s), " + p.group.categories.map(enCategory).join(", ") + " (dry run, buyer details removed, nothing is sent)"}
              </summary>
              <p className="mt-2 text-xs text-stone-500">From and reply-to: contact@nilesupplies.com · suppliers in BCC</p>
              <p className="mt-1 rounded-md bg-stone-50 p-2 text-sm" dir="rtl" lang="ar">{"الموضوع: " + p.email.subject}</p>
              <iframe title={"Arabic RFQ preview " + p.group.categories.join(", ")} srcDoc={p.email.html} sandbox="" className="mt-2 h-[36rem] w-full rounded-md border border-stone-200 bg-white" />
              <p className={"mt-1 text-xs " + (p.latin.length ? "text-amber-700" : "text-green-700")}>
                {p.latin.length
                  ? "Language check: Latin text left in the email (untranslated names or the buyer's wording): " + p.latin.join(", ")
                  : "Language check: Arabic only, apart from the reference, the EXW / FOB codes, the email address and the phone numbers."}
              </p>
            </details>
          ))}
        </Card>
      )}

      {(comparison || ordering) && (
        <Card title={"Supplier offers (" + offers.length + ")"} id="offers">
          {offers.length > 0 && (
            <div className="mb-4 overflow-x-auto">
              <table className="min-w-full text-left text-sm">
                <thead className="text-xs uppercase tracking-wide text-stone-500">
                  <tr><th className="py-2 pr-3">Supplier</th><th className="pr-3">Price</th><th className="pr-3">Incoterm</th><th className="pr-3">Lead time</th><th className="pr-3">Valid until</th><th className="pr-3">MOQ</th><th>Source</th></tr>
                </thead>
                <tbody className="divide-y divide-stone-100">
                  {offers.map((o) => (
                    <tr key={o.id}>
                      <td className="py-2 pr-3">{o.company_name}{o.selected_at ? " (selected)" : ""}</td>
                      <td className="pr-3">{o.currency + " " + Number(o.amount).toLocaleString("en-US", { minimumFractionDigits: 2 })}{best.get(o.currency + "|" + o.incoterm) === o.id && offers.length > 1 ? " · lowest" : ""}</td>
                      <td className="pr-3">{o.incoterm}</td>
                      <td className="pr-3">{o.lead_time_days !== null ? o.lead_time_days + " days" : "-"}</td>
                      <td className="pr-3">{o.valid_until ?? "-"}</td>
                      <td className="pr-3">{o.moq ?? "-"}</td>
                      <td>{o.source}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
              <p className="mt-1 text-xs text-stone-500">Prices are compared only within the same currency and Incoterm. Every figure is as entered from the supplier.</p>
            </div>
          )}
          {comparison && (
            <form action={saveOffer} className="grid gap-3 sm:grid-cols-4">
              <input type="hidden" name="inquiry_id" value={id} />
              <label className="sm:col-span-2"><span className={LABEL}>Supplier</span>
                <select name="supplier_id" className={INPUT + " w-full"} required>
                  <option value="">Choose</option>
                  {suppliers.map((s) => <option key={s.id} value={s.id}>{s.company_name}</option>)}
                </select></label>
              <label><span className={LABEL}>Currency</span><input name="currency" defaultValue="USD" maxLength={3} className={INPUT + " w-full"} required /></label>
              <label><span className={LABEL}>Amount quoted</span><input name="amount" type="number" step="0.01" min="0.01" className={INPUT + " w-full"} required /></label>
              <label><span className={LABEL}>Incoterm</span><select name="incoterm" className={INPUT + " w-full"} required>{INCOTERMS.map((t) => <option key={t}>{t}</option>)}</select></label>
              <label><span className={LABEL}>Lead time (days)</span><input name="lead_time_days" type="number" min="0" max="365" className={INPUT + " w-full"} /></label>
              <label><span className={LABEL}>Valid until</span><input name="valid_until" type="date" className={INPUT + " w-full"} /></label>
              <label><span className={LABEL}>Received by</span><select name="source" className={INPUT + " w-full"}>{OFFER_SOURCES.map((t) => <option key={t}>{t}</option>)}</select></label>
              <label className="sm:col-span-2"><span className={LABEL}>MOQ</span><input name="moq" className={INPUT + " w-full"} /></label>
              <label className="sm:col-span-2"><span className={LABEL}>Notes</span><input name="notes" className={INPUT + " w-full"} /></label>
              <div className="sm:col-span-4"><button className={BUTTON}>Record offer</button></div>
            </form>
          )}
          {ordering && ["quoted", "Marked Up & Ready"].includes(inq.status) && (
            <form action={createOrder} className="mt-4 flex flex-wrap items-end gap-3 border-t border-stone-100 pt-4">
              <input type="hidden" name="inquiry_id" value={id} />
              <label><span className={LABEL}>Supplier offer</span>
                <select name="offer_id" className={INPUT}>
                  <option value="">None selected yet</option>
                  {offers.map((o) => <option key={o.id} value={o.id}>{o.company_name + " · " + o.currency + " " + o.amount + " " + o.incoterm}</option>)}
                </select></label>
              <label className="flex items-center gap-2 text-sm"><input type="checkbox" name="deposit_confirmed" value="1" required /> Buyer accepted and the deposit is received</label>
              <button className={BUTTON}>Create order (admin)</button>
            </form>
          )}
        </Card>
      )}
    </div>
  );
}
