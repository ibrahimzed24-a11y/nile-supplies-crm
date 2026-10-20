import type { Metadata } from "next";
import Link from "next/link";
import { getAdmin } from "@/auth";
import { safeQuery } from "@/lib/db";
import { testModeOn } from "@/lib/testmode";
import { WORKFLOWS, openAlerts } from "@/lib/workflows";
import { Card, Notice } from "@/components/Attachments";
import { DbNotice, PageHeader } from "@/components/DataTable";
import { Badge } from "@/components/Filters";
import { acknowledgeAlert, purgeTests, refreshAlertsNow, runWorkflowSelfTest, toggleWorkflow } from "./actions";

export const metadata: Metadata = { title: "Workflows" };
export const dynamic = "force-dynamic";

const BUTTON = "rounded-md bg-nile-900 px-3 py-1.5 text-sm font-medium text-white hover:bg-nile-700";
const BUTTON_LIGHT = "rounded-md border border-stone-300 bg-white px-3 py-1.5 text-sm font-medium text-stone-700 hover:border-nile-700";

type Wf = { key: string; enabled: boolean; activated_at: string | null; activated_by: string | null };
type Log = { id: string; workflow: string; outcome: string; detail: string | null; is_test: boolean; created_by: string | null; created_at: string };

export default async function WorkflowsPage({
  searchParams,
}: {
  searchParams: Promise<Record<string, string | string[] | undefined>>;
}) {
  const raw = await searchParams;
  const sp: Record<string, string | undefined> = Object.fromEntries(
    Object.entries(raw).map(([k, v]) => [k, Array.isArray(v) ? v[0] : v]),
  );
  const admin = await getAdmin();
  const [wf, log, tests, alerts] = await Promise.all([
    safeQuery<Wf>("SELECT key, enabled, activated_at::text AS activated_at, activated_by FROM crm_workflows"),
    safeQuery<Log>(
      "SELECT id::text AS id, workflow, outcome, detail, is_test, created_by, to_char(created_at, 'YYYY-MM-DD HH24:MI') AS created_at FROM crm_workflow_log ORDER BY id DESC LIMIT 60",
    ),
    safeQuery<{ n: number }>(
      "SELECT ((SELECT count(*) FROM inquiries WHERE is_test) + (SELECT count(*) FROM orders WHERE is_test) + (SELECT count(*) FROM buyers WHERE is_test) + (SELECT count(*) FROM suppliers WHERE is_test))::int AS n",
    ),
    openAlerts(),
  ]);
  const state = new Map(wf.rows.map((w) => [w.key, w]));
  const testMode = testModeOn();
  const [passed, failed] = (sp.selftest ?? "").split("-");

  return (
    <div className="space-y-6">
      <PageHeader
        title="Workflows"
        description="Switch each CRM workflow on after its self-test passes. Test records are isolated and never emailed."
      />
      {wf.error && <DbNotice error={wf.error} />}
      {sp.error && <Notice tone="error">{sp.error}</Notice>}
      {sp.selftest && (
        <Notice tone={failed === "0" ? "success" : "error"}>{"Self-test finished: " + passed + " passed, " + failed + " failed. Details in the log below."}</Notice>
      )}
      {sp.purged && <Notice tone="success">Test records removed. Real records were not touched.</Notice>}
      {sp.saved && <Notice tone="success">Workflow updated.</Notice>}

      <Card title="Mode">
        <p className="text-sm text-stone-700">
          {testMode
            ? "Test mode is ON in this deployment: no email is sent to anyone."
            : "Live mode: emails go out for real records. Test records (addresses on example.test and other reserved test domains) are never emailed."}
        </p>
        <p className="mt-1 text-sm text-stone-500">{"Isolated test records on file: " + (tests.rows[0]?.n ?? 0)}</p>
        {admin && (
          <div className="mt-3 flex flex-wrap gap-2">
            <form action={runWorkflowSelfTest}><button className={BUTTON}>Run self-test on test records</button></form>
            <form action={purgeTests}><button className={BUTTON_LIGHT}>Remove test records</button></form>
          </div>
        )}
      </Card>

      <Card title="Workflows">
        <ul className="divide-y divide-stone-100">
          {WORKFLOWS.map((w, i) => {
            const s = state.get(w.key);
            return (
              <li key={w.key} className="flex flex-wrap items-center justify-between gap-3 py-3">
                <div>
                  <p className="text-sm font-medium text-stone-900">{i + 1 + ". " + w.label}</p>
                  <p className="text-xs text-stone-500">
                    {s?.enabled && s.activated_at ? "Active since " + s.activated_at.slice(0, 16) + (s.activated_by ? " by " + s.activated_by : "") : "Not active"}
                  </p>
                </div>
                <div className="flex items-center gap-3">
                  <Badge tone={s?.enabled ? "green" : "stone"}>{s?.enabled ? "Active" : "Off"}</Badge>
                  {admin && (
                    <form action={toggleWorkflow}>
                      <input type="hidden" name="key" value={w.key} />
                      <input type="hidden" name="enabled" value={s?.enabled ? "0" : "1"} />
                      <button className={s?.enabled ? BUTTON_LIGHT : BUTTON}>{s?.enabled ? "Deactivate" : "Activate"}</button>
                    </form>
                  )}
                </div>
              </li>
            );
          })}
        </ul>
      </Card>

      <Card title={"Open alerts (" + alerts.length + ")"} id="alerts">
        <form action={refreshAlertsNow} className="mb-3"><button className={BUTTON_LIGHT}>Refresh alerts now</button></form>
        {alerts.length === 0 ? (
          <p className="text-sm text-stone-500">No open alerts.</p>
        ) : (
          <ul className="divide-y divide-stone-100">
            {alerts.map((a) => (
              <li key={a.id} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                <span>
                  <Badge tone={a.kind.startsWith("sla") || a.kind === "cert_expired" || a.kind === "temperature_excursion" ? "red" : "amber"}>{a.kind}</Badge>{" "}
                  {a.href ? <Link className="text-nile-700 underline" href={a.href}>{a.detail}</Link> : a.detail}
                  {a.is_test ? " (test)" : ""}
                </span>
                {a.acknowledged_at ? (
                  <span className="text-xs text-stone-500">Acknowledged</span>
                ) : (
                  <form action={acknowledgeAlert}>
                    <input type="hidden" name="id" value={a.id} />
                    <button className={BUTTON_LIGHT}>Acknowledge</button>
                  </form>
                )}
              </li>
            ))}
          </ul>
        )}
      </Card>

      <Card title="Workflow log" id="log">
        {log.error && <DbNotice error={log.error} />}
        <div className="overflow-x-auto">
          <table className="min-w-full text-left text-sm">
            <thead className="text-xs uppercase tracking-wide text-stone-500">
              <tr><th className="py-2 pr-3">Time (UTC)</th><th className="pr-3">Workflow</th><th className="pr-3">Result</th><th className="pr-3">Detail</th><th>By</th></tr>
            </thead>
            <tbody className="divide-y divide-stone-100">
              {log.rows.map((l) => (
                <tr key={l.id}>
                  <td className="whitespace-nowrap py-2 pr-3 text-stone-500">{l.created_at}</td>
                  <td className="pr-3">{l.workflow}</td>
                  <td className="pr-3"><Badge tone={l.outcome === "ok" ? "green" : l.outcome === "failed" ? "red" : "stone"}>{l.outcome + (l.is_test ? " · test" : "")}</Badge></td>
                  <td className="pr-3 text-stone-700">{l.detail}</td>
                  <td className="text-stone-500">{l.created_by}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </Card>
    </div>
  );
}
