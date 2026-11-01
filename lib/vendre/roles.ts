// VENDRE workspace roles (VENDRE-MW-02). Keys, labels and ranks mirror vendre.roles in
// db/migrations/013_vendre_workspaces.sql; what each role may do is decided here, on the server.
export const WORKSPACE_ROLES = ["vendre_owner", "workspace_admin", "sales_manager", "sales_rep", "read_only"] as const;
export type WorkspaceRole = (typeof WORKSPACE_ROLES)[number];

export const ROLE_LABELS: Record<WorkspaceRole, string> = {
  vendre_owner: "VENDRE Owner",
  workspace_admin: "Workspace Administrator",
  sales_manager: "Sales Manager",
  sales_rep: "Sales Representative",
  read_only: "Read-only User",
};

export const ROLE_RANKS: Record<WorkspaceRole, number> = {
  vendre_owner: 100,
  workspace_admin: 80,
  sales_manager: 60,
  sales_rep: 40,
  read_only: 10,
};

// There is no "delete": VENDRE records are archived, never removed.
export const WORKSPACE_ACTIONS = ["read", "create", "update", "archive", "assign", "manage_members", "manage_workspace"] as const;
export type WorkspaceAction = (typeof WORKSPACE_ACTIONS)[number];

const PERMISSIONS: Record<WorkspaceRole, readonly WorkspaceAction[]> = {
  vendre_owner: WORKSPACE_ACTIONS,
  workspace_admin: ["read", "create", "update", "archive", "assign", "manage_members"],
  sales_manager: ["read", "create", "update", "archive", "assign"],
  sales_rep: ["read", "create", "update"],
  read_only: ["read"],
};

export function isWorkspaceRole(value: unknown): value is WorkspaceRole {
  return typeof value === "string" && (WORKSPACE_ROLES as readonly string[]).includes(value);
}

export function isWorkspaceAction(value: unknown): value is WorkspaceAction {
  return typeof value === "string" && (WORKSPACE_ACTIONS as readonly string[]).includes(value);
}

export function roleAllows(role: unknown, action: unknown): boolean {
  return isWorkspaceRole(role) && isWorkspaceAction(action) && PERMISSIONS[role].includes(action);
}

// Only a VENDRE Owner grants VENDRE Owner; anyone else who may manage members grants only
// roles below their own.
export function canGrantRole(granter: unknown, role: unknown): boolean {
  if (!isWorkspaceRole(granter) || !isWorkspaceRole(role) || !roleAllows(granter, "manage_members")) return false;
  if (granter === "vendre_owner") return true;
  return ROLE_RANKS[role] < ROLE_RANKS[granter];
}
