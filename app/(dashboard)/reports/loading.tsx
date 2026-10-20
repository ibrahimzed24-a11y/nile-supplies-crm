export default function ReportsLoading() {
  const block = "animate-pulse rounded-2xl bg-white shadow-[0_1px_3px_rgba(16,24,40,0.06)]";
  return (
    <div className="-m-6 min-h-[calc(100vh-57px)] bg-[#F9FAFB] p-4 sm:p-6" aria-busy="true" aria-label="Loading Executive Pulse">
      <div className="mx-auto max-w-7xl space-y-6">
        <div className="flex flex-wrap items-end justify-between gap-4">
          <div className="h-9 w-56 animate-pulse rounded-lg bg-gray-200" />
          <div className="h-10 w-64 animate-pulse rounded-xl bg-gray-200" />
        </div>
        <div className={block + " h-14"} />
        <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
          {[0, 1, 2, 3].map((i) => (
            <div key={i} className={block + " h-44"} />
          ))}
        </div>
        <div className={block + " h-72"} />
        <div className="grid gap-4 lg:grid-cols-2">
          <div className={block + " h-64"} />
          <div className={block + " h-64"} />
        </div>
      </div>
    </div>
  );
}
