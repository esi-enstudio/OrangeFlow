"use client";

import Link from "next/link";
import Image from "next/image";
import { useProjectBranding } from "@/components/project-branding-provider";

type LogoProps = {
  light?: boolean;
};

export function Logo({ light = false }: LogoProps) {
  const { logoUrl } = useProjectBranding();

  return (
    <Link href="/" className="inline-flex items-center gap-2">
      {logoUrl ? (
        <Image
          src={logoUrl}
          alt=""
          width={28}
          height={28}
          unoptimized
          className="h-7 w-7 rounded-lg object-cover"
        />
      ) : (
        <span className="flex h-7 w-7 items-center justify-center rounded-lg bg-orange-600 text-[0.9231rem] font-semibold text-white shadow-sm">
          OF
        </span>
      )}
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
