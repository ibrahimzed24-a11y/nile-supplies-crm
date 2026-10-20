import { query } from "@/lib/db";
import { workflowEnabled } from "@/lib/workflows";
import { Card, Notice } from "@/components/Attachments";
import { Badge } from "@/components/Filters";
import { saveEta, saveTemperature } from "@/app/(dashboard)/workflows/actions";

const INPUT = "rounded-md border border-stone-300 bg-white px-2 py-1.5 text-sm w-full";
const BUTTON = "rounded-md bg-nile-900 px-4 py-2 text-sm font-medium text-white hover:bg-nile-700";
const LABEL = "mb-1 block text-xs font-semibold uppercase tracking-wide text-stone-500";

type Eta = { id: string; eta: string | null; previous_eta: string | null; source: string; note: string | null; recorded_by: string | null; created_at: string };
type Temp = { id: string; recorded_at: string; temperature_c: string; min_c: string | null; max_c: string | null; location: string | null; logger_id: string | null; note: string | null };
type Stage = { to_stage: string; changed_at: string };

// Workflows 7 and 8 on the order page: milestone history, ETA updates and temperature readings.
export async function OrderLogistics({ id, sp }: { id: string; sp: Record<string, string | string[] | undefined> }) {
  const wfError = typeof sp.wf_error === "string" ? sp.wf_error : "";
  const wfSaved = typeof sp.wf_saved === "string";
  const [tracking, logistics] = await Promise.all([workflowEnabled("order_tracking"), workflowEnabled("logistics_records")]);
  if (!tracking && !logistics) return null;
  let stages: Stage[] = [], etas: Eta[] = [], temps: Temp[] = [];
  try {
    [stages, etas, temps] = await Promise.all([
      query<Stage>("SELECT to_stage, to_char(changed_at, 'YYYY-MM-DD HH24:MI') AS changed_at FROM order_stage_history WHERE order_id = $1 ORDER BY changed_at", [id]),
      query<Eta>("SELECT id::text AS id, eta::text AS eta, previous_eta::text AS previous_eta, source, note, recorded_by, to_char(created_at, 'YYYY-MM-DD HH24:MI') AS created_at FROM order_eta_updates WHERE order_id = $1 ORDER BY created_at DESC", [id]),
      query<Temp>("SELECT id::text AS id, to_char(recorded_at, 'YYYY-MM-DD HH24:MI') AS recorded_at, temperature_c::text AS temperature_c, min_c::text AS min_c, max_c::text AS max_c, location, logger_id, note FROM order_temperature_logs WHERE order_id = $1 ORDER BY recorded_at DESC", [id]),
    ]);
  } catch {
    return null;
  }
  const outside = (t: Temp) => (t.min_c !== null && Number(t.temperature_c) < Number(t.min_c)) || (t.max_c !== null && Number(t.temperature_c) > Number(t.max_c));
  return (
    <div id="logistics" className="space-y-6">
      {wfError && <Notice tone="error">{wfError}</Notice>}
      {wfSaved && <Notice tone="success">Saved.</Notice>}
      {tracking && (
        <Card title="Milestone history">
          {stages.length === 0 ? <p className="text-sm text-stone-500">No milestone recorded since workflows were enabled.</p> : (
            <ol className="space-y-1 text-sm">{stages.map((s, i) => <li key={i}>{s.changed_at + " UTC · " + s.to_stage}</li>)}</ol>
          )}
        </Card>
      )}
      {logistics && (
        <Card title="ETA updates and temperature log">
          <form action={saveEta} className="grid gap-3 sm:grid-cols-4">
            <input type="hidden" name="order_id" value={id} />
            <label><span className={LABEL}>New ETA</span><input type="date" name="eta" className={INPUT} required /></label>
            <label><span className={LABEL}>Given by</span><select name="source" className={INPUT}><option>supplier</option><option>carrier</option><option>staff</option></select></label>
            <label className="sm:col-span-2"><span className={LABEL}>Note (e.g. vessel, booking)</span><input name="note" className={INPUT} /></label>
            <div className="sm:col-span-4"><button className={BUTTON}>Record ETA</button></div>
          </form>
          {etas.length > 0 && (
            <ul className="mt-3 space-y-1 text-sm">
              {etas.map((e) => <li key={e.id}>{e.created_at + " · ETA " + (e.eta ?? "cleared") + (e.previous_eta ? " (was " + e.previous_eta + ")" : "") + " · " + e.source + (e.note ? " · " + e.note : "")}</li>)}
            </ul>
          )}
          <form action={saveTemperature} className="mt-5 grid gap-3 border-t border-stone-100 pt-4 sm:grid-cols-4">
            <input type="hidden" name="order_id" value={id} />
            <label><span className={LABEL}>Reading time</span><input type="datetime-local" name="recorded_at" className={INPUT} required /></label>
            <label><span className={LABEL}>Temperature (C)</span><input type="number" step="0.1" name="temperature_c" className={INPUT} required /></label>
            <label><span className={LABEL}>Allowed min (C)</span><input type="number" step="0.1" name="min_c" className={INPUT} /></label>
            <label><span className={LABEL}>Allowed max (C)</span><input type="number" step="0.1" name="max_c" className={INPUT} /></label>
            <label><span className={LABEL}>Location</span><input name="location" className={INPUT} /></label>
            <label><span className={LABEL}>Logger ID</span><input name="logger_id" className={INPUT} /></label>
            <label className="sm:col-span-2"><span className={LABEL}>Note</span><input name="note" className={INPUT} /></label>
            <div className="sm:col-span-4"><button className={BUTTON}>Record reading</button></div>
          </form>
          {temps.length > 0 && (
            <ul className="mt-3 space-y-1 text-sm">
              {temps.map((t) => (
                <li key={t.id}>
                  {outside(t) && <Badge tone="red">Excursion</Badge>}{" "}
                  {t.recorded_at + " · " + t.temperature_c + " C" + (t.min_c || t.max_c ? " (allowed " + (t.min_c ?? "-") + " to " + (t.max_c ?? "-") + ")" : "") + (t.location ? " · " + t.location : "") + (t.logger_id ? " · logger " + t.logger_id : "")}
                </li>
              ))}
            </ul>
          )}
        </Card>
      )}
    </div>
  );
}
