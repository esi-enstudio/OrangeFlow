import type { ComponentProps } from "react";

type TableProps = ComponentProps<"table">;
type TableSectionProps = ComponentProps<"thead">;
type TableBodyProps = ComponentProps<"tbody">;
type TableFooterProps = ComponentProps<"tfoot">;
type TableRowProps = ComponentProps<"tr">;
type TableHeadProps = ComponentProps<"th">;
type TableCellProps = ComponentProps<"td">;
type TableCaptionProps = ComponentProps<"caption">;

export function Table({ className = "", ...props }: TableProps) {
  return (
    <div className="w-full overflow-auto rounded-xl border border-zinc-200 dark:border-zinc-800">
      <table
        className={`w-full caption-bottom text-left text-[1rem] ${className}`}
        {...props}
      />
    </div>
  );
}

export function TableHeader({ className = "", ...props }: TableSectionProps) {
  return (
    <thead
      className={`border-b border-zinc-200 dark:border-zinc-800 ${className}`}
      {...props}
    />
  );
}

export function TableBody({ className = "", ...props }: TableBodyProps) {
  return (
    <tbody
      className={`[&_tr:last-child]:border-0 ${className}`}
      {...props}
    />
  );
}

export function TableFooter({ className = "", ...props }: TableFooterProps) {
  return (
    <tfoot
      className={`border-t border-zinc-200 bg-zinc-50/70 font-medium dark:border-zinc-800 dark:bg-zinc-900/60 ${className}`}
      {...props}
    />
  );
}

export function TableRow({ className = "", ...props }: TableRowProps) {
  return (
    <tr
      className={`border-b border-zinc-100 transition-colors hover:bg-zinc-50/70 dark:border-zinc-800 dark:hover:bg-zinc-800/40 ${className}`}
      {...props}
    />
  );
}

export function TableHead({ className = "", ...props }: TableHeadProps) {
  return (
    <th
      className={`h-10 px-4 text-left align-middle text-[0.8462rem] font-semibold text-zinc-500 dark:text-zinc-400 ${className}`}
      {...props}
    />
  );
}

export function TableCell({ className = "", ...props }: TableCellProps) {
  return (
    <td
      className={`px-4 py-3 align-middle text-zinc-700 dark:text-zinc-300 ${className}`}
      {...props}
    />
  );
}

export function TableCaption({ className = "", ...props }: TableCaptionProps) {
  return (
    <caption
      className={`mt-3 text-[0.8462rem] text-zinc-500 dark:text-zinc-400 ${className}`}
      {...props}
    />
  );
}
