"use client";

import { useCallback, useEffect, useState, type FormEvent } from "react";
import {
  Alert,
  Badge,
  Button,
  Card,
  Input,
  Label,
  SectionHeader,
  Spinner,
} from "@/components/ui";
import { LockIcon, SlidersIcon } from "@/components/icons";
import { AuthError } from "@/lib/auth";
import {
  deleteHouseRole,
  deletePermission,
  getHouseRoles,
  getPermissions,
  saveHouseRole,
  savePermission,
  type HousePermission,
  type HouseRole,
} from "@/lib/house-management";

type FieldErrors = Record<string, string[]>;

export function HouseRolesPanel({
  houseId,
  houseName,
  onChanged,
}: {
  houseId: string;
  houseName: string;
  onChanged?: () => void;
}) {
  const [permissions, setPermissions] = useState<HousePermission[]>([]);
  const [roles, setRoles] = useState<HouseRole[]>([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [pageError, setPageError] = useState("");
  const [pageSuccess, setPageSuccess] = useState("");
  const [confirming, setConfirming] = useState<string | null>(null);
  const [roleFieldErrors, setRoleFieldErrors] = useState<FieldErrors>({});
  const [permissionFieldErrors, setPermissionFieldErrors] = useState<FieldErrors>({});
  const [newRoleName, setNewRoleName] = useState("");
  const [newRolePermissionIds, setNewRolePermissionIds] = useState<number[]>([]);
  const [editingRoleId, setEditingRoleId] = useState<number | null>(null);
  const [editingRoleName, setEditingRoleName] = useState("");
  const [editingRolePermissionIds, setEditingRolePermissionIds] = useState<number[]>([]);
  const [newPermissionName, setNewPermissionName] = useState("");
  const [permissionDrafts, setPermissionDrafts] = useState<Record<number, string>>({});

  const loadData = useCallback(async () => {
    const [roleList, permissionList] = await Promise.all([
      getHouseRoles(houseId),
      getPermissions(),
    ]);
    setRoles(roleList);
    setPermissions(permissionList);
    setPermissionDrafts(
      Object.fromEntries(permissionList.map((permission) => [permission.id, permission.name])),
    );
  }, [houseId]);

  useEffect(() => {
    let active = true;

    Promise.all([getHouseRoles(houseId), getPermissions()])
      .then(([roleList, permissionList]) => {
        if (!active) return;
        setRoles(roleList);
        setPermissions(permissionList);
        setPermissionDrafts(
          Object.fromEntries(permissionList.map((permission) => [permission.id, permission.name])),
        );
      })
      .catch((error: unknown) => {
        if (!active) return;
        setPageError(error instanceof Error ? error.message : "Unable to load House roles.");
      })
      .finally(() => {
        if (active) setLoading(false);
      });

    return () => {
      active = false;
    };
  }, [houseId]);

  const handleCreateRole = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (saving) return;
    setSaving(true);
    setPageError("");
    setPageSuccess("");
    setRoleFieldErrors({});
    try {
      await saveHouseRole(houseId, {
        name: newRoleName.trim(),
        permission_ids: newRolePermissionIds,
      });
      setNewRoleName("");
      setNewRolePermissionIds([]);
      await loadData();
      onChanged?.();
      setPageSuccess("House role created.");
    } catch (error) {
      if (error instanceof AuthError) setRoleFieldErrors(error.fieldErrors);
      setPageError(error instanceof Error ? error.message : "Unable to create this role.");
    } finally {
      setSaving(false);
    }
  };

  const handleSaveRole = async (roleId: number) => {
    if (saving) return;
    setSaving(true);
    setPageError("");
    setPageSuccess("");
    setRoleFieldErrors({});
    try {
      await saveHouseRole(
        houseId,
        { name: editingRoleName.trim(), permission_ids: editingRolePermissionIds },
        roleId,
      );
      setEditingRoleId(null);
      await loadData();
      onChanged?.();
      setPageSuccess("House role updated.");
    } catch (error) {
      if (error instanceof AuthError) setRoleFieldErrors(error.fieldErrors);
      setPageError(error instanceof Error ? error.message : "Unable to update this role.");
    } finally {
      setSaving(false);
    }
  };

  const handleDeleteRole = async (roleId: number) => {
    if (saving) return;
    setSaving(true);
    setPageError("");
    setPageSuccess("");
    try {
      await deleteHouseRole(houseId, roleId);
      await loadData();
      onChanged?.();
      setPageSuccess("House role deleted.");
    } catch (error) {
      setPageError(error instanceof Error ? error.message : "Unable to delete this role.");
      setConfirming(null);
    } finally {
      setSaving(false);
    }
  };

  const handleCreatePermission = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (saving) return;
    setSaving(true);
    setPageError("");
    setPageSuccess("");
    setPermissionFieldErrors({});
    try {
      await savePermission(newPermissionName.trim());
      setNewPermissionName("");
      await loadData();
      setPageSuccess("Permission created.");
    } catch (error) {
      if (error instanceof AuthError) setPermissionFieldErrors(error.fieldErrors);
      setPageError(error instanceof Error ? error.message : "Unable to create this permission.");
    } finally {
      setSaving(false);
    }
  };

  const handleSavePermission = async (permissionId: number) => {
    if (saving) return;
    setSaving(true);
    setPageError("");
    setPageSuccess("");
    setPermissionFieldErrors({});
    try {
      await savePermission((permissionDrafts[permissionId] ?? "").trim(), permissionId);
      await loadData();
      setPageSuccess("Permission updated.");
    } catch (error) {
      if (error instanceof AuthError) setPermissionFieldErrors(error.fieldErrors);
      setPageError(error instanceof Error ? error.message : "Unable to update this permission.");
    } finally {
      setSaving(false);
    }
  };

  const handleDeletePermission = async (permissionId: number) => {
    if (saving) return;
    setSaving(true);
    setPageError("");
    setPageSuccess("");
    try {
      await deletePermission(permissionId);
      await loadData();
      setPageSuccess("Permission deleted.");
    } catch (error) {
      setPageError(error instanceof Error ? error.message : "Unable to delete this permission.");
      setConfirming(null);
    } finally {
      setSaving(false);
    }
  };

  return (
    <div className="space-y-5">
      <div className="space-y-3" aria-live="polite">
        {pageError && <Alert variant="error">{pageError}</Alert>}
        {pageSuccess && <Alert variant="success">{pageSuccess}</Alert>}
      </div>

      <Card className="min-w-0 overflow-hidden">
        <SectionHeader
          icon={<LockIcon className="h-4 w-4" />}
          title="House roles"
          description={`Roles are private to ${houseName}; permissions come from the shared catalog.`}
        />
        <form
          onSubmit={handleCreateRole}
          className="space-y-3 border-b border-zinc-100 p-5 dark:border-zinc-800"
        >
          <Label className="block max-w-sm">
            New role name
            <Input
              type="text"
              name="new-role-name"
              autoComplete="off"
              maxLength={255}
              value={newRoleName}
              onChange={(event) => setNewRoleName(event.currentTarget.value)}
              invalid={Boolean(roleFieldErrors.name?.length)}
              className="mt-1.5"
              required
            />
          </Label>
          {roleFieldErrors.name?.[0] && (
            <p role="alert" className="text-[0.8462rem] text-red-600 dark:text-red-400">
              {roleFieldErrors.name[0]}
            </p>
          )}
          <PermissionCheckboxes
            permissions={permissions}
            selected={newRolePermissionIds}
            onChange={setNewRolePermissionIds}
            label="Role permissions"
          />
          <Button type="submit" disabled={saving || !newRoleName.trim()}>
            Create role
          </Button>
        </form>
        {loading ? (
          <div className="flex items-center gap-2 p-5 text-[0.9231rem] text-zinc-500 dark:text-zinc-400" role="status">
            <Spinner className="h-4 w-4" />
            Loading roles…
          </div>
        ) : roles.length === 0 ? (
          <div className="p-5">
            <p className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
              No roles are configured.
            </p>
          </div>
        ) : (
          <div className="divide-y divide-zinc-100 dark:divide-zinc-800">
            {roles.map((role) => {
              const confirmKey = `role-${role.id}`;
              return (
                <div key={role.id} className="p-5">
                  {editingRoleId === role.id ? (
                    <form
                      onSubmit={(event) => {
                        event.preventDefault();
                        void handleSaveRole(role.id);
                      }}
                      className="space-y-3"
                    >
                      <Label className="block max-w-sm">
                        Role name
                        <Input
                          type="text"
                          name={`edit-role-name-${role.id}`}
                          autoComplete="off"
                          maxLength={255}
                          value={editingRoleName}
                          onChange={(event) => setEditingRoleName(event.currentTarget.value)}
                          invalid={Boolean(roleFieldErrors.name?.length)}
                          disabled={role.name === "member"}
                          className="mt-1.5"
                          required
                        />
                      </Label>
                      {role.name === "member" && (
                        <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                          The default member role name cannot be changed.
                        </p>
                      )}
                      {roleFieldErrors.name?.[0] && (
                        <p role="alert" className="text-[0.8462rem] text-red-600 dark:text-red-400">
                          {roleFieldErrors.name[0]}
                        </p>
                      )}
                      <PermissionCheckboxes
                        permissions={permissions}
                        selected={editingRolePermissionIds}
                        onChange={setEditingRolePermissionIds}
                        label="Role permissions"
                      />
                      <div className="flex flex-wrap gap-2">
                        <Button type="submit" size="small" disabled={saving || !editingRoleName.trim()}>
                          Save role
                        </Button>
                        <Button
                          variant="secondary"
                          size="small"
                          disabled={saving}
                          onClick={() => {
                            setEditingRoleId(null);
                            setRoleFieldErrors({});
                          }}
                        >
                          Cancel
                        </Button>
                      </div>
                    </form>
                  ) : (
                    <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                      <div className="min-w-0 flex-1">
                        <div className="flex flex-wrap items-center gap-2">
                          <p className="font-medium text-zinc-900 dark:text-zinc-100">{role.name}</p>
                          {role.name === "member" && <Badge variant="blue">Default</Badge>}
                        </div>
                        <p className="mt-1 break-words text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                          {role.permissions.length > 0
                            ? role.permissions.map((permission) => permission.name).join(", ")
                            : "No permissions assigned"}
                        </p>
                      </div>
                      <div className="flex flex-wrap items-center gap-2">
                        {confirming === confirmKey ? (
                          <>
                            <span role="alert" className="text-[0.8462rem] text-red-600 dark:text-red-400">
                              Delete this role?
                            </span>
                            <Button
                              variant="danger"
                              size="compact"
                              disabled={saving}
                              onClick={() => void handleDeleteRole(role.id)}
                            >
                              Confirm
                            </Button>
                            <Button
                              variant="secondary"
                              size="compact"
                              disabled={saving}
                              onClick={() => setConfirming(null)}
                            >
                              Cancel
                            </Button>
                          </>
                        ) : (
                          <>
                            <Button
                              variant="secondary"
                              size="compact"
                              disabled={saving}
                              onClick={() => {
                                setEditingRoleId(role.id);
                                setEditingRoleName(role.name);
                                setEditingRolePermissionIds(
                                  role.permissions.map((permission) => permission.id),
                                );
                                setRoleFieldErrors({});
                                setConfirming(null);
                              }}
                            >
                              Edit
                            </Button>
                            <Button
                              variant="danger"
                              size="compact"
                              disabled={saving || role.name === "member"}
                              onClick={() => setConfirming(confirmKey)}
                            >
                              Delete
                            </Button>
                          </>
                        )}
                      </div>
                    </div>
                  )}
                </div>
              );
            })}
          </div>
        )}
      </Card>

      <Card className="min-w-0 overflow-hidden">
        <SectionHeader
          icon={<SlidersIcon className="h-4 w-4" />}
          title="Permission catalog"
          description="Permission definitions are shared; grants remain attached to House roles or members."
        />
        <form
          onSubmit={handleCreatePermission}
          className="border-b border-zinc-100 p-5 dark:border-zinc-800"
        >
          <div className="flex flex-col gap-3 sm:flex-row sm:items-end">
            <Label className="mb-0! max-w-sm min-w-0 flex-1">
              New permission
              <Input
                type="text"
                name="new-permission-name"
                autoComplete="off"
                spellCheck={false}
                maxLength={255}
                value={newPermissionName}
                onChange={(event) => setNewPermissionName(event.currentTarget.value)}
                invalid={Boolean(permissionFieldErrors.name?.length)}
                className="mt-1.5"
                required
              />
            </Label>
            <Button type="submit" disabled={saving || !newPermissionName.trim()}>
              Add permission
            </Button>
          </div>
          {permissionFieldErrors.name?.[0] && (
            <p role="alert" className="mt-2 text-[0.8462rem] text-red-600 dark:text-red-400">
              {permissionFieldErrors.name[0]}
            </p>
          )}
        </form>
        {permissions.length === 0 ? (
          <div className="p-5">
            <p className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
              No permissions have been created.
            </p>
          </div>
        ) : (
          <ul className="divide-y divide-zinc-100 px-5 dark:divide-zinc-800">
            {permissions.map((permission) => {
              const confirmKey = `permission-${permission.id}`;
              return (
                <li key={permission.id} className="flex flex-col gap-2 py-3 sm:flex-row sm:items-center">
                  <Input
                    type="text"
                    name={`permission-${permission.id}`}
                    autoComplete="off"
                    spellCheck={false}
                    maxLength={255}
                    value={permissionDrafts[permission.id] ?? permission.name}
                    onChange={(event) => {
                      const value = event.currentTarget.value;
                      setPermissionDrafts((current) => ({ ...current, [permission.id]: value }));
                    }}
                    aria-label={`Permission name for ${permission.name}`}
                    className="sm:max-w-sm"
                  />
                  <div className="flex flex-wrap items-center gap-2">
                    {confirming === confirmKey ? (
                      <>
                        <span role="alert" className="text-[0.8462rem] text-red-600 dark:text-red-400">
                          Delete this permission?
                        </span>
                        <Button
                          variant="danger"
                          size="compact"
                          disabled={saving}
                          onClick={() => void handleDeletePermission(permission.id)}
                        >
                          Confirm
                        </Button>
                        <Button
                          variant="secondary"
                          size="compact"
                          disabled={saving}
                          onClick={() => setConfirming(null)}
                        >
                          Cancel
                        </Button>
                      </>
                    ) : (
                      <>
                        <Button
                          variant="secondary"
                          size="compact"
                          disabled={saving}
                          onClick={() => void handleSavePermission(permission.id)}
                        >
                          Save
                        </Button>
                        <Button
                          variant="danger"
                          size="compact"
                          disabled={saving}
                          onClick={() => setConfirming(confirmKey)}
                        >
                          Delete
                        </Button>
                      </>
                    )}
                  </div>
                </li>
              );
            })}
          </ul>
        )}
      </Card>
    </div>
  );
}

function PermissionCheckboxes({
  permissions,
  selected,
  onChange,
  label,
}: {
  permissions: HousePermission[];
  selected: number[];
  onChange: (permissionIds: number[]) => void;
  label: string;
}) {
  if (permissions.length === 0) {
    return (
      <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
        Create permissions in the catalog below.
      </p>
    );
  }

  return (
    <fieldset className="space-y-2">
      <legend className="text-[0.9231rem] font-semibold">{label}</legend>
      <div className="grid gap-2 sm:grid-cols-2">
        {permissions.map((permission) => (
          <label key={permission.id} className="flex cursor-pointer items-center gap-2 text-[0.9231rem]">
            <input
              type="checkbox"
              checked={selected.includes(permission.id)}
              onChange={(event) => {
                const checked = event.currentTarget.checked;
                onChange(
                  checked
                    ? [...selected, permission.id]
                    : selected.filter((id) => id !== permission.id),
                );
              }}
              className="h-4 w-4 shrink-0 accent-orange-600"
            />
            <span className="min-w-0 break-words">{permission.name}</span>
          </label>
        ))}
      </div>
    </fieldset>
  );
}
