import { OPS_EMAIL, emailConfigured, sendEmail } from "@/lib/email";

// Operational alert to the CRM's own mailbox (contact@nilesupplies.com). Used by the cron
// routes so a failing overnight run is visible in email instead of only in Vercel logs.
// Best-effort by design: an alert failure must never mask the original error, and test
// mode suppresses it like every other outgoing email.
export async function opsAlert(subject: string, lines: string[]): Promise<void> {
  if (!emailConfigured()) return;
  try {
    const result = await sendEmail(OPS_EMAIL, subject, subject, lines);
    if (result.error) console.error("ops: alert email failed", result.error);
  } catch (err) {
    console.error("ops: alert email failed", err instanceof Error ? err.message : String(err));
  }
}
