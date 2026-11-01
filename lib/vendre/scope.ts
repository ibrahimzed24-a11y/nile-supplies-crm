// Workspace scoping rules for VENDRE SQL (VENDRE-MW-02). Pure, so it is unit tested without a database.

export const WORKSPACE_ID_PATTERN = /^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;

export function isWorkspaceId(value: unknown): value is string {
  return typeof value === "string" && WORKSPACE_ID_PATTERN.test(value);
}

export type WorkspaceRefusal = "not_signed_in" | "unknown_workspace" | "forbidden" | "not_found" | "unscoped_query";

export class WorkspaceAccessError extends Error {
  readonly reason: WorkspaceRefusal;
  readonly status: 401 | 403 | 404 | 500;
  constructor(reason: WorkspaceRefusal, status: 401 | 403 | 404 | 500) {
    super("workspace access refused: " + reason);
    this.name = "WorkspaceAccessError";
    this.reason = reason;
    this.status = status;
  }
}

export type StatementKind = "select" | "insert" | "update";

const FIRST_KEYWORD = /^\s*([a-z]+)\b/i;
const WORKSPACE_FILTER = /\b(?:[a-z_][a-z0-9_]*\.)?workspace_id\s*=\s*\$1(?!\d)/i;
const INSERT_SCOPED = /^\s*insert\s+into\s+vendre\.[a-z_]+\s*\(\s*workspace_id\s*,[^)]*\)\s*(?:values\s*\(\s*\$1\s*,|select\s+\$1\s*,)/i;

function refuse(): never {
  throw new WorkspaceAccessError("unscoped_query", 500);
}

// scopedQuery always passes the caller's workspace as $1. This throws unless the statement uses it:
// a SELECT or UPDATE must filter on workspace_id = $1 after WHERE, an UPDATE may not SET workspace_id,
// and an INSERT must write $1 into workspace_id. DELETE, WITH and anything else are refused, since
// VENDRE archives records instead of removing them. It is a guard against a forgotten filter; the
// database-side backstop (RLS) is VENDRE-MW-03.
export function assertWorkspaceScoped(sql: string): StatementKind {
  if (typeof sql !== "string" || !/\bvendre\.[a-z_]+/i.test(sql)) refuse();
  const keyword = (FIRST_KEYWORD.exec(sql)?.[1] ?? "").toLowerCase();
  if (keyword === "insert") {
    if (!INSERT_SCOPED.test(sql)) refuse();
    return "insert";
  }
  if (keyword !== "select" && keyword !== "update") refuse();
  const where = sql.search(/\bwhere\b/i);
  if (where < 0 || !WORKSPACE_FILTER.test(sql.slice(where))) refuse();
  if (keyword === "update" && /\bworkspace_id\s*=/i.test(sql.slice(0, where))) refuse();
  return keyword;
}
