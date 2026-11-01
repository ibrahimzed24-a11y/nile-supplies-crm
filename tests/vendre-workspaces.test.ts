import { beforeAll, describe, expect, it } from "vitest";
import { canGrantRole, roleAllows, WORKSPACE_ROLES } from "@/lib/vendre/roles";
import { assertWorkspaceScoped, isWorkspaceId } from "@/lib/vendre/scope";
import { requireWorkspaceAccess, scopedQuery, type WorkspaceContext } from "@/lib/vendre/workspace-access";
import { domainKey, emailKey, nameKey, phoneKey } from "@/lib/vendre/duplicates";

// No database here: every case below is refused before a query would run.
beforeAll(() => {
  delete process.env.POSTGRES_URL;
  delete process.env.DATABASE_URL;
});

describe("workspace roles", () => {
  it("has the five roles", () => {
    expect(WORKSPACE_ROLES).toEqual(["vendre_owner", "workspace_admin", "sales_manager", "sales_rep", "read_only"]);
  });
  it("lets a read-only user read and nothing else", () => {
    expect(roleAllows("read_only", "read")).toBe(true);
    for (const a of ["create", "update", "archive", "assign", "manage_members", "manage_workspace"]) expect(roleAllows("read_only", a)).toBe(false);
  });
  it("keeps member and workspace management above sales roles", () => {
    expect(roleAllows("sales_rep", "create")).toBe(true);
    expect(roleAllows("sales_rep", "archive")).toBe(false);
    expect(roleAllows("sales_manager", "manage_members")).toBe(false);
    expect(roleAllows("workspace_admin", "manage_members")).toBe(true);
    expect(roleAllows("workspace_admin", "manage_workspace")).toBe(false);
    expect(roleAllows("vendre_owner", "manage_workspace")).toBe(true);
  });
  it("rejects unknown roles and actions", () => {
    expect(roleAllows("admin", "read")).toBe(false);
    expect(roleAllows("vendre_owner", "delete")).toBe(false);
    expect(roleAllows(undefined, "read")).toBe(false);
  });
  it("only grants roles below the granter, and only an owner grants owner", () => {
    expect(canGrantRole("vendre_owner", "vendre_owner")).toBe(true);
    expect(canGrantRole("workspace_admin", "sales_manager")).toBe(true);
    expect(canGrantRole("workspace_admin", "workspace_admin")).toBe(false);
    expect(canGrantRole("workspace_admin", "vendre_owner")).toBe(false);
    expect(canGrantRole("sales_manager", "read_only")).toBe(false);
  });
});

describe("assertWorkspaceScoped", () => {
  it("accepts statements limited to $1", () => {
    expect(assertWorkspaceScoped("SELECT id FROM vendre.contacts WHERE workspace_id = $1 AND id = $2")).toBe("select");
    expect(assertWorkspaceScoped("SELECT c.id FROM vendre.contacts c JOIN vendre.deals d ON d.contact_id = c.id WHERE c.workspace_id = $1")).toBe("select");
    expect(assertWorkspaceScoped("UPDATE vendre.deals SET stage = $2 WHERE workspace_id = $1 AND id = $3")).toBe("update");
    expect(assertWorkspaceScoped("INSERT INTO vendre.tasks (workspace_id, title) VALUES ($1, $2) RETURNING id")).toBe("insert");
  });
  it("refuses statements that could reach another workspace", () => {
    const bad = [
      "SELECT id FROM vendre.contacts",
      "SELECT id FROM vendre.contacts WHERE id = $1",
      "SELECT id FROM vendre.contacts WHERE workspace_id = $10",
      "SELECT id FROM vendre.contacts WHERE workspace_id <> $1",
      "UPDATE vendre.contacts SET workspace_id = $1 WHERE id = $2",
      "UPDATE vendre.contacts SET workspace_id = $2 WHERE workspace_id = $1",
      "INSERT INTO vendre.tasks (title, workspace_id) VALUES ($2, $1)",
      "INSERT INTO vendre.tasks (workspace_id, title) VALUES ($2, $3)",
      "DELETE FROM vendre.contacts WHERE workspace_id = $1",
      "WITH x AS (SELECT 1) SELECT * FROM vendre.contacts WHERE workspace_id = $1",
      "SELECT id FROM buyers WHERE workspace_id = $1",
    ];
    for (const sql of bad) expect(() => assertWorkspaceScoped(sql), sql).toThrow(/unscoped_query/);
  });
});

describe("requireWorkspaceAccess and scopedQuery", () => {
  it("answers 401 without a signed-in email", async () => {
    await expect(requireWorkspaceAccess("", "0b0f6c1e-1d3a-4c55-9a2e-6f0e8a1b2c3d", "read")).rejects.toMatchObject({ status: 401 });
  });
  it("answers 404 for a malformed workspace id", async () => {
    for (const id of ["", "1", "../agency", null, "0b0f6c1e-1d3a-4c55-9a2e-6f0e8a1b2c3d' OR '1'='1"]) {
      await expect(requireWorkspaceAccess("owner@example.com", id, "read")).rejects.toMatchObject({ status: 404 });
    }
  });
  it("refuses a hand-built context before touching the database", async () => {
    const forged = { workspaceId: "0b0f6c1e-1d3a-4c55-9a2e-6f0e8a1b2c3d", email: "x@example.com", role: "vendre_owner", action: "update" } as WorkspaceContext;
    await expect(scopedQuery(forged, "SELECT id FROM vendre.contacts WHERE workspace_id = $1")).rejects.toMatchObject({ status: 403 });
  });
  it("validates workspace ids as v4 UUIDs", () => {
    expect(isWorkspaceId("0b0f6c1e-1d3a-4c55-9a2e-6f0e8a1b2c3d")).toBe(true);
    expect(isWorkspaceId("0B0F6C1E-1D3A-4C55-9A2E-6F0E8A1B2C3D")).toBe(false);
    expect(isWorkspaceId(42)).toBe(false);
  });
});

describe("duplicate keys (mirror the generated columns of migration 014)", () => {
  it("normalises emails, phones and names", () => {
    expect(emailKey("  Sara@Example.COM ")).toBe("sara@example.com");
    expect(emailKey("no-at-sign")).toBeNull();
    expect(phoneKey("+20 (120) 345-5111")).toBe("201203455111");
    expect(phoneKey("12-34")).toBeNull();
    expect(nameKey("  Blue   Lagoon\tResort ")).toBe("blue lagoon resort");
    expect(nameKey("   ")).toBeNull();
  });
  it("takes a company domain from a website or a work email, never a free-mail one", () => {
    expect(domainKey("https://www.Example.com/about")).toBe("example.com");
    expect(domainKey("example.com")).toBe("example.com");
    expect(domainKey("sara@sales.example.com")).toBe("sales.example.com");
    expect(domainKey("someone@gmail.com")).toBeNull();
    expect(domainKey("not a url")).toBeNull();
    expect(domainKey(undefined)).toBeNull();
  });
});
