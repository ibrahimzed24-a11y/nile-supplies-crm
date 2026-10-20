"use client";

export default function ReportsError({ error, reset }: { error: Error & { digest?: string }; reset: () => void }) {
  return (
    <div className="rounded-lg border border-red-200 bg-red-50 p-6 text-sm text-red-800">
      <h2 className="text-base font-semibold">Reports & Actions could not load</h2>
      <p className="mt-1">Nothing was changed. {error.digest ? "Reference: " + error.digest : ""}</p>
      <button type="button" onClick={reset} className="mt-4 rounded-md bg-nile-900 px-3 py-1.5 text-sm font-medium text-white hover:bg-nile-700">
        Try again
      </button>
    </div>
  );
}
