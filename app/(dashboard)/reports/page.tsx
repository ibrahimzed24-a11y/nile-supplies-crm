import type { Metadata } from "next";
import Link from "next/link";
import { getAdmin, requireUser } from "@/auth";
import { safeQuery } from "@/lib/db";
import { formatMoney } from "@/lib/quote";
import { ACTIONS, STAGES, isStage, loadActionItems, loadOpenActions, loadPipelineHealth, loadTiles, topShare } from "@/lib/reports";
import { Card, Notice } from "@/components/Attachments";
import { DbNotice, PageHeader } from "@/components/DataTable";
import { Badge } from "@/components/Filters";
import { ActionButton } from "@/components/ActionButton";
import { completeAction, queueAction, runSelfTest } from "./actions";

export const metadata: Metadata = { title: "Reports & Actions" };
export const dynamic = "force-dynamic";

const BUTTON = "rounded-md bg-nile-900 px-3 py-1.5 text-sm font-medium text-white hover:bg-nile-700";
const BUTTON_LIGHT = "rounded-md border border-stone-300 bg-white px-3 py-1.5 text-sm font-medium text-stone-700 hover:border-nile-700";

type Log = { id: string; outcome: string; detail: string | null; created_by: string | null; created_at: string };

function waited(hours: number, estimated: boolean) {
  const h = Math.max(0, Math.floor(hours));
  return (estimated ? "≥ " : "") + Math.floor(h / 24) + " d " + (h % 24) + " h";
}

function Tile({ label, value, note, tone }: { label: string; value: string; note: string; tone: "red" | "amber" | "green" | "stone" }) {
  const ring = { red: "border-red-300 bg-red-50", amber: "border-amber-300 bg-amber-50", green: "border-emerald-300 bg-emerald-50", stone: "border-stone-200 bg-white" }[tone];
  return (
    <div className={"rounded-lg border p-4 " + ring}>
      <p className="text-xs font-semibold uppercase tracking-wide text-stone-500">{label}</p>
      <p className="mt-1 text-3xl font-semibold text-stone-900">{value}</p>
      <p className="mt-1 text-sm text-stone-600">{note}</p>
    </div>
  );
}

