import type { Metadata } from "next";
import { requireUser } from "@/auth";
import { safeQuery } from "@/lib/db";
import { DataTable, DbNotice, PageHeader, formatCell, type Column } from "@/components/DataTable";

export const metadata: Metadata = { title: "Overview" };

type Stats = {
  suppliers: number;
  buyers: number;
  open_inquiries: number;
  overdue_inquiries: number;
  active_orders: number;
};

const recentColumns: Column[] = [
  { key: "reference", label: "Reference" },
  { key: "buyer", label: "Buyer" },
  { key: "category", label: "Category" },
  { key: "status", label: "Status" },
  { key: "sla_deadline", label: "SLA deadline", render: (row) => formatCell(row.sla_deadline) },
];

export default async function DashboardPage() {
  const user = await requireUser();
  const stats = await safeQuery<Stats>(
    "SELECT (SELECT count(*) FROM suppliers WHERE status = 'active')::int AS suppliers, " +
      "(SELECT count(*) FROM buyers)::int AS buyers, " +
      "(SELECT count(*) FROM inquiries WHERE status NOT IN ('won', 'lost', 'closed'))::int AS open_inquiries, " +
      "(SELECT count(*) FROM inquiries WHERE status NOT IN ('won', 'lost', 'closed') AND sla_deadline < now())::int AS overdue_inquiries, " +
      "(SELECT count(*) FROM orders WHERE shipment_stage <> 'Delivered')::int AS active_orders",
  );
  const recent = await safeQuery(
    "SELECT i.id, i.reference, b.company_name AS buyer, i.category, i.status, i.sla_deadline " +
      "FROM inquiries i LEFT JOIN buyers b ON b.id = i.buyer_id ORDER BY i.created_at DESC LIMIT 8",
  );
  const s = stats.rows[0];

  const cards = [
    { label: "Open inquiries", value: s?.open_inquiries },
    { label: "Past 48h SLA", value: s?.overdue_inquiries },
    { label: "Active orders", value: s?.active_orders },
    { label: "Buyers", value: s?.buyers },
    { label: "Active suppliers", value: s?.suppliers },
  ];

  return (
    <div className="space-y-8">
      <PageHeader
        title={"Welcome" + (user.name ? ", " + user.name : "")}
        description="Egypt-to-Maldives sourcing at a glance."
      />

      {stats.error ? (
        <DbNotice error={stats.error} />
      ) : (
        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
          {cards.map((card) => (
            <div key={card.label} className="rounded-xl border border-stone-200 bg-white p-5 shadow-sm">
              <p className="text-xs font-semibold uppercase tracking-wide text-stone-500">{card.label}</p>
              <p className="mt-2 font-serif text-3xl text-nile-900">{card.value ?? 0}</p>
            </div>
          ))}
        </div>
      )}

      <section className="space-y-3">
        <h2 className="font-serif text-lg text-nile-900">Latest inquiries</h2>
        <DataTable columns={recentColumns} rows={recent.rows} error={recent.error} empty="No inquiries yet." />
      </section>
    </div>
  );
}
