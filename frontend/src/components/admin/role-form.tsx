"use client";

import { useEffect, useState, type FormEvent } from "react";
import Link from "next/link";
import { Alert, Badge, Button, Card, Input, Label, buttonClassName } from "@/components/ui";
import { AuthError } from "@/lib/auth";
import { getHouseOptions, getPermissions, type HouseOption, type HousePermission } from "@/lib/house-management";
import { saveAdminRole, type AdminRole } from "@/lib/role-management";

type FieldErrors = Record<string, string[]>;

export function RoleForm({
  role,
  onSaved,
  cancelHref,
}: {
  role?: AdminRole;
  onSaved: (role: AdminRole) => void;
  cancelHref: string;
}) {
  const [houses, setHouses] = useState<HouseOption[]>([]);
  const [permissions, setPermissions] = useState<HousePermission[]>([]);
  const [houseId, setHouseId] = useState(role?.house?.id ?? "");
  const [name, setName] = useState(role?.name ?? "");
  const [description, setDescription] = useState(role?.description ?? "");
  const [permissionIds, setPermissionIds] = useState<number[]>(
    role?.permissions.map((permission) => permission.id) ?? [],
  );
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [pageError, setPageError] = useState("");
  const [fieldErrors, setFieldErrors] = useState<FieldErrors>({});

  useEffect(() => {
    let active = true;
    Promise.all([getHouseOptions(), getPermissions()])
      .then(([houseList, permissionList]) => {
        if (!active) return;
        setHouses(houseList);
        setPermissions(permissionList);
      })
      .catch((loadError: unknown) => {
        if (active) {
          setPageError(loadError instanceof Error ? loadError.message : "Unable to load role options.");
        }
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
  }, []);

  const groups = permissions.reduce<Record<string, HousePermission[]>>((acc, permission) => {
    const moduleName = permission.name.includes(".")
      ? permission.name.split(".", 1)[0]
      : "General";
    acc[moduleName] ??= [];
    acc[moduleName].push(permission);
    return acc;
  }, {});

  const handleSubmit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (saving) return;
    setSaving(true);
    setPageError("");
    setFieldErrors({});
    try {
      const saved = await saveAdminRole(
        {
          ...(role ? {} : { house_id: houseId }),
          name: name.trim(),
          description: description.trim() || null,
          permission_ids: permissionIds,
        },
        role?.id,
      );
      onSaved(saved);
    } catch (submitError: unknown) {
      if (submitError instanceof AuthError) setFieldErrors(submitError.fieldErrors);
      setPageError(submitError instanceof Error ? submitError.message : "Unable to save role.");
    } finally {
      setSaving(false);
    }
  };

  return (
    <form onSubmit={handleSubmit} className="space-y-5" noValidate>
      {pageError && <Alert variant="error">{pageError}</Alert>}
      {!role && (
        <Label>
          House
          <select
            value={houseId}
            onChange={(event) => setHouseId(event.currentTarget.value)}
            required
            disabled={loading}
            className="mt-1.5 w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-[1rem] dark:border-zinc-700 dark:bg-zinc-900"
          >
            <option value="">Select a House…</option>
            {houses.map((house) => (
              <option key={house.id} value={house.id}>
                {house.name} ({house.code})
              </option>
            ))}
          </select>
        </Label>
      )}
      {role?.house && (
        <div>
          <p className="text-[0.8462rem] text-zinc-500">House</p>
          <p className="mt-1 font-medium">{role.house.name} ({role.house.code})</p>
        </div>
      )}
      <Label>
        Role name
        <Input
          value={name}
          onChange={(event) => setName(event.currentTarget.value)}
          maxLength={255}
          required
          invalid={Boolean(fieldErrors.name?.length)}
          className="mt-1.5"
        />
        {fieldErrors.name?.[0] && (
          <p role="alert" className="mt-1 text-[0.8462rem] text-red-600">{fieldErrors.name[0]}</p>
        )}
      </Label>
      <Label>
        Description
        <textarea
          value={description}
          onChange={(event) => setDescription(event.currentTarget.value)}
          maxLength={2000}
          rows={3}
          className="mt-1.5 w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-[1rem] outline-none focus:border-orange-500 focus:ring-2 focus:ring-orange-500/20 dark:border-zinc-700 dark:bg-zinc-900"
        />
      </Label>

      <fieldset className="space-y-4">
        <legend className="text-[0.9231rem] font-semibold">Permissions by module</legend>
        {Object.entries(groups).sort(([a], [b]) => a.localeCompare(b)).map(([module, modulePermissions]) => {
          const selectedCount = modulePermissions.filter((permission) => permissionIds.includes(permission.id)).length;
          return (
            <Card key={module} className="p-4">
              <div className="flex items-center justify-between gap-3">
                <h3 className="font-semibold capitalize">{module} Module</h3>
                <Badge variant={selectedCount > 0 ? "green" : "orange"}>{selectedCount} selected</Badge>
              </div>
              <div className="mt-3 grid gap-2 sm:grid-cols-2">
                {modulePermissions.map((permission) => {
                  const selected = permissionIds.includes(permission.id);
                  return (
                    <label key={permission.id} className="flex items-center justify-between gap-3 rounded-lg border border-zinc-200 px-3 py-2 dark:border-zinc-800">
                      <span className="min-w-0">
                        <span className="block break-all text-[0.9231rem] font-medium">{permission.name}</span>
                        <span className="text-[0.8462rem] text-zinc-500">{selected ? "Granted" : "Not granted"}</span>
                      </span>
                      <input
                        type="checkbox"
                        checked={selected}
                        onChange={(event) => {
                          const checked = event.currentTarget.checked;
                          setPermissionIds((current) =>
                            checked
                              ? [...current, permission.id]
                              : current.filter((permissionId) => permissionId !== permission.id),
                          );
                        }}
                        className="h-4 w-4 shrink-0 accent-orange-600"
                      />
                    </label>
                  );
                })}
              </div>
            </Card>
          );
        })}
        {permissions.length === 0 && !loading && (
          <p className="text-[0.9231rem] text-zinc-500">No permissions are available.</p>
        )}
      </fieldset>

      <div className="flex flex-wrap gap-2">
        <Button type="submit" disabled={loading || saving || (!role && !houseId) || !name.trim()}>
          {saving ? "Saving…" : role ? "Save role" : "Create role"}
        </Button>
        <Link href={cancelHref} className={buttonClassName({ variant: "secondary" })}>Cancel</Link>
      </div>
    </form>
  );
}