export default async function ReportsPage({
  searchParams,
}: {
  searchParams: Promise<Record<string, string | string[] | undefined>>;
}) {
  const raw = await searchParams;
  const sp: Record<string, string | undefined> = Object.fromEntries(
    Object.entries(raw).map(([k, v]) => [k, Array.isArray(v) ? v[0] : v]),
  );
  await requireUser();
  const admin = await getAdmin();
  // Test records are shown only to an admin who asks for them; everyone else sees live data.
  const isTest = Boolean(admin) && sp.test === "1";
  const stageFilter = sp.stage && isStage(sp.stage) ? sp.stage : "";

  const [items, tiles, health, open, log] = await Promise.all([
    loadActionItems(isTest),
    loadTiles(isTest),
    loadPipelineHealth(isTest),
    loadOpenActions(isTest),
    admin
      ? safeQuery<Log>(
          "SELECT id::text AS id, outcome, detail, created_by, to_char(created_at, 'YYYY-MM-DD HH24:MI') AS created_at FROM crm_workflow_log WHERE workflow = 'reports' ORDER BY id DESC LIMIT 15",
        )
      : Promise.resolve({ rows: [] as Log[], error: null }),
  ]);
  const migrationMissing = Boolean(open.error && open.error.includes("crm_report_actions"));
  const openBy = new Map(open.rows.map((o) => [o.entity_type + ":" + o.entity_id + ":" + o.action, o]));
  const rows = stageFilter ? items.rows.filter((r) => r.stage === stageFilter) : items.rows;
  const t = tiles.rows[0];
  const h = health.health;
  const share = topShare(health.revenue.map((r) => r.total));
  const top3 = health.revenue.slice(0, 3);
  const [passed, failed] = (sp.selftest ?? "").split("-");
  const hidden = (
    <>
      {isTest && <input type="hidden" name="test" value="1" />}
      {stageFilter && <input type="hidden" name="stage_filter" value={stageFilter} />}
    </>
  );
  const link = (stage: string) => "/reports?" + new URLSearchParams({ ...(isTest ? { test: "1" } : {}), ...(stage ? { stage } : {}) }).toString() + "#actions";
  const pct = (n: number, d: number) => (d > 0 ? Math.round((n / d) * 1000) / 10 + "%" : "—");

  return (
    <div className="space-y-6">
      <PageHeader
        title="Reports & Actions"
        description="What needs doing next, longest wait first. Buttons record an internal task on the record; nothing is emailed or messaged from this page."
      />
      {isTest && <Notice tone="success">Showing TEST records only. Real records are hidden in this view.</Notice>}
      {sp.queued && <Notice tone="success">{"Task queued for " + sp.queued + ". Nothing was sent; open the record to do the work."}</Notice>}
      {sp.done && <Notice tone="success">Task marked done.</Notice>}
      {sp.dup && <Notice tone="error">{"Already handled: " + sp.dup + " has this task open or it was closed already. Nothing new was added."}</Notice>}
      {sp.stale && <Notice tone="error">That record has moved on since the page loaded, so its next step changed. The table below is up to date.</Notice>}
      {sp.denied && <Notice tone="error">Only an admin can do this. Ask an admin to verify deposits or run tests.</Notice>}
      {sp.error && <Notice tone="error">{sp.error}</Notice>}
      {migrationMissing && <Notice tone="error">Action buttons are off until database migration 008 (crm_report_actions) is run.</Notice>}
      {(items.error || tiles.error) && <DbNotice error={items.error ?? tiles.error ?? ""} />}

      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <Tile label="Critical" tone={t && t.critical > 0 ? "red" : "stone"} value={t ? String(t.critical) : "—"} note="Inquiries past the 48 h SLA with no quote sent" />
        <Tile label="Pending" tone={t && t.pending > 0 ? "amber" : "stone"} value={t ? String(t.pending) : "—"} note="Being sourced with no supplier price recorded" />
        <Tile label="Milestones" tone={t && t.due_today > 0 ? "green" : "stone"} value={t ? String(t.due_today) : "—"} note="Open orders with an ETA of today (Cairo)" />
        <Tile label="Finance" tone="stone" value="—" note="Not tracked: the CRM has no commission or payment records yet." />
      </div>

      <Card title="Action Center" id="actions">
        <div className="mb-3 flex flex-wrap gap-2 text-sm">
          {["", ...STAGES].map((s) => (
            <Link key={s || "all"} href={link(s)} className={"rounded-full border px-3 py-1 " + (s === stageFilter ? "border-nile-900 bg-nile-900 text-white" : "border-stone-300 text-stone-700 hover:border-nile-700")}>
              {(s || "All") + " (" + (s ? items.rows.filter((r) => r.stage === s).length : items.rows.length) + ")"}
            </Link>
          ))}
        </div>
        {!items.error && rows.length === 0 ? (
          <p className="py-8 text-center text-sm text-stone-500">
            {stageFilter ? "Nothing at " + stageFilter + " needs an action right now." : "Nothing needs an action right now."}
          </p>
        ) : (
          <div className="overflow-x-auto">
            <table className="min-w-full text-sm">
              <thead className="border-b border-stone-200 text-left text-xs uppercase tracking-wide text-stone-500">
                <tr>
                  <th className="py-2 pr-4">Entity</th>
                  <th className="py-2 pr-4">Current Status</th>
                  <th className="py-2 pr-4">The Next Step (Required Action)</th>
                  <th className="py-2 pr-4">Days in Status</th>
                  <th className="py-2">Action Button</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-stone-100">
                {rows.map((r) => {
                  const def = ACTIONS[r.action];
                  const task = openBy.get(r.entity_type + ":" + r.entity_id + ":" + r.action);
                  const href = "/" + (r.entity_type === "inquiry" ? "inquiries" : "orders") + "/" + r.entity_id + def.anchor;
                  const locked = def.adminOnly && !admin;
                  return (
                    <tr key={r.entity_type + r.entity_id} className="align-top">
                      <td className="py-2 pr-4">
                        <Link href={href} className="font-medium text-nile-900 hover:underline">{r.reference}</Link>
                        <div className="text-xs text-stone-500">{[r.entity_type === "inquiry" ? "Inquiry" : "Order", r.party, r.detail].filter(Boolean).join(" · ")}</div>
                      </td>
                      <td className="py-2 pr-4">
                        <Badge tone={r.stage === "Sourcing" ? "red" : r.stage === "New" ? "amber" : r.stage === "Shipped" ? "green" : "stone"}>{r.stage}</Badge>
                        <div className="mt-1 text-xs text-stone-500">{r.raw_status}</div>
                      </td>
                      <td className="py-2 pr-4">{def.step}</td>
                      <td className="py-2 pr-4 tabular-nums" title={r.since_estimated ? "Exact start not recorded: measured from the last known change" : undefined}>
                        {waited(r.hours, r.since_estimated)}
                      </td>
                      <td className="py-2">
                        {task ? (
                          <form action={completeAction} className="flex items-center gap-2">
                            {hidden}
                            <input type="hidden" name="task_id" value={task.id} />
                            <span className="text-xs text-stone-500">{def.label + " queued"}</span>
                            <ActionButton className={BUTTON_LIGHT} pendingText="Saving…">Mark done</ActionButton>
                          </form>
                        ) : locked ? (
                          <button type="button" disabled className={BUTTON_LIGHT + " cursor-not-allowed opacity-60"} title="Admin only">
                            {def.label + " (admin only)"}
                          </button>
                        ) : migrationMissing ? (
                          <button type="button" disabled className={BUTTON + " cursor-not-allowed opacity-60"}>{def.label}</button>
                        ) : (
                          <form action={queueAction}>
                            {hidden}
                            <input type="hidden" name="entity_type" value={r.entity_type} />
                            <input type="hidden" name="entity_id" value={r.entity_id} />
                            <input type="hidden" name="action" value={r.action} />
                            <ActionButton className={BUTTON} pendingText="Queuing…">{def.label}</ActionButton>
                          </form>
                        )}
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )}
        <p className="mt-3 text-xs text-stone-500">
          {items.waiting > 0 ? items.waiting + " sourcing inquiries are still inside 48 h and need no follow-up yet. " : ""}
          ≥ means the exact start of the status was not recorded, so the wait is at least that long.
        </p>
      </Card>

      <Card title="Pipeline Health" id="health">
        {health.error ? (
          <DbNotice error={health.error} />
        ) : (
          <div className="grid gap-4 sm:grid-cols-3">
            <Tile
              label="Average quote completion"
              tone="stone"
              value={h && h.avg_quote_hours !== null ? Math.round(h.avg_quote_hours * 10) / 10 + " h" : "—"}
              note={h && h.quoted > 0 ? "Inquiry to first buyer quote, over " + h.quoted + " quoted inquiries" : "No quotes sent yet"}
            />
            <Tile
              label="Inquiry to order"
              tone="stone"
              value={h ? pct(h.converted, h.inquiries) : "—"}
              note={h ? h.converted + " of " + h.inquiries + " inquiries have an order linked" : "No data"}
            />
            <Tile
              label="Revenue from top 3 resorts"
              tone="stone"
              value={share.share === null ? "—" : Math.round(share.share * 1000) / 10 + "%"}
              note={
                share.share === null
                  ? "No order values recorded yet"
                  : top3.map((b) => b.buyer).join(", ") + " · " + formatMoney(share.top) + " of " + formatMoney(share.total) +
                    (h && h.orders_without_value > 0 ? " · " + h.orders_without_value + " orders have no value and are left out" : "")
              }
            />
          </div>
        )}
      </Card>

      {admin && (
        <Card title="Testing (admin)" id="tests">
          {sp.selftest && (
            <Notice tone={failed === "0" ? "success" : "error"}>{"Self-test: " + passed + " passed, " + failed + " failed. Test records were removed again."}</Notice>
          )}
          <div className="flex flex-wrap items-center gap-3">
            <form action={runSelfTest}>
              {hidden}
              <ActionButton className={BUTTON} pendingText="Running…">Run self-test</ActionButton>
            </form>
            <Link href={isTest ? "/reports" : "/reports?test=1"} className={BUTTON_LIGHT}>
              {isTest ? "Show live records" : "Show test records"}
            </Link>
            <span className="text-xs text-stone-500">The self-test checks every rule on its own test records and deletes them afterwards. Nothing is sent.</span>
          </div>
          {log.rows.length > 0 && (
            <ul className="mt-4 divide-y divide-stone-100 text-sm">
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
      )}
    </div>
  );
}
