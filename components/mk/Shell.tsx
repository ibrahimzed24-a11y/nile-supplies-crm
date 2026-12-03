"use client";
import Link from "next/link";
import { usePathname } from "next/navigation";
import { useEffect, useState, type ReactNode } from "react";

type Item = { href: string; label: string; icon: string; badge?: number };

const ICONS: Record<string, ReactNode> = {
  suppliers: <path d="M3 21V9l9-6 9 6v12M9 21v-6h6v6" />,
  buyers: <><circle cx="9" cy="8" r="3.5" /><path d="M2.5 20c.5-3.5 3.2-5.5 6.5-5.5s6 2 6.5 5.5M17 11a3 3 0 100-6M21.5 20c-.3-2.4-1.6-4-3.5-4.8" /></>,
  subscriptions: <><rect x="3" y="5" width="18" height="14" rx="3" /><path d="M3 10h18M7 15h4" /></>,
  listings: <><path d="M4 7l8-4 8 4-8 4-8-4z" /><path d="M4 12l8 4 8-4M4 17l8 4 8-4" /></>,
  requests: <path d="M4 5h16v11H9l-5 4V5z" />,
  revenue: <path d="M4 20V10M10 20V4M16 20v-7M22 20H2" />,
  users: <><circle cx="12" cy="8" r="3.5" /><path d="M5 20c.6-3.6 3.4-5.5 7-5.5s6.4 1.9 7 5.5" /></>,
  account: <><circle cx="12" cy="12" r="3" /><path d="M12 2v3M12 19v3M2 12h3M19 12h3M5 5l2 2M17 17l2 2M19 5l-2 2M7 17l-2 2" /></>,
};
const Icon = ({ name }: { name: string }) => (
  <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden>
    {ICONS[name]}
  </svg>
);

function Brand() {
  return (
    <div className="flex items-center gap-2.5">
      <span className="flex h-9 w-9 items-center justify-center rounded-xl bg-white/10 font-display text-lg font-extrabold text-white ring-1 ring-white/15">N</span>
      <div className="leading-tight">
        <p className="font-display text-base font-extrabold tracking-tight text-white">Nile Supplies</p>
        <p className="text-[11px] font-medium uppercase tracking-[0.18em] text-orange-300">Marketplace admin</p>
      </div>
    </div>
  );
}

function NavList({ items, path, onNav }: { items: Item[]; path: string; onNav?: () => void }) {
  return (
    <nav className="space-y-1">
      {items.map((it) => {
        const active = path === it.href || path.startsWith(it.href + "/");
        return (
          <Link
            key={it.href}
            href={it.href}
            onClick={onNav}
            aria-current={active ? "page" : undefined}
            className={`flex items-center gap-3 rounded-xl px-3 py-2.5 text-[15px] font-medium transition ${
              active ? "bg-white text-nile-900 shadow-sm" : "text-white/75 hover:bg-white/10 hover:text-white"
            }`}
          >
            <Icon name={it.icon} />
            <span className="flex-1">{it.label}</span>
            {it.badge ? (
              <span className="rounded-full bg-orange-600 px-2 py-0.5 text-xs font-bold text-white">{it.badge}</span>
            ) : null}
          </Link>
        );
      })}
    </nav>
  );
}

export default function Shell({
  items,
  email,
  logout,
  children,
}: {
  items: Item[];
  email: string;
  logout: () => Promise<void>;
  children: ReactNode;
}) {
  const path = usePathname() || "";
  const [open, setOpen] = useState(false);
  useEffect(() => setOpen(false), [path]);
  useEffect(() => {
    document.body.style.overflow = open ? "hidden" : "";
  }, [open]);
  const main = items.filter((i) => i.icon !== "users" && i.icon !== "account");
  const more = items.filter((i) => i.icon === "users" || i.icon === "account");

  const Foot = (
    <div className="space-y-1 border-t border-white/10 pt-3">
      <NavList items={more} path={path} onNav={() => setOpen(false)} />
      <p className="truncate px-3 pt-2 text-xs text-white/50">{email}</p>
      <form action={logout}>
        <button className="w-full rounded-xl px-3 py-2 text-left text-sm font-medium text-white/75 hover:bg-white/10 hover:text-white">Sign out</button>
      </form>
    </div>
  );

  return (
    <div className="min-h-screen md:flex">
      <aside className="hidden w-64 shrink-0 flex-col bg-nile-900 p-4 md:sticky md:top-0 md:flex md:h-screen">
        <div className="px-2 pb-6 pt-2"><Brand /></div>
        <div className="flex-1 overflow-y-auto"><NavList items={main} path={path} /></div>
        {Foot}
      </aside>

      <header className="sticky top-0 z-30 flex items-center justify-between bg-nile-900 px-4 py-2.5 md:hidden">
        <Brand />
        <button
          onClick={() => setOpen(true)}
          aria-label="Open menu"
          className="flex h-10 w-10 items-center justify-center rounded-xl bg-white/10 text-white ring-1 ring-white/15"
        >
          <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round"><path d="M4 7h16M4 12h16M4 17h16" /></svg>
        </button>
      </header>

      {open && (
        <div className="fixed inset-0 z-40 md:hidden">
          <button aria-label="Close menu" className="absolute inset-0 bg-black/50" onClick={() => setOpen(false)} />
          <div className="absolute inset-y-0 left-0 flex w-[82%] max-w-xs flex-col bg-nile-900 p-4 shadow-2xl">
            <div className="flex items-center justify-between px-2 pb-5 pt-1">
              <Brand />
              <button onClick={() => setOpen(false)} aria-label="Close menu" className="flex h-9 w-9 items-center justify-center rounded-lg text-white/80 hover:bg-white/10">
                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round"><path d="M6 6l12 12M18 6L6 18" /></svg>
              </button>
            </div>
            <div className="flex-1 overflow-y-auto"><NavList items={main} path={path} onNav={() => setOpen(false)} /></div>
            {Foot}
          </div>
        </div>
      )}

      <main className="min-w-0 flex-1 px-4 py-5 md:px-8 md:py-8">
        <div className="mx-auto max-w-5xl">{children}</div>
      </main>
    </div>
  );
}
