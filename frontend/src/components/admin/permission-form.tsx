"use client";

import { useState, type FormEvent } from "react";
import Link from "next/link";
import { Alert, Button, Input, Label, buttonClassName } from "@/components/ui";
import { AuthError } from "@/lib/auth";
import {
  saveAdminPermission,
  type AdminPermission,
} from "@/lib/permission-management";

type FieldErrors = Record<string, string[]>;

export function PermissionForm({
  permission,
  onSaved,
  cancelHref,
}: {
  permission?: AdminPermission;
  onSaved: (permission: AdminPermission) => void;
  cancelHref: string;
}) {
  const [name, setName] = useState(permission?.name ?? "");
  const [displayName, setDisplayName] = useState(permission?.display_name ?? "");
  const [module, setModule] = useState(permission?.module ?? "");
  const [description, setDescription] = useState(permission?.description ?? "");
  const [isActive, setIsActive] = useState(permission?.is_active ?? true);
  const [saving, setSaving] = useState(false);
  const [pageError, setPageError] = useState("");
  const [fieldErrors, setFieldErrors] = useState<FieldErrors>({});

  const handleSubmit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (saving) return;
    setSaving(true);
    setPageError("");
    setFieldErrors({});
    try {
      const saved = await saveAdminPermission(
        {
          ...(permission ? {} : { name: name.trim() }),
          display_name: displayName.trim() || null,
          module: module.trim() || null,
          description: description.trim() || null,
          is_active: isActive,
        },
        permission?.id,
      );
      onSaved(saved);
    } catch (submitError: unknown) {
      if (submitError instanceof AuthError) setFieldErrors(submitError.fieldErrors);
      setPageError(submitError instanceof Error ? submitError.message : "Unable to save permission.");
    } finally {
      setSaving(false);
    }
  };

  return (
    <form onSubmit={handleSubmit} className="space-y-5" noValidate>
      {pageError && <Alert variant="error">{pageError}</Alert>}
      <Label>
        Permission key
        <Input
          value={name}
          onChange={(event) => setName(event.currentTarget.value)}
          disabled={Boolean(permission)}
          required={!permission}
          maxLength={255}
          spellCheck={false}
          placeholder="stock.create"
          invalid={Boolean(fieldErrors.name?.length)}
          className="mt-1.5"
        />
        {permission && (
          <p className="mt-1 text-[0.8462rem] text-zinc-500">
            Permission keys are immutable after creation.
          </p>
        )}
        {fieldErrors.name?.[0] && (
          <p role="alert" className="mt-1 text-[0.8462rem] text-red-600">
            {fieldErrors.name[0]}
          </p>
        )}
      </Label>
      <Label>
        Display name
        <Input
          value={displayName}
          onChange={(event) => setDisplayName(event.currentTarget.value)}
          maxLength={255}
          placeholder="Create Stock"
          className="mt-1.5"
        />
      </Label>
      <Label>
        Module
        <Input
          value={module}
          onChange={(event) => setModule(event.currentTarget.value)}
          maxLength={255}
          placeholder="Stock"
          className="mt-1.5"
        />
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
      <label className="inline-flex cursor-pointer items-center gap-2 text-[0.9231rem]">
        <input
          type="checkbox"
          checked={isActive}
          onChange={(event) => setIsActive(event.currentTarget.checked)}
          className="h-4 w-4 accent-orange-600"
        />
        Permission is active
      </label>
      <div className="flex flex-wrap gap-2">
        <Button
          type="submit"
          disabled={
            saving ||
            (!permission && !name.trim())
          }
        >
          {saving ? "Saving…" : permission ? "Save permission" : "Create permission"}
        </Button>
        <Link href={cancelHref} className={buttonClassName({ variant: "secondary" })}>
          Cancel
        </Link>
      </div>
    </form>
  );
}
