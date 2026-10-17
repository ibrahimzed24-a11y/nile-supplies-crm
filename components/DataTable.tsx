import type { ReactNode } from "react";

export type Row = Record<string, unknown>;
export type Column = { key: string; label: string; render?: (row: Row) => ReactNode };

export function formatCell(value: unknown): ReactNode {
  if (value === null || value === undefined || value === "") return "—";
  if (value instanceof Date) return value.toISOString().slice(0, 10);
  if (Array.isArray(value)) return value.length ? value.join(", ") : "—";
  return String(value);
}

export function PageHeader({ title, description }: { title: string; description: string }) {
  return (
    <div>
      <h1 className="font-serif text-2xl text-nile-900">{title}</h1>
      <p className="mt-1 text-sm text-stone-600">{description}</p>
    </div>
  );
}

export function DbNotice({ error }: { error: string }) {
  return (
    <div className="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
      <p className="font-medium">The database is not ready yet.</p>
      <p className="mt-1">
        Run <code>db/schema.sql</code> against the linked Vercel Postgres database. Details: {error}
      </p>
    </div>
  );
}

export function DataTable({
  columns,
  rows,
  error,
  empty,
}: {
  columns: Column[];
  rows: Row[];
  error?: string | null;
  empty: string;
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
            rows.map((row, i) => (
              <tr key={String(row.id ?? i)} className="hover:bg-stone-50">
                {columns.map((c) => (
                  <td key={c.key} className="whitespace-nowrap px-4 py-3 text-stone-700">
                    {c.render ? c.render(row) : formatCell(row[c.key])}
                  </td>
                ))}
              </tr>
            ))
          )}
        </tbody>
      </table>
    </div>
  );
}
