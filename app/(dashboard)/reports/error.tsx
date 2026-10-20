"use client";

export default function ReportsError({ error, reset }: { error: Error & { digest?: string }; reset: () => void }) {
  return (
    <div role="alert" className="rounded-2xl border border-red-200 bg-red-50 p-6 text-sm text-red-800">
      <h2 className="text-base font-semibold">Executive Pulse could not load</h2>
      <p className="mt-1">Nothing was changed. {error.digest ? "Reference: " + error.digest : ""}</p>
      <button type="button" onClick={reset} className="mt-4 rounded-xl bg-[#1F7A4D] px-3 py-1.5 text-sm font-medium text-white hover:bg-[#17603C] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#1E3A8A] focus-visible:ring-offset-2">
        Try again
      </button>
    </div>
  );
}
