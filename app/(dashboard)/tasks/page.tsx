import type { Metadata } from "next";
import Link from "next/link";
import { requireUser } from "@/auth";
import { safeQuery } from "@/lib/db";
import { PageHeader } from "@/components/DataTable";
import { Badge } from "@/components/Filters";
import { dateOnly, param, type SearchParams } from "@/lib/crm";
import { completeBuyerTask } from "../buyers/actions";

export const metadata: Metadata = { title: "Tasks" };

type Task = {
  id: string;
  buyer_id: string;
  title: string;
  due_date: Date;
  status: string;
  completed_at: Date | null;
  company_name: string | null;
  contact_name: string | null;
  outreach_status: string | null;
};

export default async function TasksPage({ searchParams }: { searchParams: Promise<SearchParams> }) {
  await requireUser();
  const sp = await searchParams;
  const done = param(sp, "status", 10) === "done";
  const { rows, error } = await safeQuery<Task>(
    "SELECT t.id, t.buyer_id, t.title, t.due_date, t.status, t.completed_at, b.company_name, b.contact_name, b.outreach_status " +
      "FROM buyer_tasks t JOIN buyers b ON b.id = t.buyer_id WHERE t.status = $1 " +
      (done ? "ORDER BY t.completed_at DESC NULLS LAST LIMIT 300" : "ORDER BY t.due_date, t.id LIMIT 300"),
    [done ? "done" : "open"],
  );
  const today = new Date().toISOString().slice(0, 10);
  const tab = "rounded-md px-3 py-1.5 text-sm";

  return (
    <div className="space-y-6">
      <PageHeader title="Tasks" description="Follow-ups on buyer contacts, soonest due first." />
      <div className="flex gap-2">
        <Link href="/tasks" className={`${tab} ${done ? "border border-stone-300 text-stone-700" : "bg-nile-900 text-white"}`}>
          Open
        </Link>
        <Link href="/tasks?status=done" className={`${tab} ${done ? "bg-nile-900 text-white" : "border border-stone-300 text-stone-700"}`}>
          Done
        </Link>
      </div>
      {error ? <p className="text-sm text-red-700">{error}</p> : null}
      {rows.length ? (
        <ul className="divide-y divide-stone-100 rounded-xl border border-stone-200 bg-white text-sm">
          {rows.map((t) => {
            const due = dateOnly(t.due_date);
            return (
              <li key={t.id} className="flex items-center justify-between gap-4 px-4 py-3">
                <div className="min-w-0">
                  <p className="text-stone-800">
                    {t.title}{" "}
                    {!done && due < today ? <Badge tone="amber">Overdue</Badge> : null}
                    {!done && due === today ? <Badge tone="green">Due today</Badge> : null}
                  </p>
                  <p className="text-xs text-stone-500">
                    <Link href={`/buyers/${t.buyer_id}#tasks`} className="text-nile-700 hover:underline">
                      {[t.company_name, t.contact_name].filter(Boolean).join(" · ")}
                    </Link>
                    {" · due "}
                    {due}
                    {t.outreach_status ? ` · ${t.outreach_status}` : ""}
                  </p>
                </div>
                {done ? null : (
                  <form action={completeBuyerTask}>
                    <input type="hidden" name="task_id" value={t.id} />
                    <input type="hidden" name="back" value="tasks" />
                    <button type="submit" className="rounded-md border border-stone-300 px-2 py-1 text-xs text-stone-700 hover:bg-stone-50">
                      Mark done
                    </button>
                  </form>
                )}
              </li>
            );
          })}
        </ul>
      ) : error ? null : (
        <p className="text-sm text-stone-500">{done ? "No completed tasks yet." : "No open tasks."}</p>
      )}
    </div>
  );
}
