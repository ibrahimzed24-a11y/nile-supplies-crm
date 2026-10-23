import type { Metadata } from "next";
import type { ReactNode } from "react";
import Link from "next/link";
import { getAdmin, requireUser } from "@/auth";
import { hours } from "@/lib/crm";
import { formatMoney, formatQuantity } from "@/lib/quote";
import { ACTIONS, STAGES, isStage, loadActionItems, loadOpenActions, loadPipelineHealth, loadTiles, topShare } from "@/lib/reports";
import { MIN_TREND_SAMPLE, TREND_WINDOW_DAYS, demandInsight, funnelInsight, funnelSteps, loadPulse, ratio, trendOf, type Trend } from "@/lib/pulse";
import { Notice } from "@/components/Attachments";
import { DbNotice } from "@/components/DataTable";
import { Badge } from "@/components/Filters";
import { ActionButton } from "@/components/ActionButton";
import { completeAction, queueAction } from "./actions";

export const metadata: Metadata = { title: "Executive Pulse" };
export const dynamic = "force-dynamic";

// Palette: light gray page, white cards, Nile Green, Warning Orange and Deep Blue.
const GREEN = "#1F7A4D";
const ORANGE = "#E8742C";
const BLUE = "#1E3A8A";
const CARD = "rounded-2xl bg-white p-5 shadow-[0_1px_3px_rgba(16,24,40,0.06),0_6px_16px_rgba(16,24,40,0.04)]";
const FOCUS = "focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#1E3A8A] focus-visible:ring-offset-2";
const BUTTON = "rounded-xl bg-[#1F7A4D] px-3 py-1.5 text-sm font-medium text-white hover:bg-[#17603C] " + FOCUS;
const BUTTON_LIGHT = "rounded-xl border border-gray-200 bg-white px-3 py-1.5 text-sm font-medium text-gray-700 hover:border-[#1F7A4D] " + FOCUS;

const money = (n: number) => "$" + formatMoney(n);
const pct = (v: number | null) => (v === null ? "—" : Math.round(v * 1000) / 10 + "%");

function waited(h: number, estimated: boolean) {
  const n = Math.max(0, Math.floor(h));
  return (estimated ? "≥ " : "") + Math.floor(n / 24) + " d " + (n % 24) + " h";
}

function Section({ id, title, subtitle, children }: { id: string; title: string; subtitle: string; children: ReactNode }) {
  return (
    <section id={id} aria-labelledby={id + "-title"} className="space-y-3">
      <div>
        <h2 id={id + "-title"} className="text-lg font-semibold text-gray-900">{title}</h2>
        <p className="text-sm text-gray-500">{subtitle}</p>
      </div>
      {children}
    </section>
  );
}

// A change against the previous window, or a quiet note when there is not enough history to compare.
function TrendChip({ trend, better, unit }: { trend: Trend | null; better: "lower" | "higher"; unit: "hours" | "points" }) {
  if (!trend) {
    return <p className="mt-3 text-xs text-gray-400">{"Trend shows once each " + TREND_WINDOW_DAYS + "-day window has " + MIN_TREND_SAMPLE + "+ records"}</p>;
  }
  const flat = Math.abs(trend.delta) < (unit === "hours" ? 0.05 : 0.0005);
  const good = flat ? null : better === "lower" ? trend.delta < 0 : trend.delta > 0;
  const size = unit === "hours" ? hours(Math.abs(trend.delta)) : Math.round(Math.abs(trend.delta) * 1000) / 10 + " pts";
  const tone = good === null ? "bg-gray-100 text-gray-600" : good ? "bg-[#1F7A4D]/10 text-[#1F7A4D]" : "bg-[#E8742C]/10 text-[#B4541A]";
  return (
    <p className="mt-3 text-xs text-gray-500">
      <span className={"mr-1.5 inline-flex rounded-full px-2 py-0.5 font-medium " + tone}>{flat ? "No change" : (trend.delta < 0 ? "▼ " : "▲ ") + size}</span>
      {"vs the previous " + TREND_WINDOW_DAYS + " days"}
    </p>
  );
}

