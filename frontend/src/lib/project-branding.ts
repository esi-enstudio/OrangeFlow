import { apiBaseUrl, csrfToken, request } from "@/lib/auth";
import {
  isProjectLogoSizeAllowed,
  parseProjectBranding,
  type ProjectBranding,
} from "@/lib/project-branding-data";

export async function getProjectBranding(): Promise<ProjectBranding> {
  return parseProjectBranding(await request(`${apiBaseUrl()}/api/branding`));
}

export async function uploadProjectLogo(file: File): Promise<ProjectBranding> {
  if (!isProjectLogoSizeAllowed(file.size)) {
    throw new Error("The project logo must be 500 KB or smaller.");
  }

  const token = await csrfToken();
  const formData = new FormData();
  formData.append("logo", file);

  const body = await request(`${apiBaseUrl()}/api/admin/project-logo`, {
    method: "POST",
    headers: { "X-XSRF-TOKEN": token },
    body: formData,
  });

  return parseProjectBranding(body);
}
