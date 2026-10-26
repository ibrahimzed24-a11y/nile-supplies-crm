import { query } from "@/lib/db";

export type AuditOutcome = "ok" | "refused" | "error";

export type AuditEntry = {
  actor: string | null;
  action: string;
  entityType?: string | null;
  entityId?: string | number | null;
  outcome?: AuditOutcome;
  detail?: Record<string, unknown>;
};

// Appends one row to audit_log (who did what to which record, and how it ended). Never throws:
// an audit write must not fail the action it records. Never put a secret or a body in `detail`.
export async function audit(entry: AuditEntry): Promise<void> {
  try {
    await query(
      "INSERT INTO audit_log (actor, action, entity_type, entity_id, outcome, detail) VALUES ($1, $2, $3, $4, $5, $6::jsonb)",
      [
        entry.actor,
        entry.action,
        entry.entityType ?? null,
        entry.entityId == null || entry.entityId === "" ? null : String(entry.entityId),
        entry.outcome ?? "ok",
        JSON.stringify(entry.detail ?? {}),
      ],
    );
  } catch (err) {
    console.error("audit: write failed", JSON.stringify({ action: entry.action, error: err instanceof Error ? err.message : String(err) }));
  }
}
