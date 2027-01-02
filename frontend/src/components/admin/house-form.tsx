"use client";

import Image from "next/image";
import { useEffect, useRef, useState, type FormEvent } from "react";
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
  placeholder?: string;
  type?: string;
  step?: string;
  inputMode?: "decimal";
  maxLength?: number;
}> = [
  { key: "code", label: "House code", placeholder: "MYMVAI01", maxLength: 255 },
  { key: "name", label: "House name", placeholder: "Patwary Telecom", maxLength: 255 },
  { key: "cluster", label: "Cluster", placeholder: "e.g. North", maxLength: 255 },
  { key: "region", label: "Region", placeholder: "e.g. Dhaka", maxLength: 255 },
  { key: "wh_region", label: "Warehouse region", placeholder: "e.g. Dhaka North", maxLength: 255 },
  { key: "district", label: "District", placeholder: "e.g. Dhaka", maxLength: 255 },
  { key: "email", label: "Email", placeholder: "e.g. contact@example.com", type: "email", maxLength: 255 },
  { key: "address", label: "Address", placeholder: "e.g. Area, road, city", maxLength: 5000 },
  { key: "lifting_date", label: "Lifting date", type: "date" },
  {
    key: "latitude",
    label: "Latitude",
    placeholder: "e.g. 23.8103",
    type: "number",
    step: "any",
    inputMode: "decimal",
  },
  {
    key: "longitude",
    label: "Longitude",
    placeholder: "e.g. 90.4125",
    type: "number",
    step: "any",
    inputMode: "decimal",
  },
  { key: "bts_id", label: "BTS ID", placeholder: "DHK1054", maxLength: 255 },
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
  const [logo, setLogo] = useState<File | null>(null);
  const [banner, setBanner] = useState<File | null>(null);
  const [removeLogo, setRemoveLogo] = useState(false);
  const [removeBanner, setRemoveBanner] = useState(false);

  const handleSubmit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (saving) return;

    setSaving(true);
    setPageError("");
    setFieldErrors({});
    try {
      const saved = await saveHouse(
        {
          ...houseInput(draft),
          ...(logo ? { logo } : {}),
          ...(banner ? { banner } : {}),
          ...(removeLogo ? { remove_logo: true } : {}),
          ...(removeBanner ? { remove_banner: true } : {}),
        },
        house?.id,
      );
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
        {houseFields.map(({ key, label, placeholder, type = "text", step, inputMode, maxLength }) => (
          <Label key={key} className={key === "address" ? "sm:col-span-2" : ""}>
            {label}
            <Input
              type={type}
              step={step}
              inputMode={inputMode}
              placeholder={house ? undefined : placeholder}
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
      <div className="grid gap-4 sm:grid-cols-2">
        <HouseImageField
          name="logo"
          label="House logo"
          existingUrl={house?.logo_url ?? null}
          file={logo}
          onFileChange={(file) => {
            setLogo(file);
            if (file) setRemoveLogo(false);
          }}
          removing={removeLogo}
          onRemovingChange={setRemoveLogo}
          error={fieldErrors.logo?.[0]}
        />
        <HouseImageField
          name="banner"
          label="House banner"
          existingUrl={house?.banner_url ?? null}
          file={banner}
          onFileChange={(file) => {
            setBanner(file);
            if (file) setRemoveBanner(false);
          }}
          removing={removeBanner}
          onRemovingChange={setRemoveBanner}
          error={fieldErrors.banner?.[0]}
        />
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

function HouseImageField({
  name,
  label,
  existingUrl,
  file,
  onFileChange,
  removing,
  onRemovingChange,
  error,
}: {
  name: "logo" | "banner";
  label: string;
  existingUrl: string | null;
  file: File | null;
  onFileChange: (file: File | null) => void;
  removing: boolean;
  onRemovingChange: (removing: boolean) => void;
  error?: string;
}) {
  const inputRef = useRef<HTMLInputElement>(null);
  const [previewUrl, setPreviewUrl] = useState<string | null>(null);
  const previewUrlRef = useRef<string | null>(null);

  useEffect(() => {
    return () => {
      if (previewUrlRef.current) URL.revokeObjectURL(previewUrlRef.current);
    };
  }, []);

  const setSelectedFile = (selectedFile: File | null) => {
    if (previewUrlRef.current) URL.revokeObjectURL(previewUrlRef.current);
    const url = selectedFile ? URL.createObjectURL(selectedFile) : null;
    previewUrlRef.current = url;
    setPreviewUrl(url);
    onFileChange(selectedFile);
  };

  const clearFile = () => {
    setSelectedFile(null);
    if (inputRef.current) inputRef.current.value = "";
  };
  const imageUrl = file ? previewUrl : removing ? null : existingUrl;

  return (
    <div className="space-y-2">
      <Label>
        {label}
        <Input
          ref={inputRef}
          type="file"
          name={name}
          accept="image/jpeg,image/png,image/webp"
          onChange={(event) => {
            const selectedFile = event.currentTarget.files?.[0] ?? null;
            setSelectedFile(selectedFile);
            if (selectedFile) onRemovingChange(false);
          }}
          aria-invalid={Boolean(error)}
          className="mt-1.5"
        />
      </Label>
      <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
        JPG, PNG, or WebP; maximum 5 MB. Images are stored as optimized WebP.
      </p>
      {imageUrl && (
        <Image
          src={imageUrl}
          alt={`${label} preview`}
          width={240}
          height={140}
          unoptimized
          className="max-h-36 w-auto max-w-full rounded-lg border border-zinc-200 object-contain dark:border-zinc-700"
        />
      )}
      <div className="flex flex-wrap gap-2">
        {file && (
          <Button type="button" variant="secondary" size="small" onClick={clearFile}>
            Clear selected {name}
          </Button>
        )}
        {existingUrl && !file && (
          <Button
            type="button"
            variant="secondary"
            size="small"
            onClick={() => onRemovingChange(!removing)}
          >
            {removing ? `Keep current ${name}` : `Remove current ${name}`}
          </Button>
        )}
      </div>
      {error && (
        <p role="alert" className="text-[0.8462rem] text-red-600 dark:text-red-400">
          {error}
        </p>
      )}
    </div>
  );
}
