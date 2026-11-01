import { query } from "@/lib/db";
import { scopedQuery, type WorkspaceContext } from "@/lib/vendre/workspace-access";
import { WorkspaceAccessError } from "@/lib/vendre/scope";

// Duplicate checks for VENDRE (VENDRE-MW-02). Inside a workspace a match is reported so the user can
// open the existing record. Across workspaces it is only a warning: nothing here merges, moves, edits
// or copies a record, and a warning never shows another workspace's record to someone who is not in it.

export type MatchKind = "email" | "phone" | "domain" | "name";
export type DuplicateEntity = "organization" | "contact";
export type ContactCandidate = { email?: string | null; phone?: string | null; excludeId?: number | null };
export type OrganizationCandidate = { name?: string | null; website?: string | null; excludeId?: number | null };
export type WorkspaceMatch = { id: number; label: string; matchKind: MatchKind };
export type CrossWorkspaceWarning = { workspaceId: string; workspaceName: string; matchKind: MatchKind; recordId: number | null };

// Same rules as organizations.domain CHECK and the generated email_key, phone_key and name_key.
const DOMAIN = /^[a-z0-9.-]+\.[a-z]{2,}$/;
const MIN_PHONE_DIGITS = 7;
const FREE_MAIL = new Set(["gmail.com", "googlemail.com", "yahoo.com", "hotmail.com", "outlook.com", "live.com", "icloud.com", "aol.com", "proton.me", "protonmail.com"]);

export function emailKey(value: unknown): string | null {
  if (typeof value !== "string") return null;
  const key = value.trim().toLowerCase();
  return key.includes("@") ? key : null;
}

export function phoneKey(value: unknown): string | null {
  if (typeof value !== "string") return null;
  const digits = value.replace(/[^0-9]/g, "");
  return digits.length >= MIN_PHONE_DIGITS ? digits : null;
}

export function nameKey(value: unknown): string | null {
  if (typeof value !== "string") return null;
  return value.replace(/\s+/g, " ").trim().toLowerCase() || null;
}

// The organisation's domain from a website or a work email. Free-mail domains are ignored, or every
// Gmail contact would look like the same company.
export function domainKey(value: unknown): string | null {
  if (typeof value !== "string") return null;
  const text = value.trim().toLowerCase();
  if (!text) return null;
  let host = "";
  if (text.includes("@") && !text.includes("/")) {
    host = text.split("@").pop() ?? "";
  } else {
    try {
      host = new URL(text.includes("://") ? text : "https://" + text).hostname;
    } catch {
      return null;
    }
  }
  host = host.replace(/^www\./, "");
  return DOMAIN.test(host) && !FREE_MAIL.has(host) ? host : null;
}

export async function findContactDuplicates(ctx: WorkspaceContext, candidate: ContactCandidate): Promise<WorkspaceMatch[]> {
  const email = emailKey(candidate.email);
  const phone = phoneKey(candidate.phone);
  if (!email && !phone) return [];
  const rows = await scopedQuery<{ id: string; label: string; match_kind: MatchKind }>(
    ctx,
    "SELECT id, full_name AS label, CASE WHEN email_key = $2 THEN 'email' ELSE 'phone' END AS match_kind FROM vendre.contacts WHERE workspace_id = $1 AND archived_at IS NULL AND (email_key = $2 OR phone_key = $3) AND ($4::bigint IS NULL OR id <> $4::bigint) ORDER BY id LIMIT 20",
    [email, phone, candidate.excludeId ?? null],
  );
  return rows.map((r) => ({ id: Number(r.id), label: r.label, matchKind: r.match_kind }));
}

export async function findOrganizationDuplicates(ctx: WorkspaceContext, candidate: OrganizationCandidate): Promise<WorkspaceMatch[]> {
  const domain = domainKey(candidate.website);
  const name = nameKey(candidate.name);
  if (!domain && !name) return [];
  const rows = await scopedQuery<{ id: string; label: string; match_kind: MatchKind }>(
    ctx,
    "SELECT id, name AS label, CASE WHEN domain = $2 THEN 'domain' ELSE 'name' END AS match_kind FROM vendre.organizations WHERE workspace_id = $1 AND archived_at IS NULL AND (domain = $2 OR name_key = $3) AND ($4::bigint IS NULL OR id <> $4::bigint) ORDER BY id LIMIT 20",
    [domain, name, candidate.excludeId ?? null],
  );
  return rows.map((r) => ({ id: Number(r.id), label: r.label, matchKind: r.match_kind }));
}

