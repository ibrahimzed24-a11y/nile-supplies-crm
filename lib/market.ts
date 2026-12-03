/* eslint-disable @typescript-eslint/no-explicit-any, @next/next/no-img-element */
// Marketplace admin data, server-side only. The marketplace admin API is Bearer-protected;
// the secret lives in the MARKET_ADMIN_SECRET env var and never reaches the browser.
const BASE = process.env.MARKET_API_BASE || "https://nile-market.pages.dev";

async function call<T>(path: string, init?: RequestInit): Promise<T> {
  const r = await fetch(`${BASE}/api/admin${path}`, {
    ...init,
    headers: { authorization: `Bearer ${process.env.MARKET_ADMIN_SECRET ?? ""}`, "content-type": "application/json" },
    cache: "no-store",
  });
  if (!r.ok) throw new Error(`market api ${path}: ${r.status}`);
  return (await r.json()) as T;
}

export const market = {
  suppliers: () => call<{ suppliers: any[] }>("/suppliers"),
  supplier: (id: string) => call<{ supplier: any; documents: any[]; products: any[] }>(`/suppliers/${id}`),
  setSupplierStatus: (id: string, status: string) => call(`/suppliers/${id}/status`, { method: "POST", body: JSON.stringify({ status }) }),
  products: () => call<{ products: any[] }>("/products"),
  setProductStatus: (id: string, status: string, reason?: string) => call(`/products/${id}/status`, { method: "POST", body: JSON.stringify({ status, reason }) }),
  editProduct: (id: string, fields: Record<string, string>) => call(`/products/${id}/edit`, { method: "POST", body: JSON.stringify(fields) }),
  buyers: () => call<{ buyers: any[] }>("/buyers"),
  requests: () => call<{ requests: any[] }>("/requests"),
  subscriptions: () => call<{ suppliers: any[]; buyers: any[] }>("/subscriptions"),
  revenue: () => call<{ rows: any[] }>("/revenue"),
  queue: () => call<{ pending_suppliers: any[]; pending_products: any[]; past_due_suppliers: any[]; past_due_buyers: any[]; stale_requests: any[] }>("/queue"),
};

export const fileUrl = (key: string) => `${BASE}/file/${key}`;
export const fmtDate = (s?: string | null) => (s ? String(s).slice(0, 10) : "—");
