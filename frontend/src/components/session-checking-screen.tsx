import { Spinner } from "@/components/ui";

export function SessionCheckingScreen() {
  return (
    <main className="flex min-h-screen items-center justify-center bg-[#f5f6f8] px-4 dark:bg-zinc-950">
      <section
        role="status"
        aria-live="polite"
        className="relative flex w-full max-w-[360px] flex-col items-center overflow-hidden rounded-2xl border border-zinc-200 bg-white px-6 py-8 text-center shadow-[0_8px_30px_-16px_rgba(24,24,27,0.18)] dark:border-zinc-800 dark:bg-zinc-900 dark:shadow-none"
      >
        <span
          aria-hidden="true"
          className="pointer-events-none absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-orange-500 via-orange-400 to-amber-300"
        />
        <span className="flex h-12 w-12 items-center justify-center rounded-full bg-orange-50 text-orange-600 dark:bg-orange-500/15 dark:text-orange-400">
          <Spinner className="h-5 w-5" />
        </span>
        <h1 className="mt-4 text-[1.3846rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
          Checking your session
        </h1>
        <p className="mt-1 text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
          Getting your workspace ready...
        </p>
      </section>
    </main>
  );
}
