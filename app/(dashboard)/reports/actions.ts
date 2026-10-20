"use server";

import { revalidatePath } from "next/cache";
import { redirect } from "next/navigation";
import { getAdmin, requireUser } from "@/auth";
import { ACTIONS, completeReportAction, isActionKey, loadActionItems, queueReportAction } from "@/lib/reports";
import { runReportsSelfTest } from "@/lib/reports-selftest";

// Every action here is internal: it records a task on the record and never emails or messages anyone.

const ID = /^\d{1,18}$/;
const str = (f: FormData, k: string, max = 200) => String(f.get(k) ?? "").trim().slice(0, max);
const fail = (msg: string) => msg.replace(/[^\w .,:()'$-]/g, " ").slice(0, 200);

function back(formData: FormData, flags: Record<string, string>, hash = "#actions") {
  const params = new URLSearchParams();
  if (str(formData, "test") === "1") params.set("test", "1");
  if (str(formData, "view") === "action") params.set("view", "action");
  const stage = str(formData, "stage_filter");
  if (stage) params.set("stage", stage);
  for (const [k, v] of Object.entries(flags)) params.set(k, v);
  return "/reports?" + params.toString() + hash;
}

export async function queueAction(formData: FormData) {
  const user = await requireUser();
  const type = str(formData, "entity_type");
  const id = str(formData, "entity_id");
  const action = str(formData, "action");
  if ((type !== "inquiry" && type !== "order") || !ID.test(id) || !isActionKey(action)) {
    redirect(back(formData, { error: "That action is not valid." }));
  }
  if (ACTIONS[action].adminOnly && !(await getAdmin())) redirect(back(formData, { denied: action }));

  // Re-check the rule against live data so a stale page cannot queue the wrong step.
  const live = await loadActionItems(str(formData, "test") === "1", { type, id });
  if (live.error) redirect(back(formData, { error: fail(live.error) }));
  const item = live.rows[0];
  if (!item || item.action !== action) redirect(back(formData, { stale: "1" }));

  let queued = false;
  try {
    queued = await queueReportAction(item, user.email);
  } catch (err) {
    const msg = err instanceof Error ? err.message : "Could not queue the action";
    redirect(back(formData, { error: fail(msg.includes("crm_report_actions") ? "Run migration 008 first." : msg) }));
  }
  revalidatePath("/reports");
  redirect(back(formData, queued ? { queued: item.reference } : { dup: item.reference }));
}

export async function completeAction(formData: FormData) {
  const user = await requireUser();
  const id = str(formData, "task_id");
  if (!ID.test(id)) redirect(back(formData, { error: "That task is not valid." }));
  let done = false;
  try {
    done = await completeReportAction(id, user.email);
  } catch (err) {
    redirect(back(formData, { error: fail(err instanceof Error ? err.message : "Could not close the task") }));
  }
  revalidatePath("/reports");
  redirect(back(formData, done ? { done: "1" } : { dup: "already done" }));
}

// Diagnostics live on the admin-only /debug page, not in the business view.
export async function runSelfTest() {
  const user = await getAdmin();
  if (!user) redirect("/debug?denied=1");
  const results = await runReportsSelfTest(user.email);
  const failed = results.filter((r) => !r.pass).length;
  revalidatePath("/reports");
  revalidatePath("/debug");
  redirect("/debug?selftest=" + (results.length - failed) + "-" + failed);
}
