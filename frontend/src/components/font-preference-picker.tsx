"use client";

import { useEffect, useRef, useState, type ChangeEvent } from "react";
import {
  FONT_PREFERENCES,
  FONT_PREFERENCE_STORAGE_KEY,
  normalizeFontPreference,
} from "@/lib/font-preference";

export function FontPreferencePicker() {
  const selectRef = useRef<HTMLSelectElement>(null);
  const [error, setError] = useState("");

  useEffect(() => {
    if (selectRef.current) {
      selectRef.current.value = normalizeFontPreference(
        document.documentElement.dataset.fontFamily ?? null,
      );
    }
  }, []);

  function handleChange(event: ChangeEvent<HTMLSelectElement>) {
    const preference = normalizeFontPreference(event.currentTarget.value);
    document.documentElement.dataset.fontFamily = preference;
    setError("");

    try {
      localStorage.setItem(FONT_PREFERENCE_STORAGE_KEY, preference);
    } catch {
      setError("Font changed for this session, but could not be saved.");
    }
  }

  return (
    <div className="mt-5 grid gap-4 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)] sm:items-end">
      <div>
        <label
          htmlFor="font-preference"
          className="mb-1.5 block text-[0.9231rem] font-medium text-zinc-700 dark:text-zinc-300"
        >
          Font family
        </label>
        <select
          ref={selectRef}
          id="font-preference"
          defaultValue="geist"
          onChange={handleChange}
          className="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-[1rem] text-zinc-900 outline-none transition focus:border-orange-500 focus:ring-2 focus:ring-orange-500/20 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100"
        >
          {FONT_PREFERENCES.map((preference) => (
            <option key={preference.value} value={preference.value}>
              {preference.label}
            </option>
          ))}
        </select>
        <p className="mt-1.5 text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
          Applies across OrangeFlow and is saved on this browser.
        </p>
        {error && (
          <p role="alert" className="mt-1.5 text-[0.8462rem] text-red-600 dark:text-red-400">
            {error}
          </p>
        )}
      </div>
      <div className="rounded-lg border border-zinc-200 bg-zinc-50 px-4 py-3 dark:border-zinc-700 dark:bg-zinc-800/60">
        <p className="text-[0.8462rem] font-medium text-zinc-500 dark:text-zinc-400">
          Preview
        </p>
        <p className="mt-1 text-[1.1538rem] font-semibold text-zinc-900 dark:text-zinc-100">
          Aa — OrangeFlow
        </p>
        <p className="text-[0.9231rem] text-zinc-600 dark:text-zinc-300">
          The quick brown fox jumps over the lazy dog.
        </p>
      </div>
    </div>
  );
}
