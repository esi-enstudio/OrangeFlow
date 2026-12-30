import type { Metadata } from "next";
import Link from "next/link";
import { Logo } from "@/components/logo";
import { ArrowLeftIcon, CheckCircleIcon } from "@/components/icons";

export const metadata: Metadata = {
  title: "Signed out",
};

export default function LogoutPage() {
  return (
    <main className="flex min-h-screen flex-col items-center justify-center bg-[#f6f7f9] px-4 py-10">
      <Logo />

      <div className="mt-8 w-full max-w-[400px] rounded-2xl border border-zinc-200 bg-white p-8 text-center shadow-[0_1px_2px_rgba(16,24,40,0.04)]">
        <div className="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-emerald-50 text-emerald-600">
          <CheckCircleIcon className="h-6 w-6" />
        </div>
        <h1 className="mt-5 text-[20px] font-semibold tracking-tight text-zinc-900">
          You have been signed out
        </h1>
        <p className="mt-2 text-[13px] leading-relaxed text-zinc-500">
          Your session ended safely. Sign in again whenever you are ready to get back
          to work.
        </p>

        <Link
          href="/login"
          className="mt-7 inline-flex w-full items-center justify-center gap-2 rounded-lg bg-orange-600 px-4 py-2.5 text-[13px] font-medium text-white transition hover:bg-orange-700 focus:outline-none focus:ring-2 focus:ring-orange-500/40"
        >
          Sign in again
        </Link>
        <Link
          href="/"
          className="mt-4 inline-flex items-center gap-1.5 text-[12px] font-medium text-zinc-500 transition hover:text-zinc-800"
        >
          <ArrowLeftIcon className="h-3.5 w-3.5" />
          Back to home
        </Link>
      </div>

      <p className="mt-6 text-[11px] text-zinc-400">
        © OrangeFlow. All rights reserved.
      </p>
    </main>
  );
}
