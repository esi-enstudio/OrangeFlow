import Link from "next/link";

type LogoProps = {
  light?: boolean;
};

export function Logo({ light = false }: LogoProps) {
  return (
    <Link href="/" className="inline-flex items-center gap-2">
      <span className="flex h-7 w-7 items-center justify-center rounded-lg bg-orange-600 text-[12px] font-semibold text-white shadow-sm">
        OF
      </span>
      <span
        className={`text-[15px] font-semibold tracking-tight ${
          light ? "text-white" : "text-zinc-900"
        }`}
      >
        Orange<span className="text-orange-500">Flow</span>
      </span>
    </Link>
  );
}
