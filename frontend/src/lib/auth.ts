export interface AuthUser {
  id: number;
  name: string;
  email: string;
  role: string;
  roles: string[];
  avatarUrl: string | null;
  loginOtpEnabled: boolean;
}

export interface OtpBlockedAccount {
  id: number;
  name: string;
  email: string;
  blockedAt: string;
}

export type LoginResult =
  | { otpRequired: false; user: AuthUser }
  | { otpRequired: true; challengeId: string; email: string | null };

const SESSION_CACHE_TTL_MS = 60_000;

let sessionCache: { user: AuthUser | null; expiresAt: number } | null = null;

/**
 * Returns the cached session user synchronously when available, so client-side
 * navigation between workspace pages can render immediately. `undefined` means
 * the session has not been checked yet in this tab.
 */
export function peekSessionUser(): AuthUser | null | undefined {
  if (!sessionCache || sessionCache.expiresAt <= Date.now()) {
    return undefined;
  }

  return sessionCache.user;
}

function cacheSessionUser(user: AuthUser | null): void {
  sessionCache = { user, expiresAt: Date.now() + SESSION_CACHE_TTL_MS };
}

export function updateSessionCache(patch: Partial<AuthUser>): void {
  if (!sessionCache?.user) return;

  sessionCache = {
    user: { ...sessionCache.user, ...patch },
    expiresAt: sessionCache.expiresAt,
  };
}

export function clearSessionCache(): void {
  sessionCache = null;
}

export class AuthError extends Error {
  constructor(
    message: string,
    readonly status: number,
    readonly fieldErrors: Record<string, string[]> = {},
  ) {
    super(message);
    this.name = "AuthError";
  }
}

export function apiBaseUrl(): string {
  const baseUrl = process.env.NEXT_PUBLIC_API_URL;
  if (!baseUrl) {
    throw new Error("NEXT_PUBLIC_API_URL is not configured.");
  }

  return baseUrl.replace(/\/$/, "");
}

function endpoint(path: string): string {
  return `${apiBaseUrl()}/api/auth/${path}`;
}

function adminEndpoint(path: string): string {
  return `${apiBaseUrl()}/api/admin/${path}`;
}

export function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null;
}

export async function request(url: string, options: RequestInit = {}): Promise<unknown> {
  const headers = new Headers(options.headers);
  headers.set("Accept", "application/json");

  const response = await fetch(url, {
    ...options,
    credentials: "include",
    headers,
  });
  const body: unknown = response.status === 204 ? undefined : await response.json();

  if (!response.ok) {
    if (response.status === 401) {
      clearSessionCache();
    }

    let message = `Authentication request failed (${response.status}).`;
    const fieldErrors: Record<string, string[]> = {};

    if (isRecord(body)) {
      if (isRecord(body.errors)) {
        for (const [field, fieldMessages] of Object.entries(body.errors)) {
          if (
            Array.isArray(fieldMessages) &&
            fieldMessages.every((item) => typeof item === "string")
          ) {
            fieldErrors[field] = fieldMessages;
          }
        }
      }

      if (fieldErrors.email?.[0]) {
        message = fieldErrors.email[0];
      } else if (typeof body.message === "string") {
        message = body.message;
      }
    }

    throw new AuthError(message, response.status, fieldErrors);
  }

  return body;
}

function parseUser(body: unknown): AuthUser {
  if (!isRecord(body) || !isRecord(body.user)) {
    throw new Error("The authentication service returned an invalid user response.");
  }

  const user = body.user;
  const roles = user.roles === undefined ? [] : user.roles;
  if (
    typeof user.id !== "number" ||
    typeof user.name !== "string" ||
    typeof user.email !== "string" ||
    typeof user.role !== "string" ||
    user.role.length === 0 ||
    typeof user.login_otp_enabled !== "boolean" ||
    !Array.isArray(roles) ||
    !roles.every((role) => typeof role === "string")
  ) {
    throw new Error("The authentication service returned an invalid user response.");
  }

  return {
    id: user.id,
    name: user.name,
    email: user.email,
    role: user.role,
    roles,
    avatarUrl: typeof user.avatar_url === "string" ? user.avatar_url : null,
    loginOtpEnabled: user.login_otp_enabled,
  };
}

function parseLoginResult(body: unknown): LoginResult {
  if (isRecord(body) && body.otp_required === true) {
    if (typeof body.challenge_id !== "string" || body.challenge_id.length === 0) {
      throw new Error("The authentication service returned an invalid OTP challenge.");
    }

    return {
      otpRequired: true,
      challengeId: body.challenge_id,
      email: typeof body.email === "string" ? body.email : null,
    };
  }

  return { otpRequired: false, user: parseUser(body) };
}

