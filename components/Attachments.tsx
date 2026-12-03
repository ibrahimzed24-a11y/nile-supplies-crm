import type { ReactNode } from "react";
import { ALLOWED_EXTENSIONS, MAX_UPLOAD_BYTES, inlineType, type AttachmentRow, type EntityType } from "@/lib/files";

export function formatBytes(value: unknown) {
  const n = Number(value);
  if (!Number.isFinite(n)) return "—";
  if (n < 1024) return `${n} B`;
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
  return `${(n / (1024 * 1024)).toFixed(1)} MB`;
}

function stamp(value: Date) {
  return value instanceof Date ? value.toISOString().slice(0, 16).replace("T", " ") + " UTC" : "—";
}

export function Notice({ tone, children }: { tone: "success" | "error"; children: ReactNode }) {
  const styles =
    tone === "success"
      ? "border-nile-100 bg-nile-50 text-nile-900"
      : "border-red-200 bg-red-50 text-red-800";
  return <div className={`rounded-xl border p-4 text-sm ${styles}`}>{children}</div>;
}

export function Card({ title, children, id }: { title: string; children: ReactNode; id?: string }) {
  return (
    <section id={id} className="space-y-3 rounded-2xl border border-stone-200/80 bg-white p-5 shadow-[0_1px_2px_rgba(15,74,42,0.05)]">
      <h2 className="font-display text-lg font-extrabold text-nile-900">{title}</h2>
      {children}
    </section>
  );
}

// Every link goes through the authenticated download route (session required), which streams the
// stored Blob file under its original filename.
export function AttachmentTable({ rows, empty }: { rows: AttachmentRow[]; empty: string }) {
  if (rows.length === 0) {
    return <p className="rounded-lg border border-dashed border-stone-300 px-4 py-5 text-center text-sm text-stone-500">{empty}</p>;
  }
  return (
    <div className="overflow-x-auto rounded-lg border border-stone-200">
      <table className="min-w-full divide-y divide-stone-200 text-sm">
        <thead className="bg-nile-50">
          <tr>
            {["File", "Type", "Size", "Uploaded", "By", ""].map((label) => (
              <th key={label} className="px-3 py-2 text-left text-xs font-semibold uppercase tracking-wide text-nile-700">
                {label}
              </th>
            ))}
          </tr>
        </thead>
        <tbody className="divide-y divide-stone-100">
          {rows.map((row) => (
            <tr key={row.id}>
              <td className="px-3 py-2">
                <a
                  href={`/api/attachments/${row.id}`}
                  className="font-medium text-nile-700 underline-offset-2 hover:underline"
                >
                  {row.original_filename}
                </a>
              </td>
              <td className="whitespace-nowrap px-3 py-2 text-stone-700">{row.document_type}</td>
              <td className="whitespace-nowrap px-3 py-2 text-stone-700">{formatBytes(row.size_bytes)}</td>
              <td className="whitespace-nowrap px-3 py-2 text-stone-700">{stamp(row.created_at)}</td>
              <td className="whitespace-nowrap px-3 py-2 text-stone-700">{row.uploaded_by ?? "—"}</td>
              <td className="whitespace-nowrap px-3 py-2 text-right">
                {inlineType(row.original_filename) ? (
                  <a
                    href={`/api/attachments/${row.id}?view=1`}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="mr-3 font-medium text-nile-700 underline-offset-2 hover:underline"
                  >
                    View
                  </a>
                ) : null}
                <a
                  href={`/api/attachments/${row.id}`}
                  className="font-medium text-nile-700 underline-offset-2 hover:underline"
                >
                  Download
                </a>
              </td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

export function UploadForm({
  entityType,
  entityId,
  uploadKey,
  documentTypes,
  fixedType,
}: {
  entityType: EntityType;
  entityId: string;
  uploadKey: string;
  documentTypes?: string[];
  fixedType?: string;
}) {
  return (
    <form
      action="/api/attachments"
      method="post"
      encType="multipart/form-data"
      className="flex flex-wrap items-end gap-3 rounded-lg bg-sand p-3"
    >
      <input type="hidden" name="entity_type" value={entityType} />
      <input type="hidden" name="entity_id" value={entityId} />
      <input type="hidden" name="upload_key" value={uploadKey} />
      {fixedType ? (
        <input type="hidden" name="document_type" value={fixedType} />
      ) : (
        <label className="text-sm text-stone-700">
          <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-stone-500">Type</span>
          <select name="document_type" className="rounded-md border border-stone-300 bg-white px-2 py-1.5 text-sm">
            {(documentTypes ?? []).map((type) => (
              <option key={type} value={type}>
                {type}
              </option>
            ))}
          </select>
        </label>
      )}
      <label className="text-sm text-stone-700">
        <span className="mb-1 block text-xs font-semibold uppercase tracking-wide text-stone-500">File</span>
        <input type="file" name="file" required accept={ALLOWED_EXTENSIONS.join(",")} className="text-sm" />
      </label>
      <button type="submit" className="rounded-md bg-nile-900 px-4 py-2 text-sm font-medium text-white hover:bg-nile-700">
        Upload
      </button>
      <p className="w-full text-xs text-stone-500">
        PDF, Excel, CSV, Word, JPG or PNG, up to {MAX_UPLOAD_BYTES / (1024 * 1024)} MB. The original filename is kept.
      </p>
    </form>
  );
}

export const UPLOAD_MESSAGES: Record<string, string> = {
  empty_file: "The file is empty. Please choose it again.",
  file_too_large: "Files must be 4 MB or smaller.",
  file_type: "That file type is not accepted. Use PDF, Excel, CSV, Word, JPG or PNG.",
  file_content: "This file does not look like a real file of its type (its contents do not match the extension). Please re-export or re-save it, then upload again.",
  file_unreadable: "The file could not be read. Please choose it again.",
  no_file: "Please choose a file to upload.",
  document_type: "Please choose a valid document type.",
  storage: "File storage is not available right now. Please try again shortly.",
  save_failed: "The file could not be saved. Please try again.",
  invalid_request: "The form expired. Please reload the page and upload again.",
};
