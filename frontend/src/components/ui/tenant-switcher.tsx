"use client";

import { Label } from "@/components/ui/label";

export type TenantOption = {
  id: string;
  name: string;
};

type TenantSwitcherProps = {
  tenants: readonly TenantOption[];
  value: string;
  onChange: (houseId: string) => void;
  label?: string;
  disabled?: boolean;
  className?: string;
};

export function TenantSwitcher({
  tenants,
  value,
  onChange,
  label = "House",
  disabled = false,
  className = "",
}: TenantSwitcherProps) {
  return (
    <div className={className}>
      <Label>
        {label}
        <select
          value={value}
          onChange={(event) => onChange(event.currentTarget.value)}
          disabled={disabled || tenants.length < 2}
          className="mt-1.5 w-full rounded-lg border border-zinc-200 bg-white px-3 py-2 text-[0.9231rem] text-zinc-800 outline-none transition focus:border-orange-500 focus:ring-2 focus:ring-orange-500/20 disabled:cursor-not-allowed disabled:bg-zinc-50 disabled:text-zinc-500 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200 dark:disabled:bg-zinc-800"
        >
          {value === "" && tenants.length > 0 && (
            <option value="" disabled>
              Select a house
            </option>
          )}
          {tenants.length === 0 ? (
            <option value="" disabled>
              No houses available
            </option>
          ) : (
            tenants.map((tenant) => (
              <option key={tenant.id} value={tenant.id}>
                {tenant.name}
              </option>
            ))
          )}
        </select>
      </Label>
    </div>
  );
}
