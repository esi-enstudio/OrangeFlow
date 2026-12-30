"use client";

import { forwardRef, type InputHTMLAttributes } from "react";

type InputProps = InputHTMLAttributes<HTMLInputElement> & {
  invalid?: boolean;
};

export const Input = forwardRef<HTMLInputElement, InputProps>(
  function Input(
    { className = "", invalid = false, "aria-invalid": ariaInvalid, ...props },
    ref,
  ) {
    return (
      <input
        ref={ref}
        aria-invalid={invalid || ariaInvalid || undefined}
        className={`w-full rounded-lg border bg-white px-3 py-2.5 text-[1rem] text-zinc-900 outline-none transition placeholder:text-zinc-400 focus:ring-2 dark:bg-zinc-900 dark:text-zinc-100 dark:placeholder:text-zinc-500 ${
          invalid
            ? "border-red-300 focus:border-red-500 focus:ring-red-500/20 dark:border-red-800 dark:focus:border-red-500"
            : "border-zinc-300 focus:border-orange-500 focus:ring-orange-500/20 dark:border-zinc-700"
        } ${className}`}
        {...props}
      />
    );
  },
);
