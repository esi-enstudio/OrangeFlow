export const FONT_PREFERENCE_STORAGE_KEY = "orangeflow-font-family";

export const FONT_PREFERENCES = [
  { value: "geist", label: "Geist (Default)" },
  { value: "system", label: "System UI" },
  { value: "arial", label: "Arial" },
  { value: "georgia", label: "Georgia" },
] as const;

export type FontPreference = (typeof FONT_PREFERENCES)[number]["value"];

export function normalizeFontPreference(value: string | null): FontPreference {
  return FONT_PREFERENCES.find((preference) => preference.value === value)?.value ?? "geist";
}

export const fontPreferenceInitScript = `(function(){try{var k=${JSON.stringify(
  FONT_PREFERENCE_STORAGE_KEY,
)},s=localStorage.getItem(k),p=${JSON.stringify(
  FONT_PREFERENCES.map((preference) => preference.value),
)},e=document.documentElement;e.dataset.fontFamily=p.indexOf(s)!==-1?s:"geist";}catch(e){document.documentElement.dataset.fontFamily="geist";}})();`;
