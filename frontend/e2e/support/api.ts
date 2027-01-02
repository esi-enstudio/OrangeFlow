import { expect, type APIRequestContext, type APIResponse } from "@playwright/test";

export const apiUrl = (process.env.E2E_API_URL ?? "http://localhost:8002").replace(/\/$/, "");
export const frontendOrigin = (process.env.E2E_BASE_URL ?? "http://localhost:3000").replace(
  /\/$/,
  "",
);

export async function csrfHeaders(api: APIRequestContext): Promise<Record<string, string>> {
  const csrfResponse = await api.get("/sanctum/csrf-cookie", {
    headers: { Origin: frontendOrigin },
  });
  expect(csrfResponse.ok()).toBeTruthy();

  const state = await api.storageState();
  const cookie = state.cookies.find((entry) => entry.name === "XSRF-TOKEN");
  expect(cookie).toBeTruthy();

  return {
    Accept: "application/json",
    Origin: frontendOrigin,
    Referer: `${frontendOrigin}/`,
    "X-XSRF-TOKEN": decodeURIComponent(cookie!.value),
  };
}

export async function rawApiRequest(
  api: APIRequestContext,
  method: "GET" | "POST" | "PATCH" | "PUT" | "DELETE",
  path: string,
  data?: unknown,
): Promise<APIResponse> {
  return api.fetch(`/api${path}`, {
    method,
    headers: await csrfHeaders(api),
    ...(data === undefined ? {} : { data }),
  });
}

export async function rawMultipartApiRequest(
  api: APIRequestContext,
  method: "POST" | "PATCH" | "PUT",
  path: string,
  multipart: Record<
    string,
    string | number | boolean | { name: string; mimeType: string; buffer: Buffer }
  >,
): Promise<APIResponse> {
  return api.fetch(`/api${path}`, {
    method,
    headers: await csrfHeaders(api),
    multipart,
  });
}

export async function multipartApiRequest(
  api: APIRequestContext,
  method: "POST" | "PATCH" | "PUT",
  path: string,
  multipart: Record<
    string,
    string | number | boolean | { name: string; mimeType: string; buffer: Buffer }
  >,
): Promise<Record<string, unknown>> {
  const response = await rawMultipartApiRequest(api, method, path, multipart);

  if (!response.ok()) {
    throw new Error(
      `${method} /api${path} failed with ${response.status()}: ${await response.text()}`,
    );
  }

  return (await response.json()) as Record<string, unknown>;
}

export async function apiRequest(
  api: APIRequestContext,
  method: "GET" | "POST" | "PATCH" | "PUT" | "DELETE",
  path: string,
  data?: unknown,
): Promise<Record<string, unknown>> {
  const response = await rawApiRequest(api, method, path, data);

  if (!response.ok()) {
    throw new Error(
      `${method} /api${path} failed with ${response.status()}: ${await response.text()}`,
    );
  }

  return response.status() === 204
    ? {}
    : ((await response.json()) as Record<string, unknown>);
}

export async function apiLogin(
  api: APIRequestContext,
  email: string,
  password: string,
): Promise<void> {
  const response = await rawApiRequest(api, "POST", "/auth/login", { email, password });

  if (response.status() !== 200) {
    throw new Error(
      `API login for ${email} failed with ${response.status()}: ${await response.text()}`,
    );
  }
}
