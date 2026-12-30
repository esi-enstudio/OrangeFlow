import type { HTMLAttributes, ReactNode } from "react";

export type AlertVariant = "error" | "success" | "info";

const variantClasses: Record<AlertVariant, string> = {
  error:
    "border-red-200 bg-red-50 text-red-700 dark:border-red-900/60 dark:bg-red-950/50 dark:text-red-300",
  success:
    "border-emerald-200 bg-emerald-50 text-emerald-700 dark:border-emerald-900/60 dark:bg-emerald-950/40 dark:text-emerald-300",
  info: "border-blue-200 bg-blue-50 text-blue-700 dark:border-blue-900/60 dark:bg-blue-950/40 dark:text-blue-300",
};

type AlertProps = HTMLAttributes<HTMLDivElement> & {
  variant?: AlertVariant;
  icon?: ReactNode;
};

export function Alert({
  variant = "info",
  icon,
  className = "",
  role,
  children,
  ...props
}: AlertProps) {
  return (
    <div
      role={role ?? (variant === "error" ? "alert" : "status")}
      className={`flex items-start gap-2 rounded-lg border px-3 py-2.5 text-[0.9231rem] ${variantClasses[variant]} ${className}`}
      {...props}
    >
      {icon}
      <div className="min-w-0">{children}</div>
    </div>
  );
}
