export interface ProjectBranding {
  logoUrl: string | null;
}

export const MAX_PROJECT_LOGO_BYTES = 500 * 1024;

export function isProjectLogoSizeAllowed(sizeBytes: number): boolean {
  return sizeBytes <= MAX_PROJECT_LOGO_BYTES;
}

export function parseProjectBranding(value: unknown): ProjectBranding {
  if (
    typeof value !== "object" ||
    value === null ||
    !("logo_url" in value) ||
    (value.logo_url !== null &&
      (typeof value.logo_url !== "string" || value.logo_url.length === 0))
  ) {
    throw new Error("The branding service returned an invalid response.");
  }

  return { logoUrl: value.logo_url };
}
