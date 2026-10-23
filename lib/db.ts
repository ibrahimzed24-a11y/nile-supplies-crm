import { neon } from "@neondatabase/serverless";

// POSTGRES_URL is injected by the Vercel Postgres (Neon) integration.
export function getSql() {
  const url = process.env.POSTGRES_URL ?? process.env.DATABASE_URL;
  if (!url) throw new Error("POSTGRES_URL is not configured");
  return neon(url);
}

export async function query<T = Record<string, unknown>>(text: string, params: unknown[] = []): Promise<T[]> {
  const rows = await getSql().query(text, params);
  return rows as unknown as T[];
}

// For pages: returns the error instead of throwing, so the UI can explain it. The real
// message (schema names, constraint details) stays in the server log and in `detail`, which
// callers may match on; `error` is the friendly text shown in the UI so raw Postgres
// internals never reach the browser.
export async function safeQuery<T = Record<string, unknown>>(
  text: string,
  params: unknown[] = [],
): Promise<{ rows: T[]; error: string | null; detail: string | null }> {
  try {
    return { rows: await query<T>(text, params), error: null, detail: null };
  } catch (err) {
    const message = err instanceof Error ? err.message : String(err);
    console.error("db: query failed", message);
    return {
      rows: [],
      error: "A database error occurred while loading this view. Details were logged server-side; try again in a moment.",
      detail: message,
    };
  }
}