function Kpi({ label, value, sub, visual, children, href }: { label: string; value: string; sub: string; visual?: ReactNode; children?: ReactNode; href: string }) {
  return (
    <div className={CARD + " flex flex-col"}>
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0">
          <p className="text-xs font-semibold uppercase tracking-wide text-gray-500">{label}</p>
          <p className="mt-1 truncate text-3xl font-semibold tabular-nums text-gray-900" title={value}>{value}</p>
        </div>
        {visual}
      </div>
      <p className="mt-2 text-sm text-gray-600">{sub}</p>
      {children}
      <Link href={href} className={"mt-auto pt-3 text-xs font-medium text-[#1E3A8A] hover:underline " + FOCUS}>View records →</Link>
    </div>
  );
}

function Ring({ value, color, label }: { value: number | null; color: string; label: string }) {
  const r = 26;
  const c = 2 * Math.PI * r;
  const v = value === null ? 0 : Math.max(0, Math.min(1, value));
  return (
    <svg viewBox="0 0 64 64" className="h-16 w-16 shrink-0" role="img" aria-label={label}>
      <circle cx="32" cy="32" r={r} fill="none" stroke="#EEF0F3" strokeWidth="8" />
      {v > 0 && (
        <circle cx="32" cy="32" r={r} fill="none" stroke={color} strokeWidth="8" strokeLinecap="round" strokeDasharray={v * c + " " + c} transform="rotate(-90 32 32)" />
      )}
    </svg>
  );
}

// Horizontal stacked bar; widths are shares of the given total.
function Stack({ parts, total, label }: { parts: { value: number; color: string }[]; total: number; label: string }) {
  return (
    <div className="mt-3 flex h-2.5 overflow-hidden rounded-full bg-gray-100" role="img" aria-label={label}>
      {total > 0 && parts.map((p, i) => (p.value > 0 ? <div key={i} style={{ width: (p.value / total) * 100 + "%", backgroundColor: p.color }} /> : null))}
    </div>
  );
}

function Legend({ items }: { items: { color: string; text: string }[] }) {
  return (
    <ul className="mt-2 space-y-1 text-xs text-gray-600">
      {items.map((it) => (
        <li key={it.text} className="flex items-center gap-2">
          <span aria-hidden className="h-2 w-2 shrink-0 rounded-full" style={{ backgroundColor: it.color }} />
          <span className="truncate">{it.text}</span>
        </li>
      ))}
    </ul>
  );
}

