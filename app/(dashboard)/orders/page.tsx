import type { Metadata } from "next";
import { requireUser } from "@/auth";
import { safeQuery } from "@/lib/db";
import { DataTable, PageHeader, formatCell, type Column } from "@/components/DataTable";
import { FilterBar } from "@/components/Filters";
import { AlertBar, FlowMap, LedgerSection, PulseGrid, days, share } from "@/components/PageHierarchy";
import { ALERT_TEXT, ORDER_ETA_ISSUE, loadOrderPulse } from "@/lib/entity-pulse";
import { ORDER_STAGES } from "@/lib/orders";
import { formatMoney } from "@/lib/quote";
import { dateOnly, daysFromToday, likePattern, param, type SearchParams } from "@/lib/crm";

export const metadata: Metadata = { title: "Orders" };

const columns: Column[] = [
  { key: "reference", label: "Reference", render: (row) => <span className="font-medium text-nile-700">{formatCell(row.reference ?? `#${String(row.id)}`)}</span> },
  { key: "buyer", label: "Buyer" },
  {
    key: "supplier",
    label: "Supplier",
    render: (row) => (row.supplier ? formatCell(row.supplier) : <span className="font-medium text-red-700">Missing</span>),
  },
  { key: "shipment_stage", label: "Stage" },
  { key: "value_usd", label: "Value (USD)" },
  {
    key: "eta",
    label: "ETA",
    render: (row) => {
      if (!row.eta) return row.shipment_stage === "Delivered" ? "—" : <span className="font-medium text-red-700">Missing</span>;
      const late = row.shipment_stage !== "Delivered" && (daysFromToday(row.eta) ?? 0) < 0;
      return <span className={late ? "font-medium text-red-700" : undefined}>{dateOnly(row.eta) + (late ? " · overdue" : "")}</span>;
    },
  },
];

export default async function OrdersPage({ searchParams }: { searchParams: Promise<SearchParams> }) {
  await requireUser();
  const sp = await searchParams;
  const q = param(sp, "q");
  const stageParam = param(sp, "stage", 40);
  const stage = stageParam === "active" || ORDER_STAGES.includes(stageParam) ? stageParam : "";
  const issueParam = param(sp, "issue", 20);
  const issue = issueParam === "missing" || issueParam === "eta" ? issueParam : "";
  const live = param(sp, "live", 2) === "1" ? "1" : "";

  const where: string[] = [];
  const values: unknown[] = [];
  if (q) {
    values.push(likePattern(q));
    const n = values.length;
    where.push(`(o.reference ILIKE $${n} OR b.company_name ILIKE $${n} OR s.company_name ILIKE $${n})`);
  }
  if (stage === "active") where.push("o.shipment_stage <> 'Delivered'");
  else if (stage) {
    values.push(stage);
    where.push(`o.shipment_stage = $${values.length}`);
  }
  if (issue === "missing") where.push("o.shipment_stage <> 'Delivered' AND (o.supplier_id IS NULL OR o.eta IS NULL OR o.eta < current_date)");
  else if (issue === "eta") where.push(ORDER_ETA_ISSUE);
  if (live) where.push("NOT o.is_test");

  const [{ rows, error }, pulse] = await Promise.all([
    safeQuery(
      "SELECT o.id, o.reference, b.company_name AS buyer, s.company_name AS supplier, o.shipment_stage, o.value_usd, o.eta " +
        "FROM orders o LEFT JOIN buyers b ON b.id = o.buyer_id LEFT JOIN suppliers s ON s.id = o.supplier_id " +
        (where.length ? "WHERE " + where.join(" AND ") + " " : "") +
        "ORDER BY o.created_at DESC LIMIT 200",
      values,
    ),
    loadOrderPulse(),
  ]);
  const p = pulse.pulse;

  return (
    <div className="space-y-6">
      <PageHeader title="Orders" description="Purchase orders from deposit to delivery." />
      <AlertBar count={p ? p.eta_issues : null} text={ALERT_TEXT.orders(p?.eta_issues ?? 0)} href="/orders?issue=eta&live=1" error={pulse.error} />
      <PulseGrid
        label="Order pulse"
        items={[
          {
            label: "Active orders",
            value: p ? String(p.active) : null,
            sub: p ? `${p.no_supplier} without a supplier` : "Could not read orders",
            href: "/orders?stage=active&live=1",
            tone: p && p.no_supplier > 0 ? "alert" : "neutral",
          },
          {
            label: "Open order value (USD)",
            value: p && p.open_valued > 0 && p.open_value !== null ? "$" + formatMoney(p.open_value) : null,
            sub: p ? `${p.open_valued} of ${p.active} active orders have a value recorded` : "Could not read orders",
            href: "/orders?stage=active&live=1",
          },
          {
            label: "On-time delivery",
            value: p ? share(p.on_time, p.delivered_timed) : null,
            sub:
              p && p.delivered_timed > 0
                ? `${p.on_time} of ${p.delivered_timed} delivered orders arrived by their ETA`
                : "Needs delivered orders with both an ETA and a delivery date",
            href: "/orders?stage=Delivered&live=1",
          },
          {
            label: "Order to delivery",
            value: p && p.avg_days_n > 0 ? days(p.avg_days) : null,
            sub: p && p.avg_days_n > 0 ? `Average over ${p.avg_days_n} delivered ${p.avg_days_n === 1 ? "order" : "orders"}` : "No order has a delivery date yet",
            href: "/orders?stage=Delivered&live=1",
          },
        ]}
      />
      <FlowMap
        id="order-flow"
        title="Flow"
        subtitle="Live orders at each shipment stage. Click a stage to open its orders."
        error={pulse.stagesError}
        steps={ORDER_STAGES.map((s) => ({
          label: s,
          count: pulse.stages.get(s) ?? 0,
          href: `/orders?stage=${encodeURIComponent(s)}&live=1`,
          tone: s === "Delivered" ? "done" : undefined,
        }))}
      />
      <LedgerSection subtitle="Search and filter every order. Click a row to open it.">
        <FilterBar
          action="/orders"
          q={q}
          placeholder="Order reference, buyer or supplier"
          count={error ? undefined : rows.length}
          selects={[
            {
              name: "stage",
              label: "Stage",
              value: stage,
              options: [{ value: "active", label: "All active" }, ...ORDER_STAGES.map((s) => ({ value: s, label: s }))],
            },
            {
              name: "issue",
              label: "Issues",
              value: issue,
              options: [
                { value: "eta", label: "Overdue or missing an ETA" },
                { value: "missing", label: "Missing supplier or ETA, or late" },
              ],
            },
            { name: "live", label: "Records", value: live, options: [{ value: "1", label: "Live only (no test records)" }] },
          ]}
        />
        <DataTable columns={columns} rows={rows} error={error} empty="No orders match these filters." rowHref={(row) => `/orders/${String(row.id)}`} />
      </LedgerSection>
    </div>
  );
}
