import Link from "next/link";

type LogoProps = {
  light?: boolean;
};

export function Logo({ light = false }: LogoProps) {
  return (
    <Link href="/" className="inline-flex items-center gap-2">
      <span className="flex h-7 w-7 items-center justify-center rounded-lg bg-orange-600 text-[0.9231rem] font-semibold text-white shadow-sm">
        OF
      </span>
      <span
        className={`text-[1.125rem] font-semibold tracking-tight ${
          light ? "text-white" : "text-zinc-900 dark:text-zinc-100"
        }`}
      >
        Orange<span className="text-orange-500">Flow</span>
      </span>
    </Link>
  );
}
