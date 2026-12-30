import type { ButtonHTMLAttributes } from "react";

export type ButtonVariant = "primary" | "secondary" | "danger" | "ghost";
export type ButtonSize = "default" | "small" | "compact" | "icon";

const baseClass =
  "inline-flex items-center justify-center gap-2 rounded-lg font-medium transition focus:outline-none focus:ring-2 disabled:cursor-not-allowed disabled:opacity-60";

const variantClasses: Record<ButtonVariant, string> = {
  primary:
    "bg-orange-600 text-white hover:bg-orange-700 focus:ring-orange-500/40 dark:hover:bg-orange-500",
  secondary:
    "border border-zinc-200 bg-white text-zinc-700 hover:bg-zinc-50 focus:ring-orange-500/40 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300 dark:hover:bg-zinc-800",
  danger:
    "border border-zinc-200 bg-white text-red-600 hover:bg-red-50 focus:ring-red-500/30 dark:border-zinc-700 dark:bg-zinc-900 dark:text-red-400 dark:hover:bg-red-950/40",
  ghost:
    "text-zinc-500 hover:bg-zinc-100 hover:text-zinc-800 focus:ring-orange-500/40 dark:text-zinc-400 dark:hover:bg-zinc-800 dark:hover:text-zinc-100",
};

const sizeClasses: Record<ButtonSize, string> = {
  default: "px-4 py-2.5 text-[1rem]",
  small: "px-3.5 py-2 text-[0.9231rem]",
  compact: "rounded-md px-2 py-1 text-[0.8462rem]",
  icon: "h-8 w-8 p-0",
};

export function buttonClassName({
  variant = "primary",
  size = "default",
  className = "",
}: {
  variant?: ButtonVariant;
  size?: ButtonSize;
  className?: string;
} = {}) {
  return `${baseClass} ${variantClasses[variant]} ${sizeClasses[size]} ${className}`;
}

type ButtonProps = ButtonHTMLAttributes<HTMLButtonElement> & {
  variant?: ButtonVariant;
  size?: ButtonSize;
};

export function Button({
  variant = "primary",
  size = "default",
  className = "",
  type = "button",
  ...props
}: ButtonProps) {
  return (
    <button
      type={type}
      className={buttonClassName({ variant, size, className })}
      {...props}
    />
  );
}
