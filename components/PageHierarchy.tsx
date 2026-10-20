import type { ReactNode } from "react";
import Link from "next/link";

// Shared page hierarchy for the list screens and the Overview cockpit, in the Executive Pulse palette:
// Alert Bar, Pulse cards, Flow process map, then the searchable Ledger.

export const NOT_ENOUGH_DATA = "Not enough data";

const FOCUS = "focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#1E3A8A] focus-visible:ring-offset-2";
const CARD = "rounded-2xl border border-gray-200 bg-white p-5 shadow-[0_1px_3px_rgba(16,24,40,0.06),0_6px_16px_rgba(16,24,40,0.04)]";

export function ViewRecords({ href, label, className = "" }: { href: string; label: string; className?: string }) {
  return (
    <Link href={href} className={"text-sm font-semibold text-[#1E3A8A] hover:underline " + FOCUS + " " + className}>
      View records <span aria-hidden>→</span>
      <span className="sr-only">{": " + label}</span>
    </Link>
  );
}

// One slim line at the top of the page: orange when something needs action, green when clear,
// grey when the count could not be worked out.
export function AlertBar({ count, text, href, error }: { count: number | null; text: string; href: string; error?: string | null }) {
  if (count === null) {
    return (
      <section aria-label="Alert" className="rounded-xl border border-gray-200 bg-gray-50 px-4 py-2.5 text-sm text-gray-700">
        <p>
          <span className="font-semibold">{NOT_ENOUGH_DATA}:</span> this alert could not be calculated{error ? " (" + error + ")" : ""}.
        </p>
      </section>
    );
  }
  const on = count > 0;
  return (
    <section
      aria-label="Alert"
      className={
        "flex flex-wrap items-center justify-between gap-x-4 gap-y-1 rounded-xl border px-4 py-2.5 text-sm " +
        (on ? "border-[#E8742C]/50 bg-[#FFF4EC] text-[#6B2D0C]" : "border-[#1F7A4D]/30 bg-[#1F7A4D]/5 text-[#145233]")
      }
    >
      <p className="flex items-center gap-2 font-medium">
        <span aria-hidden className={"h-2.5 w-2.5 shrink-0 rounded-full " + (on ? "bg-[#E8742C]" : "bg-[#1F7A4D]")} />
        {text}
      </p>
      {on ? <ViewRecords href={href} label={text} className="text-[#6B2D0C]" /> : <span className="text-xs font-medium">All clear</span>}
    </section>
  );
}

export type Pulse = { label: string; value: string | null; sub: string; href: string; tone?: string };

export function PulseCard({ label, value, sub, href, tone = "neutral" }: Pulse) {
  return (
    <div className={CARD + " flex flex-col"}>
      <p className="text-xs font-semibold uppercase tracking-wide text-gray-600">{label}</p>
      {value === null ? (
        <p className="mt-2 text-lg font-semibold text-gray-500">{NOT_ENOUGH_DATA}</p>
      ) : (
        <p className={"mt-1 truncate text-3xl font-bold tabular-nums " + (tone === "alert" ? "text-[#B3261E]" : "text-gray-950")} title={value}>
          {value}
        </p>
      )}
      <p className="mt-2 text-sm text-gray-700">{sub}</p>
      <ViewRecords href={href} label={label} className="mt-auto pt-3" />
    </div>
  );
}

export function PulseGrid({ label, items }: { label: string; items: Pulse[] }) {
  return (
    <section aria-label={label} className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
      {items.map((p) => (
        <PulseCard key={p.label} {...p} />
      ))}
    </section>
  );
}

export type FlowStep = { label: string; count: number; href: string; tone?: string };

// Process map: one linked step per stage with its live count, arrows between them. Stacks on small screens.
export function FlowMap({
  id,
  title,
  subtitle,
  steps,
  exits = [],
  error,
}: {
  id: string;
  title: string;
  subtitle: string;
  steps: FlowStep[];
  exits?: FlowStep[];
  error?: string | null;
}) {
  const total = [...steps, ...exits].reduce((s, x) => s + x.count, 0);
  const max = Math.max(1, ...steps.map((s) => s.count));
  return (
    <section aria-labelledby={id} className={CARD + " space-y-4"}>
      <div>
        <h2 id={id} className="text-lg font-semibold text-gray-900">{title}</h2>
        <p className="text-sm text-gray-600">{subtitle}</p>
      </div>
      {error ? (
        <p className="rounded-xl border border-dashed border-gray-300 px-4 py-6 text-center text-sm text-gray-600">
          {NOT_ENOUGH_DATA}: {error}
        </p>
      ) : (
        <>
          <ol className="flex flex-col gap-2 lg:flex-row lg:items-stretch">
            {steps.map((s, i) => (
              <li key={s.label} className="flex flex-col items-stretch gap-2 lg:flex-1 lg:flex-row lg:items-center">
                <Link
                  href={s.href}
                  className={
                    "block flex-1 rounded-xl border p-3 hover:border-[#1F7A4D] hover:bg-[#1F7A4D]/5 " +
                    FOCUS +
                    " " +
                    (s.tone === "alert" && s.count > 0 ? "border-[#E8742C]/60" : "border-gray-200")
                  }
                >
                  <span className="block text-xs font-semibold uppercase tracking-wide text-gray-600">{s.label}</span>
                  <span className="mt-1 block text-2xl font-bold tabular-nums text-gray-950">{s.count}</span>
                  <span className="mt-2 block h-1.5 rounded-full bg-gray-100" aria-hidden>
                    <span
                      className="block h-1.5 rounded-full"
                      style={{
                        width: (s.count > 0 ? Math.max(4, (s.count / max) * 100) : 0) + "%",
                        backgroundColor: s.tone === "done" ? "#1E3A8A" : "#1F7A4D",
                      }}
                    />
                  </span>
                </Link>
                {i < steps.length - 1 && (
                  <span aria-hidden className="self-center text-lg text-gray-400">
                    <span className="lg:hidden">↓</span>
                    <span className="hidden lg:inline">→</span>
                  </span>
                )}
              </li>
            ))}
          </ol>
          {exits.length > 0 && (
            <p className="flex flex-wrap items-center gap-2 text-sm text-gray-700">
              <span className="font-medium">Left the flow:</span>
              {exits.map((x) => (
                <Link key={x.label} href={x.href} className={"rounded-full border border-gray-200 px-3 py-1 hover:border-[#1F7A4D] " + FOCUS}>
                  {x.label} <span className="font-semibold tabular-nums">{x.count}</span>
                </Link>
              ))}
            </p>
          )}
          {total === 0 && <p className="text-sm text-gray-600">{NOT_ENOUGH_DATA}: no live records at any stage yet.</p>}
        </>
      )}
    </section>
  );
}

export function LedgerSection({ title = "Ledger", subtitle, children }: { title?: string; subtitle: string; children: ReactNode }) {
  return (
    <section aria-label={title} className="space-y-3">
      <div>
        <h2 className="text-lg font-semibold text-gray-900">{title}</h2>
        <p className="text-sm text-gray-600">{subtitle}</p>
      </div>
      {children}
    </section>
  );
}

// Small formatters shared by the pages. Each returns null when there is nothing to show, so the card says Not enough data.
export const share = (n: number, d: number) => (d > 0 ? Math.round((n / d) * 100) + "%" : null);
export const days = (v: number | null | undefined) =>
  v === null || v === undefined || !Number.isFinite(v) ? null : (Math.round(v * 10) / 10).toString() + " days";
