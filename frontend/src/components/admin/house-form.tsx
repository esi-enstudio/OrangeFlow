"use client";

import { useState, type FormEvent } from "react";
import Link from "next/link";
import {
  Alert,
  Button,
  Input,
  Label,
  buttonClassName,
} from "@/components/ui";
import { AuthError } from "@/lib/auth";
import { saveHouse, type House, type HouseInput } from "@/lib/house-management";

type HouseDraft = {
  cluster: string;
  region: string;
  wh_region: string;
  code: string;
  name: string;
  district: string;
  email: string;
  address: string;
  lifting_date: string;
  latitude: string;
  longitude: string;
  bts_id: string;
  is_active: boolean;
};

type FieldErrors = Record<string, string[]>;

const emptyHouseDraft: HouseDraft = {
  cluster: "",
  region: "",
  wh_region: "",
  code: "",
  name: "",
  district: "",
  email: "",
  address: "",
  lifting_date: "",
  latitude: "",
  longitude: "",
  bts_id: "",
  is_active: true,
};

function houseDraft(house?: House): HouseDraft {
  if (!house) return { ...emptyHouseDraft };

  return {
    cluster: house.cluster ?? "",
    region: house.region ?? "",
    wh_region: house.wh_region ?? "",
    code: house.code,
    name: house.name,
    district: house.district ?? "",
    email: house.email ?? "",
    address: house.address ?? "",
    lifting_date: house.lifting_date ?? "",
    latitude: house.latitude ?? "",
    longitude: house.longitude ?? "",
    bts_id: house.bts_id ?? "",
    is_active: house.is_active,
  };
}

function houseInput(draft: HouseDraft): HouseInput {
  return {
    ...draft,
    cluster: draft.cluster || null,
    region: draft.region || null,
    wh_region: draft.wh_region || null,
    district: draft.district || null,
    email: draft.email || null,
    address: draft.address || null,
    lifting_date: draft.lifting_date || null,
    latitude: draft.latitude || null,
    longitude: draft.longitude || null,
    bts_id: draft.bts_id || null,
  };
}

const houseFields: ReadonlyArray<{
  key: keyof Omit<HouseDraft, "is_active">;
  label: string;
  type?: string;
  step?: string;
  inputMode?: "decimal";
  maxLength?: number;
}> = [
  { key: "code", label: "House code", maxLength: 255 },
  { key: "name", label: "House name", maxLength: 255 },
  { key: "cluster", label: "Cluster", maxLength: 255 },
  { key: "region", label: "Region", maxLength: 255 },
  { key: "wh_region", label: "Warehouse region", maxLength: 255 },
  { key: "district", label: "District", maxLength: 255 },
  { key: "email", label: "Email", type: "email", maxLength: 255 },
  { key: "address", label: "Address", maxLength: 5000 },
  { key: "lifting_date", label: "Lifting date", type: "date" },
  {
    key: "latitude",
    label: "Latitude",
    type: "number",
    step: "any",
    inputMode: "decimal",
  },
  {
    key: "longitude",
    label: "Longitude",
    type: "number",
    step: "any",
    inputMode: "decimal",
  },
  { key: "bts_id", label: "BTS ID", maxLength: 255 },
];

export function HouseForm({
  house,
  onSaved,
  cancelHref,
}: {
  house?: House;
  onSaved: (house: House) => void;
  cancelHref: string;
}) {
  const [draft, setDraft] = useState<HouseDraft>(() => houseDraft(house));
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
      const saved = await saveHouse(houseInput(draft), house?.id);
      onSaved(saved);
    } catch (error) {
      if (error instanceof AuthError) {
        setFieldErrors(error.fieldErrors);
      }
      setPageError(
        error instanceof Error ? error.message : "Unable to save this House.",
      );
    } finally {
      setSaving(false);
    }
  };

  return (
    <form onSubmit={handleSubmit} className="space-y-4" noValidate>
      {pageError && <Alert variant="error">{pageError}</Alert>}
      <div className="grid gap-3 sm:grid-cols-2">
        {houseFields.map(({ key, label, type = "text", step, inputMode, maxLength }) => (
          <Label key={key} className={key === "address" ? "sm:col-span-2" : ""}>
            {label}
            <Input
              type={type}
              step={step}
              inputMode={inputMode}
              name={key}
              autoComplete="off"
              spellCheck={key === "email" ? false : undefined}
              maxLength={maxLength}
              required={key === "code" || key === "name"}
              value={draft[key]}
              onChange={(event) => {
                const value = event.currentTarget.value;
                setDraft((current) => ({ ...current, [key]: value }));
              }}
              invalid={Boolean(fieldErrors[key]?.length)}
              className="mt-1.5"
            />
            {fieldErrors[key]?.[0] && (
              <span
                role="alert"
                className="mt-1 block text-[0.8462rem] font-normal text-red-600 dark:text-red-400"
              >
                {fieldErrors[key][0]}
              </span>
            )}
          </Label>
        ))}
      </div>
      <div className="flex flex-col items-start gap-4">
        <label className="inline-flex cursor-pointer items-center gap-2 text-[0.9231rem] text-zinc-700 dark:text-zinc-300">
          <input
            type="checkbox"
            name="is_active"
            checked={draft.is_active}
            onChange={(event) => {
              const checked = event.currentTarget.checked;
              setDraft((current) => ({ ...current, is_active: checked }));
            }}
            className="h-4 w-4 accent-orange-600"
          />
          House is active
        </label>
        {fieldErrors.is_active?.[0] && (
          <p role="alert" className="text-[0.8462rem] text-red-600 dark:text-red-400">
            {fieldErrors.is_active[0]}
          </p>
        )}
        <div className="flex flex-wrap items-center gap-2">
          <Button type="submit" disabled={saving}>
            {saving ? "Saving…" : house ? "Save House" : "Create House"}
          </Button>
          <Link
            href={cancelHref}
            className={buttonClassName({ variant: "secondary" })}
          >
            Cancel
          </Link>
        </div>
      </div>
    </form>
  );
}