export async function csrfToken(): Promise<string> {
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
  identifier: string,
  password: string,
  remember: boolean,
): Promise<LoginResult> {
  const token = await csrfToken();
  const body = await request(endpoint("login"), {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      "X-XSRF-TOKEN": token,
    },
    body: JSON.stringify({ email: identifier.trim(), password, remember }),
  });

  const result = parseLoginResult(body);
  cacheSessionUser(result.otpRequired ? null : result.user);
  return result;
}

export async function verifyLoginOtp(challengeId: string, code: string): Promise<AuthUser> {
  const token = await csrfToken();
  const body = await request(endpoint("login/verify"), {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      "X-XSRF-TOKEN": token,
    },
    body: JSON.stringify({ challenge_id: challengeId, code }),
  });

  const user = parseUser(body);
  cacheSessionUser(user);
  return user;
}

export async function resendLoginOtp(challengeId: string): Promise<void> {
  const token = await csrfToken();
  await request(endpoint("login/resend"), {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      "X-XSRF-TOKEN": token,
    },
    body: JSON.stringify({ challenge_id: challengeId }),
  });
}

export async function requestPasswordReset(email: string): Promise<void> {
  const token = await csrfToken();
  await request(endpoint("forgot-password"), {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      "X-XSRF-TOKEN": token,
    },
    body: JSON.stringify({ email }),
  });
}

export async function resetPassword(values: {
  email: string;
  token: string;
  password: string;
  password_confirmation: string;
}): Promise<void> {
  const token = await csrfToken();
  await request(endpoint("reset-password"), {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      "X-XSRF-TOKEN": token,
    },
    body: JSON.stringify(values),
  });
}

export async function updateLoginOtpSetting(enabled: boolean): Promise<boolean> {
  const token = await csrfToken();
  const body = await request(endpoint("login-otp-setting"), {
    method: "PATCH",
    headers: {
      "Content-Type": "application/json",
      "X-XSRF-TOKEN": token,
    },
    body: JSON.stringify({ enabled }),
  });

  if (!isRecord(body) || typeof body.login_otp_enabled !== "boolean") {
    throw new Error("The authentication service returned an invalid OTP setting.");
  }

  return body.login_otp_enabled;
}

export async function getSessionUser(): Promise<AuthUser | null> {
  const cached = peekSessionUser();
  if (cached !== undefined) {
    return cached;
  }

  try {
    const body = await request(endpoint("session"));

    if (isRecord(body) && body.user === null) {
      cacheSessionUser(null);
      return null;
    }

    const user = parseUser(body);
    cacheSessionUser(user);
    return user;
  } catch (error) {
    if (error instanceof AuthError && error.status === 401) {
      cacheSessionUser(null);
    }
    throw error;
  }
}

export async function getCurrentUser(): Promise<AuthUser> {
  return parseUser(await request(endpoint("user")));
}

export async function getBlockedAccounts(): Promise<OtpBlockedAccount[]> {
  const body = await request(adminEndpoint("blocked-users"));

  if (!isRecord(body) || !Array.isArray(body.users)) {
    throw new Error("The authentication service returned an invalid blocked-account list.");
  }

  return body.users.map((account) => {
    if (
      !isRecord(account) ||
      typeof account.id !== "number" ||
      typeof account.name !== "string" ||
      typeof account.email !== "string" ||
      typeof account.blocked_at !== "string"
    ) {
      throw new Error("The authentication service returned an invalid blocked account.");
    }

    return {
      id: account.id,
      name: account.name,
      email: account.email,
      blockedAt: account.blocked_at,
    };
  });
}

export async function unblockAccount(userId: number): Promise<void> {
  const token = await csrfToken();
  await request(adminEndpoint(`users/${userId}/unblock`), {
    method: "POST",
    headers: { "X-XSRF-TOKEN": token },
  });
}

export async function logout(): Promise<void> {
  const sessionUser = await getSessionUser();
  if (!sessionUser) {
    clearSessionCache();
    return;
  }

  const token = await csrfToken();

  try {
    await request(endpoint("logout"), {
      method: "POST",
      headers: { "X-XSRF-TOKEN": token },
    });
    clearSessionCache();
  } catch (error) {
    if (error instanceof AuthError && error.status === 401) {
      clearSessionCache();
      return;
    }
    throw error;
  }
}
