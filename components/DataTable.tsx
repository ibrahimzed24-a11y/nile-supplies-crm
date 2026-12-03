import type { ReactNode } from "react";
import Link from "next/link";

export type Row = Record<string, unknown>;
export type Column = { key: string; label: string; render?: (row: Row) => ReactNode };

export function formatCell(value: unknown): ReactNode {
  if (value === null || value === undefined || value === "") return "—";
  if (value instanceof Date) return value.toISOString().slice(0, 10);
  if (Array.isArray(value)) return value.length ? value.join(", ") : "—";
  return String(value);
}

export function PageHeader({ title, description, actions }: { title: string; description: string; actions?: ReactNode }) {
  return (
    <div className="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h1 className="font-display text-2xl font-extrabold tracking-tight text-nile-900">{title}</h1>
        <p className="mt-1 text-sm text-stone-600">{description}</p>
      </div>
      {actions ? <div className="flex flex-wrap gap-2">{actions}</div> : null}
    </div>
  );
}

export function DbNotice({ error }: { error: string }) {
  return (
    <div className="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
      <p className="font-medium">The database is not ready yet.</p>
      <p className="mt-1">
        Run <code>db/schema.sql</code> and the files in <code>db/migrations</code> against the linked Vercel Postgres database.
        Details: {error}
      </p>
    </div>
  );
}

// rowHref makes the whole row open the record: every cell is a link, and only the first one is in
// the tab order so keyboard users get one stop per row.
export function DataTable({
  columns,
  rows,
  error,
  empty,
  rowHref,
}: {
  columns: Column[];
  rows: Row[];
  error?: string | null;
  empty: string;
  rowHref?: (row: Row) => string | null;
}) {
  if (error) return <DbNotice error={error} />;

  return (
    <div className="overflow-x-auto rounded-xl border border-stone-200 bg-white shadow-sm">
      <table className="min-w-full divide-y divide-stone-200 text-sm">
        <thead className="bg-nile-50">
          <tr>
            {columns.map((c) => (
              <th key={c.key} className="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-nile-700">
                {c.label}
              </th>
            ))}
          </tr>
        </thead>
        <tbody className="divide-y divide-stone-100">
          {rows.length === 0 ? (
            <tr>
              <td colSpan={columns.length} className="px-4 py-10 text-center text-stone-500">
                {empty}
              </td>
            </tr>
          ) : (
            rows.map((row, i) => {
              const href = rowHref ? rowHref(row) : null;
              return (
                <tr key={String(row.id ?? i)} className={href ? "cursor-pointer hover:bg-nile-50" : "hover:bg-stone-50"}>
                  {columns.map((c, ci) => {
                    const content = c.render ? c.render(row) : formatCell(row[c.key]);
                    return href ? (
                      <td key={c.key} className="whitespace-nowrap p-0 text-stone-700">
                        <Link
                          href={href}
                          tabIndex={ci === 0 ? undefined : -1}
                          className={`block px-4 py-3 ${ci === 0 ? "font-medium text-nile-700" : ""}`}
                        >
                          {content}
                        </Link>
                      </td>
                    ) : (
                      <td key={c.key} className="whitespace-nowrap px-4 py-3 text-stone-700">
                        {content}
                      </td>
                    );
                  })}
                </tr>
              );
            })
          )}
        </tbody>
      </table>
    </div>
  );
}
