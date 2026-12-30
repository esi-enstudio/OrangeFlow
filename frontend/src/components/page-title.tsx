"use client";

import { usePathname } from "next/navigation";
import { getPageTitle } from "@/lib/page-title";

export function PageTitle() {
  const pathname = usePathname();

  return <title>{getPageTitle(pathname)}</title>;
}