function BarList({ rows, color, label, empty }: { rows: { name: string; value: number; display: string; note?: string }[]; color: string; label: string; empty: string }) {
  if (rows.length === 0) return <p className="rounded-xl border border-dashed border-gray-200 px-4 py-8 text-center text-sm text-gray-500">{empty}</p>;
  const max = Math.max(...rows.map((r) => r.value), 1);
  return (
    <ul className="space-y-3" aria-label={label}>
      {rows.map((r) => (
        <li key={r.name + r.display}>
          <div className="flex items-baseline justify-between gap-3 text-sm">
            <span className="min-w-0 truncate font-medium text-gray-800" title={r.name}>{r.name}</span>
            <span className="shrink-0 tabular-nums text-gray-600">{r.display}</span>
          </div>
          <div className="mt-1 h-2.5 rounded-full bg-gray-100">
            <div className="h-2.5 rounded-full" style={{ width: Math.max(2, (r.value / max) * 100) + "%", backgroundColor: color }} />
          </div>
          {r.note && <p className="mt-0.5 text-xs text-gray-500">{r.note}</p>}
        </li>
      ))}
    </ul>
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
  const view = sp.view === "action" ? "action" : "business";
  const stageFilter = sp.stage && isStage(sp.stage) ? sp.stage : "";

  const [items, tiles, health, open, pulse] = await Promise.all([
    loadActionItems(isTest),
    loadTiles(isTest),
    loadPipelineHealth(isTest),
    loadOpenActions(isTest),
    loadPulse(isTest),
  ]);
  const migrationMissing = Boolean(open.detail && open.detail.includes("crm_report_actions"));
  const openBy = new Map(open.rows.map((o) => [o.entity_type + ":" + o.entity_id + ":" + o.action, o]));
  const rows = stageFilter ? items.rows.filter((r) => r.stage === stageFilter) : items.rows;
  const t = tiles.rows[0];
  const href = (extra: Record<string, string>) => "/reports?" + new URLSearchParams({ ...(isTest ? { test: "1" } : {}), ...extra }).toString();
  const stageLink = (stage: string) => href({ view: "action", ...(stage ? { stage } : {}) }) + "#actions";
  const hidden = (
    <>
      {isTest && <input type="hidden" name="test" value="1" />}
      <input type="hidden" name="view" value="action" />
      {stageFilter && <input type="hidden" name="stage_filter" value={stageFilter} />}
    </>
  );

  const p = pulse.pulse;
  const pl = pulse.pipeline;
  const revenue = health.revenue;
  const share = topShare(revenue.map((r) => r.total));
  const ordersWithoutValue = health.health?.orders_without_value ?? 0;
  const conversion = p ? ratio(p.ordered, p.inquiries) : null;
  const speedTrend = p ? trendOf(p.speed_cur, p.speed_cur_n, p.speed_prev, p.speed_prev_n) : null;
  const convTrend = p ? trendOf(ratio(p.conv_cur, p.conv_cur_n), p.conv_cur_n, ratio(p.conv_prev, p.conv_prev_n), p.conv_prev_n) : null;
  const pipelineTotal = pl ? pl.orders_value + pl.quotes_value : 0;
  const steps = p ? funnelSteps(p) : [];
  const insight = p ? funnelInsight(p) : null;
  const demandNote = demandInsight(pulse.categories);
  const overdue = t ? t.critical : 0;

  const toggle = (
    <nav aria-label="Choose a view" className="inline-flex rounded-xl bg-white p-1 shadow-[0_1px_3px_rgba(16,24,40,0.08)]">
      {(
        [
          ["business", "Business View", href({})],
          ["action", "Action View", href({ view: "action" })],
        ] as const
      ).map(([key, label, to]) => (
        <Link
          key={key}
          href={to}
          aria-current={view === key ? "page" : undefined}
          className={
            "rounded-lg px-4 py-2 text-sm font-medium transition-colors " + FOCUS + " " +
            (view === key ? "bg-[#1F7A4D] text-white" : "text-gray-600 hover:text-gray-900")
          }
        >
          {label}
          {key === "action" && items.rows.length > 0 && (
            <span className={"ml-2 rounded-full px-1.5 py-0.5 text-xs " + (view === key ? "bg-white/20" : "bg-[#E8742C]/15 text-[#B4541A]")}>{items.rows.length}</span>
          )}
        </Link>
      ))}
    </nav>
  );

  return (
    <div className="-m-6 min-h-[calc(100vh-57px)] bg-[#F9FAFB] p-4 sm:p-6">
      <div className="mx-auto max-w-7xl space-y-6">
        <div className="flex flex-wrap items-end justify-between gap-4">
          <div>
            <h1 className="font-serif text-2xl text-nile-900 sm:text-3xl">Executive Pulse</h1>
            <p className="mt-1 text-sm text-gray-500">
              {view === "business" ? "How the business is doing, from live CRM records." : "What needs doing next, longest wait first. Buttons record an internal task; nothing is emailed or messaged."}
            </p>
          </div>
          {toggle}
        </div>

        {isTest && <Notice tone="success">Showing TEST records only. Real records are hidden in this view.</Notice>}
        {sp.queued && <Notice tone="success">{"Task queued for " + sp.queued + ". Nothing was sent; open the record to do the work."}</Notice>}
        {sp.done && <Notice tone="success">Task marked done.</Notice>}
        {sp.dup && <Notice tone="error">{"Already handled: " + sp.dup + " has this task open or it was closed already. Nothing new was added."}</Notice>}
        {sp.stale && <Notice tone="error">That record has moved on since the page loaded, so its next step changed. The list below is up to date.</Notice>}
        {sp.denied && <Notice tone="error">Only an admin can do this. Ask an admin to verify deposits.</Notice>}
        {sp.error && <Notice tone="error">{sp.error}</Notice>}

        {view === "business" ? (
          <>
            {!items.error && (
              <Link
                href={href({ view: "action" }) + "#actions"}
                className={CARD + " flex flex-wrap items-center justify-between gap-3 border-l-4 py-4 " + FOCUS + " " + (items.rows.length > 0 ? "border-[#E8742C]" : "border-[#1F7A4D]")}
              >
                <span className="text-sm text-gray-800">
                  {items.rows.length > 0 ? (
                    <>
                      <span className="font-semibold">{items.rows.length + (items.rows.length === 1 ? " record needs" : " records need") + " a next step"}</span>
                      {overdue > 0 ? " · " + overdue + " past the 48 h quote deadline" : ""}
                    </>
                  ) : (
                    <span className="font-semibold">Nothing is waiting on you right now.</span>
                  )}
                </span>
                <span className="text-sm font-medium text-[#1E3A8A]">Open Action View →</span>
              </Link>
            )}

            <Section id="pulse" title="The Pulse" subtitle="Four numbers that show the health of the business.">
              {pulse.error || health.error ? (
                <DbNotice error={pulse.error ?? health.error ?? ""} />
              ) : (
                <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                  <Kpi
                    label="Sourcing speed"
                    value={p && p.avg_quote_hours !== null ? hours(p.avg_quote_hours) : "—"}
                    sub={p && p.timed > 0 ? "Average from inquiry to first buyer quote, over " + p.timed + (p.timed === 1 ? " quoted inquiry" : " quoted inquiries") : "No buyer quotes recorded yet, so speed cannot be measured."}
                    href="/inquiries"
                  >
                    {p && p.avg_quote_hours !== null && (
                      <div className="mt-3">
                        <div className="h-2.5 rounded-full bg-gray-100" role="img" aria-label={"Average " + hours(p.avg_quote_hours) + " against the 48 hour target"}>
                          <div className="h-2.5 rounded-full" style={{ width: Math.max(2, Math.min(1, p.avg_quote_hours / 48) * 100) + "%", backgroundColor: p.avg_quote_hours <= 48 ? GREEN : ORANGE }} />
                        </div>
                        <p className="mt-1 flex justify-between text-xs text-gray-400"><span>0 h</span><span>48 h target</span></p>
                      </div>
                    )}
                    <TrendChip trend={speedTrend} better="lower" unit="hours" />
                  </Kpi>

                  <Kpi
                    label="Inquiry → order"
                    value={pct(conversion)}
                    sub={p && p.inquiries > 0 ? p.ordered + " of " + p.inquiries + (p.inquiries === 1 ? " inquiry" : " inquiries") + " reached an order" : "No inquiries yet."}
                    visual={<Ring value={conversion} color={GREEN} label={"Conversion " + pct(conversion)} />}
                    href="/orders"
                  >
                    <TrendChip trend={convTrend} better="higher" unit="points" />
                  </Kpi>

                  <Kpi
                    label="Top revenue source"
                    value={revenue[0] ? revenue[0].buyer : "—"}
                    sub={
                      revenue.length === 0
                        ? "No order values recorded yet."
                        : revenue.length === 1
                          ? money(revenue[0].total) + " across " + revenue[0].orders + (revenue[0].orders === 1 ? " order" : " orders") + ". The only buyer with a recorded order value so far."
                          : money(revenue[0].total) + " · " + pct(revenue[0].total / share.total) + " of " + money(share.total) + " recorded order value"
                    }
                    href="/buyers"
                  >
                    {revenue.length > 1 && (
                      <>
                        <Stack
                          total={share.total}
                          label="Share of recorded order value by buyer"
                          parts={[...revenue.slice(0, 3).map((r, i) => ({ value: r.total, color: [GREEN, BLUE, ORANGE][i] })), { value: share.total - share.top, color: "#D1D5DB" }]}
                        />
                        <Legend items={revenue.slice(0, 3).map((r, i) => ({ color: [GREEN, BLUE, ORANGE][i], text: r.buyer + " · " + pct(r.total / share.total) }))} />
                      </>
                    )}
                    <p className="mt-2 text-xs text-gray-400">
                      {"By recorded order value, not profit." + (ordersWithoutValue > 0 ? " " + ordersWithoutValue + (ordersWithoutValue === 1 ? " order has" : " orders have") + " no value and " + (ordersWithoutValue === 1 ? "is" : "are") + " left out." : "")}
                    </p>
                  </Kpi>

                  <Kpi
                    label="Pipeline value"
                    value={pl && (pl.open_orders > 0 || pl.open_quotes > 0) ? money(pipelineTotal) : "—"}
                    sub={pl && (pl.open_orders > 0 || pl.open_quotes > 0) ? "Open orders plus open buyer quotes (USD)" : "Nothing open in the pipeline right now."}
                    href="/orders"
                  >
                    {pl && pipelineTotal > 0 && (
                      <>
                        <Stack total={pipelineTotal} label="Pipeline split between open orders and open quotes" parts={[{ value: pl.orders_value, color: BLUE }, { value: pl.quotes_value, color: GREEN }]} />
                        <Legend
                          items={[
                            { color: BLUE, text: "Open orders " + money(pl.orders_value) + " (" + pl.open_orders + ")" },
                            { color: GREEN, text: "Open quotes " + money(pl.quotes_value) + " (" + pl.open_quotes + ")" },
                          ]}
                        />
                      </>
                    )}
                    {pl && (pl.orders_no_value > 0 || pl.quotes_other_currency > 0) && (
                      <p className="mt-2 text-xs text-gray-400">
                        {[
                          pl.orders_no_value > 0 ? pl.orders_no_value + (pl.orders_no_value === 1 ? " open order has" : " open orders have") + " no value yet" : "",
                          pl.quotes_other_currency > 0 ? pl.quotes_other_currency + " quote(s) in another currency left out" : "",
                        ].filter(Boolean).join(" · ") + "."}
                      </p>
                    )}
                  </Kpi>
                </div>
              )}
            </Section>

            <Section id="flow" title="The Flow" subtitle="How inquiries move from first contact to delivery.">
              <div className={CARD}>
                {pulse.error ? (
                  <DbNotice error={pulse.error} />
                ) : !p || p.inquiries === 0 ? (
                  <p className="py-8 text-center text-sm text-gray-500">No inquiries yet. The flow fills in as inquiries arrive.</p>
                ) : (
                  <>
                    <ol className="space-y-4" aria-label="Sourcing funnel">
                      {steps.map((s, i) => {
                        const prev = i > 0 ? steps[i - 1].count : 0;
                        return (
                          <li key={s.key}>
                            <div className="flex items-baseline justify-between gap-3">
                              <span className="text-sm font-medium text-gray-800">
                                <span aria-hidden className="mr-2 inline-flex h-5 w-5 items-center justify-center rounded-full bg-gray-100 text-xs text-gray-600">{i + 1}</span>
                                {s.label}
                              </span>
                              <span className="shrink-0 text-sm tabular-nums text-gray-600">
                                <span className="text-lg font-semibold text-gray-900">{s.count}</span>
                                {i > 0 && prev > 0 ? " · " + Math.round((s.count / prev) * 100) + "% of previous step" : ""}
                              </span>
                            </div>
                            <div className="mt-1.5 h-3 rounded-full bg-gray-100">
                              <div className="h-3 rounded-full" style={{ width: (s.count > 0 ? Math.max(2, (s.count / steps[0].count) * 100) : 0) + "%", backgroundColor: [BLUE, "#2F5FA8", "#2C7A63", GREEN][i] }} />
                            </div>
                            <p className="mt-0.5 text-xs text-gray-400">{s.hint}</p>
                          </li>
                        );
                      })}
                    </ol>
                    {insight && (
                      <p className="mt-5 rounded-xl bg-[#E8742C]/10 px-4 py-3 text-sm text-gray-800">
                        <span className="font-semibold text-[#B4541A]">Insight: </span>
                        {insight}
                      </p>
                    )}
                    {p.unlinked_orders > 0 && (
                      <p className="mt-3 text-xs text-gray-400">{p.unlinked_orders + (p.unlinked_orders === 1 ? " order is" : " orders are") + " not linked to an inquiry and " + (p.unlinked_orders === 1 ? "is" : "are") + " not counted in the flow."}</p>
                    )}
                  </>
                )}
              </div>
            </Section>

            <Section id="demand" title="The Demand" subtitle="What buyers are asking for, from live inquiries and quotes.">
              {pulse.demandError ? (
                <DbNotice error={pulse.demandError} />
              ) : (
                <div className="grid gap-4 lg:grid-cols-2">
                  <div className={CARD}>
                    <h3 className="mb-4 text-sm font-semibold text-gray-900">Inquiries by category</h3>
                    <BarList
                      color={BLUE}
                      label="Inquiries by category"
                      empty="No inquiries yet."
                      rows={pulse.categories.map((c) => ({
                        name: c.category,
                        value: c.inquiries,
                        display: c.inquiries + (c.inquiries === 1 ? " inquiry" : " inquiries"),
                        note: c.ordered > 0 ? c.ordered + (c.ordered === 1 ? " order" : " orders") + (c.order_value > 0 ? " · " + money(c.order_value) + " order value" : "") : undefined,
                      }))}
                    />
                    {demandNote && <p className="mt-4 text-sm text-gray-700">{demandNote}</p>}
                  </div>
                  <div className={CARD}>
                    <h3 className="mb-4 text-sm font-semibold text-gray-900">Quoted products and volume</h3>
                    <BarList
                      color={GREEN}
                      label="Quoted products by number of inquiries"
                      empty="No buyer quotes with line items yet. Products appear here once quotes are recorded."
                      rows={pulse.products.map((r) => ({
                        name: r.product,
                        value: r.inquiries,
                        display: formatQuantity(r.quantity) + " " + r.unit,
                        note: "In " + r.inquiries + (r.inquiries === 1 ? " inquiry" : " inquiries"),
                      }))}
                    />
                    <p className="mt-4 text-xs text-gray-400">Volumes come from each inquiry&apos;s latest buyer quote, per unit. Profit and margins are not shown: the CRM records quoted prices, not final costs or payments.</p>
                  </div>
                </div>
              )}
            </Section>
          </>
        ) : (
          <>
            {migrationMissing && <Notice tone="error">Action buttons are off until database migration 008 (crm_report_actions) is run.</Notice>}
            {(items.error || tiles.error) && <DbNotice error={items.error ?? tiles.error ?? ""} />}

            <div className="grid gap-4 sm:grid-cols-3">
              {(
                [
                  ["Critical", t ? t.critical : null, "Inquiries past the 48 h SLA with no quote sent", ORANGE],
                  ["Pending", t ? t.pending : null, "Being sourced with no supplier price recorded", BLUE],
                  ["Milestones", t ? t.due_today : null, "Open orders with an ETA of today (Cairo)", GREEN],
                ] as const
              ).map(([label, value, note, color]) => (
                <div key={label} className={CARD + " border-t-4"} style={{ borderTopColor: value ? color : "#E5E7EB" }}>
                  <p className="text-xs font-semibold uppercase tracking-wide text-gray-500">{label}</p>
                  <p className="mt-1 text-3xl font-semibold tabular-nums text-gray-900">{value === null ? "—" : value}</p>
                  <p className="mt-1 text-sm text-gray-600">{note}</p>
                </div>
              ))}
            </div>

            <section id="actions" aria-labelledby="actions-title" className={CARD + " space-y-3"}>
              <h2 id="actions-title" className="text-lg font-semibold text-gray-900">Action Center</h2>
              <div className="flex flex-wrap gap-2 text-sm">
                {["", ...STAGES].map((s) => (
                  <Link
                    key={s || "all"}
                    href={stageLink(s)}
                    aria-current={s === stageFilter ? "true" : undefined}
                    className={"rounded-full border px-3 py-1 " + FOCUS + " " + (s === stageFilter ? "border-[#1F7A4D] bg-[#1F7A4D] text-white" : "border-gray-200 bg-white text-gray-700 hover:border-[#1F7A4D]")}
                  >
                    {(s || "All") + " (" + (s ? items.rows.filter((r) => r.stage === s).length : items.rows.length) + ")"}
                  </Link>
                ))}
              </div>
              {!items.error && rows.length === 0 ? (
                <p className="py-8 text-center text-sm text-gray-500">
                  {stageFilter ? "Nothing at " + stageFilter + " needs an action right now." : "Nothing needs an action right now."}
                </p>
              ) : (
                <div className="overflow-x-auto">
                  <table className="min-w-full text-sm">
                    <thead className="border-b border-gray-200 text-left text-xs uppercase tracking-wide text-gray-500">
                      <tr>
                        <th className="py-2 pr-4">Record</th>
                        <th className="py-2 pr-4">Current status</th>
                        <th className="py-2 pr-4">Next step</th>
                        <th className="py-2 pr-4">Waiting</th>
                        <th className="py-2">Action</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-gray-100">
                      {rows.map((r) => {
                        const def = ACTIONS[r.action];
                        const task = openBy.get(r.entity_type + ":" + r.entity_id + ":" + r.action);
                        const to = "/" + (r.entity_type === "inquiry" ? "inquiries" : "orders") + "/" + r.entity_id + def.anchor;
                        const locked = def.adminOnly && !admin;
                        return (
                          <tr key={r.entity_type + r.entity_id} className="align-top">
                            <td className="py-3 pr-4">
                              <Link href={to} className={"font-medium text-[#1E3A8A] hover:underline " + FOCUS}>{r.reference}</Link>
                              <div className="text-xs text-gray-500">{[r.entity_type === "inquiry" ? "Inquiry" : "Order", r.party, r.detail].filter(Boolean).join(" · ")}</div>
                            </td>
                            <td className="py-3 pr-4">
                              <Badge tone={r.stage === "Sourcing" ? "red" : r.stage === "New" ? "amber" : r.stage === "Shipped" ? "green" : "stone"}>{r.stage}</Badge>
                            </td>
                            <td className="py-3 pr-4 text-gray-800">{def.step}</td>
                            <td className="py-3 pr-4 tabular-nums text-gray-700" title={r.since_estimated ? "Exact start not recorded: measured from the last known change" : undefined}>
                              {waited(r.hours, r.since_estimated)}
                            </td>
                            <td className="py-3">
                              {task ? (
                                <form action={completeAction} className="flex flex-wrap items-center gap-2">
                                  {hidden}
                                  <input type="hidden" name="task_id" value={task.id} />
                                  <span className="text-xs text-gray-500">{def.label + " queued"}</span>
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
              <p className="text-xs text-gray-500">
                {items.waiting > 0 ? items.waiting + " sourcing inquiries are still inside 48 h and need no follow-up yet. " : ""}
                ≥ means the exact start of the status was not recorded, so the wait is at least that long.
              </p>
            </section>
          </>
        )}
      </div>
    </div>
  );
}
