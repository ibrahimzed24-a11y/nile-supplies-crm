import { NextResponse } from "next/server";
import { getUser } from "@/auth";
import { query } from "@/lib/db";
import { contentDisposition } from "@/lib/files";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

type Row = { original_filename: string; content_type: string | null; blob_url: string };

// Authenticated download. The Blob URL never reaches the browser; the file is streamed
// through this route under its original filename.
export async function GET(_request: Request, { params }: { params: Promise<{ id: string }> }) {
  const user = await getUser();
  if (!user) return NextResponse.json({ ok: false, error: "Sign in required." }, { status: 401 });

  const { id } = await params;
  if (!/^\d{1,18}$/.test(id)) return NextResponse.json({ ok: false, error: "Not found." }, { status: 404 });

  const rows = await query<Row>("SELECT original_filename, content_type, blob_url FROM attachments WHERE id = $1", [id]);
  const file = rows[0];
  if (!file) return NextResponse.json({ ok: false, error: "Not found." }, { status: 404 });

  const upstream = await fetch(file.blob_url, { cache: "no-store" });
  if (!upstream.ok || !upstream.body) {
    console.error("attachments: blob fetch failed", upstream.status);
    return NextResponse.json({ ok: false, error: "The file is not available right now." }, { status: 502 });
  }

  const headers = new Headers({
    "Content-Type": file.content_type || "application/octet-stream",
    "Content-Disposition": contentDisposition(file.original_filename),
    "Cache-Control": "private, no-store",
    "X-Content-Type-Options": "nosniff",
  });
  const length = upstream.headers.get("content-length");
  if (length) headers.set("Content-Length", length);
  return new Response(upstream.body, { status: 200, headers });
}
