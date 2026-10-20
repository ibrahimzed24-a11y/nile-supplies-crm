"use client";

import type { ReactNode } from "react";
import { useFormStatus } from "react-dom";

// A submit button that locks while its form is being sent, so a double click cannot queue twice.
export function ActionButton({ children, className, pendingText = "Working…" }: { children: ReactNode; className: string; pendingText?: string }) {
  const { pending } = useFormStatus();
  return (
    <button type="submit" disabled={pending} aria-busy={pending} className={className + " disabled:cursor-wait disabled:opacity-60"}>
      {pending ? pendingText : children}
    </button>
  );
}
