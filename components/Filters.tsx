import Link from "next/link";

export type FilterOption = { value: string; label: string };
export type FilterSelect = { name: string; label: string; value: string; options: FilterOption[] };

// A plain GET form, so filtered lists are bookmarkable and work without JavaScript.
export function FilterBar({
  action,
  q,
  placeholder,
  selects,
  count,
}: {
  action: string;
  q: string;
  placeholder: string;
  selects: FilterSelect[];
  count?: number;
}) {
  const active = Boolean(q) || selects.some((s) => s.value);
  return (
    <form
      method="get"
      action={action}
      role="search"
      className="flex flex-wrap items-end gap-3 rounded-xl border border-stone-200 bg-white p-3 shadow-sm"
    >
      <label className="min-w-0 flex-1 basis-56 text-sm">
        <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-stone-500">Search</span>
        <input
          type="search"
          name="q"
          defaultValue={q}
          placeholder={placeholder}
          className="w-full rounded-md border border-stone-300 bg-white px-2 py-1.5 text-sm"
        />
      </label>
      {selects.map((s) => (
        <label key={s.name} className="text-sm">
          <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-stone-500">{s.label}</span>
          <select name={s.name} defaultValue={s.value} className="rounded-md border border-stone-300 bg-white px-2 py-1.5 text-sm">
            <option value="">All</option>
            {s.options.map((o) => (
              <option key={o.value} value={o.value}>
                {o.label}
              </option>
            ))}
          </select>
        </label>
      ))}
      <button type="submit" className="rounded-md bg-nile-900 px-4 py-2 text-sm font-medium text-white hover:bg-nile-700">
        Apply
      </button>
      {active ? (
        <Link href={action} className="px-1 py-2 text-sm text-nile-700 hover:underline">
          Clear filters
        </Link>
      ) : null}
      {typeof count === "number" ? (
        <p className="w-full text-xs text-stone-500">
          {count} {count === 1 ? "record" : "records"}
          {active ? " match these filters" : ""}
        </p>
      ) : null}
    </form>
  );
}

export function ButtonLink({ href, children }: { href: string; children: string }) {
  return (
    <Link href={href} className="rounded-md bg-nile-900 px-4 py-2 text-sm font-medium text-white hover:bg-nile-700">
      {children}
    </Link>
  );
}

export function Badge({ tone, children }: { tone: "red" | "amber" | "green" | "stone"; children: string }) {
  const styles = {
    red: "bg-red-100 text-red-800",
    amber: "bg-amber-100 text-amber-900",
    green: "bg-nile-100 text-nile-900",
    stone: "bg-stone-100 text-stone-700",
  }[tone];
  return <span className={`inline-block rounded-full px-2 py-0.5 text-xs font-medium ${styles}`}>{children}</span>;
}
