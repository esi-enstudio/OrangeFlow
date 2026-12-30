import type { LabelHTMLAttributes } from "react";

type LabelProps = LabelHTMLAttributes<HTMLLabelElement>;

export function Label({ className = "", ...props }: LabelProps) {
  return (
    <label
      className={`mb-1.5 block text-[0.9231rem] font-medium text-zinc-700 dark:text-zinc-300 ${className}`}
      {...props}
    />
  );
}
