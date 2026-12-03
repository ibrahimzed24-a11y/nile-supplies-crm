import { NextResponse } from "next/server";

// The CRM is the marketplace admin now. The old pipeline screens (leads, quotes, orders,
// tasks, workflows) are gone; anything pointing at them lands on the marketplace queue.
const LEGACY = ["/dashboard", "/reports", "/inquiries", "/orders", "/buyers", "/tasks", "/suppliers", "/workflows"];

export function middleware(req: Request) {
  const p = new URL(req.url).pathname;
  if (LEGACY.some((l) => p === l || p.startsWith(l + "/"))) {
    return NextResponse.redirect(new URL("/market/suppliers", req.url));
  }
  return NextResponse.next();
}

export const config = {
  matcher: ["/dashboard/:path*", "/reports/:path*", "/inquiries/:path*", "/orders/:path*", "/buyers/:path*", "/tasks/:path*", "/suppliers/:path*", "/workflows/:path*"],
};
