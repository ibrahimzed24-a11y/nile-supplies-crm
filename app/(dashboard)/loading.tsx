import type { ReactNode } from "react";

// Segment-level loading state: any dashboard page that is still querying the database
// shows this skeleton instead of an empty frame (only /reports had one before).
export default function Loading(): ReactNode {
  return (
    <div className="animate-pulse space-y-6" role="status" aria-label="Loading">
      <div className="h-8 w-56 rounded-md bg-stone-200" />
      <div className="h-4 w-80 rounded-md bg-stone-100" />
      <div className="grid gap-6 md:grid-cols-3">
        <div className="h-36 rounded-xl bg-stone-200" />
        <div className="h-36 rounded-xl bg-stone-200" />
        <div className="h-36 rounded-xl bg-stone-200" />
      </div>
      <div className="h-64 rounded-xl bg-stone-200" />
    </div>
  );
}
