import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { getAdmin } from "@/auth";
import { safeQuery } from "@/lib/db";
import { Card, Notice } from "@/components/Attachments";
import { DbNotice, PageHeader } from "@/components/DataTable";
import { Badge } from "@/components/Filters";
import { ActionButton } from "@/components/ActionButton";
import { runSelfTest } from "../reports/actions";

// Diagnostics for Executive Pulse and Reports & Actions. Admin only and not in the navigation:
// staff get a 404. Kept off /reports so the business view shows no test controls or logs.

export const metadata: Metadata = { title: "Diagnostics", robots: { index: false, follow: false } };
export const dynamic = "force-dynamic";

const BUTTON = "rounded-md bg-nile-900 px-3 py-1.5 text-sm font-medium text-white hover:bg-nile-700";
const BUTTON_LIGHT = "rounded-md border border-stone-300 bg-white px-3 py-1.5 text-sm font-medium text-stone-700 hover:border-nile-700";

type Log = { id: string; outcome: string; detail: string | null; created_by: string | null; created_at: string };

export default async function DebugPage({
  searchParams,
}: {
  searchParams: Promise<Record<string, string | string[] | undefined>>;
}) {
  const admin = await getAdmin();
  if (!admin) notFound();
  const raw = await searchParams;
  const selftest = typeof raw.selftest === "string" ? raw.selftest : "";
  const [passed, failed] = selftest.split("-");
  const log = await safeQuery<Log>(
    "SELECT id::text AS id, outcome, detail, created_by, to_char(created_at, 'YYYY-MM-DD HH24:MI') AS created_at FROM crm_workflow_log WHERE workflow = 'reports' ORDER BY id DESC LIMIT 25",
  );

  return (
    <div className="space-y-6">
      <PageHeader title="Diagnostics" description="Admin only. Self-test and activity log for Executive Pulse and the Action View." />
      {raw.denied && <Notice tone="error">Only an admin can run the self-test.</Notice>}
      {selftest && (
        <Notice tone={failed === "0" ? "success" : "error"}>{"Self-test: " + passed + " passed, " + failed + " failed. Test records were removed again."}</Notice>
      )}
      <Card title="Self-test" id="tests">
        <div className="flex flex-wrap items-center gap-3">
          <form action={runSelfTest}>
            <ActionButton className={BUTTON} pendingText="Running…">Run self-test</ActionButton>
          </form>
          <Link href="/reports?test=1" className={BUTTON_LIGHT}>Show test records</Link>
          <Link href="/reports" className={BUTTON_LIGHT}>Back to Executive Pulse</Link>
        </div>
        <p className="text-xs text-stone-500">The self-test checks every rule and metric on its own test records and deletes them afterwards. Nothing is sent.</p>
      </Card>
      <Card title="Activity log" id="log">
        {log.error ? (
          <DbNotice error={log.error} />
        ) : log.rows.length === 0 ? (
          <p className="text-sm text-stone-500">No entries yet.</p>
        ) : (
          <ul className="divide-y divide-stone-100 text-sm">
            {log.rows.map((l) => (
              <li key={l.id} className="py-2">
                <Badge tone={l.outcome === "ok" ? "green" : l.outcome === "failed" ? "red" : "stone"}>{l.outcome}</Badge>{" "}
                <span className="text-stone-500">{l.created_at + " · " + (l.created_by ?? "")}</span>
                <div className="text-stone-700">{l.detail}</div>
              </li>
            ))}
          </ul>
        )}
      </Card>
    </div>
  );
}
