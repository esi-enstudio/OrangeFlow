import type { HTMLAttributes } from "react";

type CardProps = HTMLAttributes<HTMLDivElement>;

export const cardClassName =
  "rounded-xl border border-zinc-200 bg-white shadow-[0_1px_2px_rgba(16,24,40,0.03)] dark:border-zinc-800 dark:bg-zinc-900 dark:shadow-none";

export function Card({ className = "", ...props }: CardProps) {
  return (
    <div
      className={`${cardClassName} ${className}`}
      {...props}
    />
  );
}
