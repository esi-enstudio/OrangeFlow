import type { HTMLAttributes } from "react";

export type BadgeVariant = "orange" | "blue" | "green" | "violet";

const variantClasses: Record<BadgeVariant, string> = {
  orange:
    "border-orange-200/70 bg-orange-50 text-orange-700 dark:border-orange-800 dark:bg-orange-500/15 dark:text-orange-300",
  blue: "border-blue-200/70 bg-blue-50 text-blue-700 dark:border-blue-800 dark:bg-blue-500/15 dark:text-blue-300",
  green:
    "border-emerald-200/70 bg-emerald-50 text-emerald-700 dark:border-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300",
  violet: "border-violet-200/70 bg-violet-50 text-violet-700 dark:border-violet-800 dark:bg-violet-500/15 dark:text-violet-300",
};

type BadgeProps = HTMLAttributes<HTMLSpanElement> & {
  variant?: BadgeVariant;
};

export function Badge({
  variant = "orange",
  className = "",
  ...props
}: BadgeProps) {
  return (
    <span
      className={`inline-flex shrink-0 rounded-full border px-2 py-0.5 text-[0.8462rem] font-medium ${variantClasses[variant]} ${className}`}
      {...props}
    />
  );
}
