import Link from "next/link";
import type { ReactNode } from "react";

type Tone = "green" | "amber" | "red" | "grey" | "blue";
const TONES: Record<Tone, string> = {
  green: "bg-emerald-50 text-emerald-800 ring-emerald-600/20",
  amber: "bg-orange-50 text-orange-800 ring-orange-600/25",
  red: "bg-red-50 text-red-700 ring-red-600/20",
  grey: "bg-stone-100 text-stone-600 ring-stone-500/15",
  blue: "bg-sky-50 text-sky-800 ring-sky-600/20",
};

export function Chip({ tone = "grey", children }: { tone?: Tone; children: ReactNode }) {
  return (
    <span className={`inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 ring-inset ${TONES[tone]}`}>
      <span className="h-1.5 w-1.5 rounded-full bg-current opacity-70" />
      {children}
    </span>
  );
}

export const statusTone = (s?: string | null): Tone => {
  const v = (s || "").toLowerCase();
  if (["approved", "active", "paid", "answered", "closed", "fulfilled"].includes(v)) return "green";
  if (["pending", "open", "new", "past_due", "trialing"].includes(v)) return "amber";
  if (["rejected", "suspended", "cancelled", "canceled", "expired"].includes(v)) return "red";
  return "grey";
};
const pretty = (s: string) => s.replace(/_/g, " ").replace(/^./, (c) => c.toUpperCase());
export const StatusChip = ({ status, fallback = "None" }: { status?: string | null; fallback?: string }) => (
  <Chip tone={status ? statusTone(status) : "grey"}>{status ? pretty(status) : fallback}</Chip>
);

export function PageHead({ title, sub, action }: { title: string; sub?: string; action?: ReactNode }) {
  return (
    <div className="mb-5 flex flex-wrap items-end justify-between gap-3">
      <div className="min-w-0">
        <h1 className="font-display text-2xl font-extrabold tracking-tight text-nile-900">{title}</h1>
        {sub && <p className="mt-0.5 text-sm text-stone-500">{sub}</p>}
      </div>
      {action}
    </div>
  );
}

export function NameOrMuted({ name, empty = "Name not set" }: { name?: string | null; empty?: string }) {
  return name ? <span>{name}</span> : <span className="font-normal italic text-stone-400">{empty}</span>;
}

export function Avatar({ label }: { label?: string | null }) {
  const ch = (label || "?").trim().charAt(0).toUpperCase() || "?";
  return (
    <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-nile-100 font-display text-base font-extrabold text-nile-900">
      {ch}
    </span>
  );
}

export function Card({ children, className = "" }: { children: ReactNode; className?: string }) {
  return <div className={`rounded-2xl border border-stone-200/80 bg-white p-4 shadow-[0_1px_2px_rgba(15,74,42,0.05)] ${className}`}>{children}</div>;
}

export function Empty({ title, hint, href, cta }: { title: string; hint: string; href?: string; cta?: string }) {
  return (
    <div className="rounded-2xl border border-dashed border-stone-300 bg-white/60 px-6 py-10 text-center">
      <p className="font-display text-lg font-extrabold text-nile-900">{title}</p>
      <p className="mx-auto mt-1 max-w-sm text-sm text-stone-500">{hint}</p>
      {href && cta && (
        <Link href={href} className="mt-4 inline-block rounded-xl bg-nile-700 px-4 py-2 text-sm font-semibold text-white">{cta}</Link>
      )}
    </div>
  );
}

export function FilterBar({
  q,
  status,
  statuses,
  placeholder,
  action,
}: {
  q?: string;
  status?: string;
  statuses?: string[];
  placeholder: string;
  action: string;
}) {
  return (
    <form action={action} method="get" className="mb-4 flex flex-wrap gap-2">
      <input
        type="search"
        name="q"
        defaultValue={q || ""}
        placeholder={placeholder}
        className="min-w-0 flex-1 basis-full rounded-xl border border-stone-300 bg-white px-3.5 py-2.5 sm:basis-48 text-sm outline-none focus:border-nile-700 focus:ring-2 focus:ring-nile-100"
      />
      {statuses && (
        <select name="status" defaultValue={status || ""} className="min-w-0 flex-1 rounded-xl border border-stone-300 bg-white px-3 py-2.5 text-sm sm:flex-none">
          <option value="">All statuses</option>
          {statuses.map((s) => (
            <option key={s} value={s}>{pretty(s)}</option>
          ))}
        </select>
      )}
      <button className="rounded-xl bg-nile-900 px-4 py-2.5 text-sm font-semibold text-white">Search</button>
      {(q || status) && <Link href={action} className="rounded-xl border border-stone-300 bg-white px-4 py-2.5 text-sm text-stone-600">Clear</Link>}
    </form>
  );
}

export const matches = (q: string | undefined, ...vals: (string | null | undefined)[]) =>
  !q || vals.some((v) => (v || "").toLowerCase().includes(q.toLowerCase()));

export const BTN_PRIMARY = "rounded-xl bg-nile-700 px-3.5 py-2 text-sm font-semibold text-white hover:bg-nile-900";
export const BTN_GHOST = "rounded-xl border border-stone-300 bg-white px-3.5 py-2 text-sm font-medium text-stone-700 hover:bg-stone-50";
export const BTN_DANGER = "rounded-xl border border-red-300 bg-white px-3.5 py-2 text-sm font-semibold text-red-700 hover:bg-red-50";
