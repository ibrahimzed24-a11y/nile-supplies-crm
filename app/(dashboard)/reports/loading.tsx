export default function ReportsLoading() {
  return (
    <div className="space-y-6" aria-busy="true" aria-label="Loading Reports & Actions">
      <div className="h-8 w-64 animate-pulse rounded bg-stone-200" />
      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        {[0, 1, 2, 3].map((i) => (
          <div key={i} className="h-28 animate-pulse rounded-lg bg-stone-200" />
        ))}
      </div>
      <div className="h-72 animate-pulse rounded-lg bg-stone-200" />
    </div>
  );
}
