import Link from "next/link";
import { query } from "@/lib/db";
import { openAlerts, workflowEnabled } from "@/lib/workflows";

// Dashboard strip: live 24 h / 48 h SLA counts and the open stored alerts (workflows 2 and 9).
export async function SlaBanner() {
  if (!(await workflowEnabled("sla_tracking")) && !(await workflowEnabled("compliance_alerts"))) return null;
  let counts = { h24: 0, h48: 0 };
  try {
    counts = (await query<{ h24: number; h48: number }>(
      "SELECT count(*) FILTER (WHERE status = 'new' AND first_response_deadline < now())::int AS h24, " +
        "count(*) FILTER (WHERE status IN ('new', 'awaiting_supplier_pricing', 'quoting') AND sla_deadline < now())::int AS h48 FROM inquiries WHERE NOT is_test",
    ))[0];
  } catch {
    return null;
  }
  const alerts = (await openAlerts()).filter((a) => !a.is_test && !a.acknowledged_at);
  const red = counts.h24 + counts.h48 + alerts.length > 0;
  return (
    <section className={"rounded-xl border p-4 text-sm shadow-sm " + (red ? "border-red-300 bg-red-50" : "border-stone-200 bg-white")} aria-label="SLA alerts">
      <div className="flex flex-wrap items-center gap-4">
        <span><strong>{counts.h24}</strong> inquiry(ies) past the 24 h first-response SLA</span>
        <span><strong>{counts.h48}</strong> past the 48 h quote SLA</span>
        <span><strong>{alerts.length}</strong> open alert(s)</span>
        <Link href="/workflows#alerts" className="font-medium text-nile-700 underline">Open alerts</Link>
      </div>
      {alerts.length > 0 && (
        <ul className="mt-2 list-disc pl-5">
          {alerts.slice(0, 6).map((a) => <li key={a.id}>{a.href ? <Link href={a.href} className="underline">{a.detail}</Link> : a.detail}</li>)}
        </ul>
      )}
    </section>
  );
}
