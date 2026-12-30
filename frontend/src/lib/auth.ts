export interface AuthUser {
  id: number;
  name: string;
  email: string;
  role: "super_admin";
}

export class AuthError extends Error {
  constructor(
    message: string,
    readonly status: number,
  ) {
    super(message);
    this.name = "AuthError";
  }
}

function apiBaseUrl(): string {
  const baseUrl = process.env.NEXT_PUBLIC_API_URL;
  if (!baseUrl) {
    throw new Error("NEXT_PUBLIC_API_URL is not configured.");
  }

  return baseUrl.replace(/\/$/, "");
}

function endpoint(path: string): string {
  return `${apiBaseUrl()}/api/auth/${path}`;
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null;
}

async function request(url: string, options: RequestInit = {}): Promise<unknown> {
  const headers = new Headers(options.headers);
  headers.set("Accept", "application/json");

  const response = await fetch(url, {
    ...options,
    credentials: "include",
    headers,
  });
  const body: unknown = response.status === 204 ? undefined : await response.json();

  if (!response.ok) {
    let message = `Authentication request failed (${response.status}).`;

    if (isRecord(body)) {
      if (
        isRecord(body.errors) &&
        Array.isArray(body.errors.email) &&
        typeof body.errors.email[0] === "string"
      ) {
        message = body.errors.email[0];
      } else if (typeof body.message === "string") {
        message = body.message;
      }
    }

    throw new AuthError(message, response.status);
  }

  return body;
}

function parseUser(body: unknown): AuthUser {
  if (!isRecord(body) || !isRecord(body.user)) {
    throw new Error("The authentication service returned an invalid user response.");
  }

  const user = body.user;
  if (
    typeof user.id !== "number" ||
    typeof user.name !== "string" ||
    typeof user.email !== "string" ||
    user.role !== "super_admin"
  ) {
    throw new Error("The authentication service returned an invalid user response.");
  }

  return {
    id: user.id,
    name: user.name,
    email: user.email,
    role: user.role,
  };
}

async function csrfToken(): Promise<string> {
  await request(`${apiBaseUrl()}/sanctum/csrf-cookie`);

  const xsrfCookie = document.cookie
    .split(";")
    .map((cookie) => cookie.trim())
    .find((cookie) => cookie.startsWith("XSRF-TOKEN="));

  if (!xsrfCookie) {
    throw new Error("The authentication service did not provide an XSRF cookie.");
  }

  return decodeURIComponent(xsrfCookie.slice("XSRF-TOKEN=".length));
}

export async function login(
  email: string,
  password: string,
  remember: boolean,
): Promise<AuthUser> {
  const token = await csrfToken();
  const body = await request(endpoint("login"), {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      "X-XSRF-TOKEN": token,
    },
    body: JSON.stringify({ email, password, remember }),
  });

  return parseUser(body);
}

export async function getCurrentUser(): Promise<AuthUser> {
  return parseUser(await request(endpoint("user")));
}

export async function logout(): Promise<void> {
  const token = await csrfToken();

  try {
    await request(endpoint("logout"), {
      method: "POST",
      headers: { "X-XSRF-TOKEN": token },
    });
  } catch (error) {
    if (error instanceof AuthError && error.status === 401) {
      return;
    }
    throw error;
  }
}
