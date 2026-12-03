/* eslint-disable @typescript-eslint/no-explicit-any, @next/next/no-img-element */
import { redirect } from "next/navigation";
import { requireUser } from "@/auth";
import { market, fileUrl } from "@/lib/market";

export const dynamic = "force-dynamic";

async function save(formData: FormData) {
  "use server";
  await requireUser();
  const id = String(formData.get("id"));
  const fields: Record<string, string> = {};
  for (const k of ["title", "title_ar", "description", "category", "price_value", "price_unit", "price_basis", "moq", "moq_unit", "port"]) {
    const v = formData.get(k);
    if (typeof v === "string") fields[k] = v;
  }
  await market.editProduct(id, fields);
  redirect("/market/listings");
}

export default async function Page({ params }: { params: Promise<{ id: string }> }) {
  await requireUser();
  const { id } = await params;
  const { products } = await market.products();
  const p = products.find((x) => x.id === id);
  if (!p) return <div className="p-6 text-sm text-stone-500">Listing not found.</div>;
  const photos = p.photos ? JSON.parse(p.photos) : [];
  const field = (name: string, label: string, val?: string) => (
    <label className="block text-sm">{label}
      <input name={name} defaultValue={val || ""} className="mt-1 w-full rounded-xl border border-stone-300 bg-white px-3 py-2" />
    </label>
  );
  return (
    <div>
      <h1 className="mb-4 font-display text-2xl font-extrabold text-nile-900">Edit listing</h1>
      {photos[0] && <img src={fileUrl(photos[0])} alt="" className="mb-4 max-h-48 rounded-lg object-cover" />}
      <form action={save} className="max-w-lg space-y-3">
        <input type="hidden" name="id" value={p.id} />
        {field("title", "Title (EN)", p.title)}
        {field("title_ar", "Title (AR)", p.title_ar)}
        {field("description", "Description", p.description)}
        {field("category", "Category", p.category)}
        <div className="grid grid-cols-2 gap-3">
          {field("price_value", "Price", p.price_value)}
          {field("price_unit", "Per unit", p.price_unit)}
          {field("moq", "MOQ", p.moq)}
          {field("moq_unit", "MOQ unit", p.moq_unit)}
          {field("port", "Port", p.port)}
          {field("price_basis", "Basis", p.price_basis)}
        </div>
        <button className="rounded-xl bg-nile-700 px-5 py-2.5 text-sm font-semibold text-white">Save</button>
      </form>
    </div>
  );
}