type CrossRow = { id: string; workspace_id: string; workspace_name: string; match_kind: MatchKind; caller_is_member: boolean };

// Deliberately looks outside ctx.workspaceId, so it uses query() and selects only what a warning needs.
async function crossWorkspaceRows(ctx: WorkspaceContext, entity: DuplicateEntity, candidate: ContactCandidate & OrganizationCandidate): Promise<CrossRow[]> {
  const member = "EXISTS (SELECT 1 FROM vendre.workspace_members m WHERE m.workspace_id = r.workspace_id AND m.email = $4 AND m.is_active) AS caller_is_member";
  if (entity === "contact") {
    const email = emailKey(candidate.email);
    const phone = phoneKey(candidate.phone);
    if (!email && !phone) return [];
    return query<CrossRow>(
      "SELECT r.id, r.workspace_id, w.name AS workspace_name, CASE WHEN r.email_key = $2 THEN 'email' ELSE 'phone' END AS match_kind, " + member +
        " FROM vendre.contacts r JOIN vendre.workspaces w ON w.id = r.workspace_id WHERE r.workspace_id <> $1::uuid AND w.is_active AND r.archived_at IS NULL AND (r.email_key = $2 OR r.phone_key = $3) ORDER BY r.id LIMIT 20",
      [ctx.workspaceId, email, phone, ctx.email],
    );
  }
  const domain = domainKey(candidate.website);
  const name = nameKey(candidate.name);
  if (!domain && !name) return [];
  return query<CrossRow>(
    "SELECT r.id, r.workspace_id, w.name AS workspace_name, CASE WHEN r.domain = $2 THEN 'domain' ELSE 'name' END AS match_kind, " + member +
      " FROM vendre.organizations r JOIN vendre.workspaces w ON w.id = r.workspace_id WHERE r.workspace_id <> $1::uuid AND w.is_active AND r.archived_at IS NULL AND (r.domain = $2 OR r.name_key = $3) ORDER BY r.id LIMIT 20",
    [ctx.workspaceId, domain, name, ctx.email],
  );
}

// Warnings only. The other workspace's record id is shown only to someone who is a member there too.
export async function findCrossWorkspaceWarnings(ctx: WorkspaceContext, entity: DuplicateEntity, candidate: ContactCandidate & OrganizationCandidate): Promise<CrossWorkspaceWarning[]> {
  const rows = await crossWorkspaceRows(ctx, entity, candidate);
  return rows.map((r) => ({ workspaceId: r.workspace_id, workspaceName: r.workspace_name, matchKind: r.match_kind, recordId: r.caller_is_member ? Number(r.id) : null }));
}

const ENTITY_TABLES: Record<DuplicateEntity, string> = { organization: "vendre.organizations", contact: "vendre.contacts" };

// Stores the warnings for a record of the caller's workspace in vendre.duplicate_warnings and returns
// how many were new. It never touches the records themselves.
export async function recordCrossWorkspaceWarnings(ctx: WorkspaceContext, entity: DuplicateEntity, entityId: number, candidate: ContactCandidate & OrganizationCandidate): Promise<number> {
  const own = await scopedQuery(ctx, "SELECT id FROM " + ENTITY_TABLES[entity] + " WHERE workspace_id = $1 AND id = $2", [entityId]);
  if (own.length === 0) throw new WorkspaceAccessError("not_found", 404);
  let saved = 0;
  for (const r of await crossWorkspaceRows(ctx, entity, candidate)) {
    const inserted = await scopedQuery(
      ctx,
      "INSERT INTO vendre.duplicate_warnings (workspace_id, entity_type, entity_id, other_workspace_id, other_entity_id, match_kind) VALUES ($1, $2, $3, $4, $5, $6) ON CONFLICT DO NOTHING RETURNING id",
      [entity, entityId, r.workspace_id, Number(r.id), r.match_kind],
    );
    saved += inserted.length;
  }
  return saved;
}
