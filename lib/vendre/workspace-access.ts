import { query } from "@/lib/db";
import { normalizeEmail } from "@/lib/access";
import type { AuditEntry } from "@/lib/audit";
import { isWorkspaceRole, roleAllows, type WorkspaceAction, type WorkspaceRole } from "@/lib/vendre/roles";
import { assertWorkspaceScoped, isWorkspaceId, WorkspaceAccessError } from "@/lib/vendre/scope";

// Server-side workspace authorization for VENDRE (VENDRE-MW-02). Every VENDRE query and mutation
// goes through requireWorkspaceAccess and then scopedQuery; nothing trusts a workspace id or a role
// sent by the browser.

export type WorkspaceContext = Readonly<{ workspaceId: string; email: string; role: WorkspaceRole; action: WorkspaceAction }>;

// Contexts are only made by requireWorkspaceAccess. scopedQuery refuses any other object, so a
// hand-built { workspaceId } cannot reach the database.
const issued = new WeakSet<object>();

export async function getWorkspaceRole(email: string, workspaceId: string): Promise<WorkspaceRole | null> {
  const rows = await query<{ role: string | null }>("SELECT vendre.member_role($1::uuid, $2) AS role", [workspaceId, email]);
  const role = rows[0]?.role;
  return isWorkspaceRole(role) ? role : null;
}

export async function listWorkspacesFor(email: unknown) {
  const who = normalizeEmail(email);
  if (!who) return [];
  return query<{ id: string; slug: string; name: string; role: WorkspaceRole }>(
    "SELECT w.id, w.slug, w.name, m.role_key AS role FROM vendre.workspace_members m JOIN vendre.workspaces w ON w.id = m.workspace_id WHERE m.email = $1 AND m.is_active AND w.is_active ORDER BY w.name",
    [who],
  );
}

// Appends one row to vendre.audit_logs. Never throws, like lib/audit.ts. Never put a secret in detail.
export async function workspaceAudit(workspaceId: string | null, entry: AuditEntry): Promise<void> {
  try {
    await query(
      "INSERT INTO vendre.audit_logs (workspace_id, actor, action, entity_type, entity_id, outcome, detail) VALUES ($1, $2, $3, $4, $5, $6, $7::jsonb)",
      [
        workspaceId,
        entry.actor,
        entry.action,
        entry.entityType ?? null,
        entry.entityId == null || entry.entityId === "" ? null : String(entry.entityId),
        entry.outcome ?? "ok",
        JSON.stringify(entry.detail ?? {}),
      ],
    );
  } catch (err) {
    console.error("vendre audit: write failed", JSON.stringify({ action: entry.action, error: err instanceof Error ? err.message : String(err) }));
  }
}

// Resolves the caller's role in the workspace and checks the action. A malformed id, an unknown
// workspace and a workspace the caller is not in all answer 404, so nobody can probe which exist.
export async function requireWorkspaceAccess(email: unknown, workspaceId: unknown, action: WorkspaceAction): Promise<WorkspaceContext> {
  const who = normalizeEmail(email);
  if (!who) throw new WorkspaceAccessError("not_signed_in", 401);
  const auditAction = "workspace." + action;
  if (!isWorkspaceId(workspaceId)) {
    await workspaceAudit(null, { actor: who, action: auditAction, outcome: "refused", detail: { reason: "malformed_workspace_id" } });
    throw new WorkspaceAccessError("unknown_workspace", 404);
  }
  const role = await getWorkspaceRole(who, workspaceId);
  if (!role) {
    await workspaceAudit(null, { actor: who, action: auditAction, outcome: "refused", detail: { reason: "not_a_member", workspace: workspaceId } });
    throw new WorkspaceAccessError("unknown_workspace", 404);
  }
  if (!roleAllows(role, action)) {
    await workspaceAudit(workspaceId, { actor: who, action: auditAction, outcome: "refused", detail: { reason: "role", role } });
    throw new WorkspaceAccessError("forbidden", 403);
  }
  const ctx: WorkspaceContext = Object.freeze({ workspaceId, email: who, role, action });
  issued.add(ctx);
  return ctx;
}

// Runs a VENDRE statement inside the caller's workspace: ctx.workspaceId is always $1 and the
// statement must use it (see assertWorkspaceScoped). A context granted for "read" cannot write.
export async function scopedQuery<T = Record<string, unknown>>(ctx: WorkspaceContext, sql: string, params: unknown[] = []): Promise<T[]> {
  if (!issued.has(ctx)) throw new WorkspaceAccessError("forbidden", 403);
  const kind = assertWorkspaceScoped(sql);
  if (kind !== "select" && ctx.action === "read") throw new WorkspaceAccessError("forbidden", 403);
  return query<T>(sql, [ctx.workspaceId, ...params]);
}

export async function withWorkspace<T>(email: unknown, workspaceId: unknown, action: WorkspaceAction, run: (ctx: WorkspaceContext) => Promise<T>): Promise<T> {
  return run(await requireWorkspaceAccess(email, workspaceId, action));
}
