import { apiBaseUrl, csrfToken, isRecord, request } from "@/lib/auth";

export type GatewayMode = "sandbox" | "production";

export interface SupportedGatewayDriver {
  driver: string;
  name: string;
  credential_keys: string[];
  supports_recurring: boolean;
}

export interface AdminPaymentGateway {
  id: number;
  name: string;
  slug: string;
  driver: string;
  driver_name: string | null;
  merchant_id: string | null;
  mode: GatewayMode;
  mode_label: string;
  is_active: boolean;
  sort_order: number;
  supports_recurring: boolean;
  credentials_configured: Record<string, boolean>;
  created_at: string | null;
  updated_at: string | null;
}

export interface PaymentGatewayInput {
  name: string;
  driver: string;
  merchant_id?: string | null;
  credentials?: Record<string, string>;
  mode?: GatewayMode;
  is_active?: boolean;
  sort_order?: number;
}

export interface HousePaymentGateway {
  id: number;
  name: string;
  slug: string;
  driver: string;
  driver_name: string | null;
  mode: GatewayMode;
  supports_recurring: boolean;
}

export interface GatewayCheckoutInit {
  checkout: {
    id: number;
    reference: string;
    amount: string;
    currency: string;
    status: string;
  };
  redirect_url: string;
}

export interface AutoRenewalSchedule {
  id: number;
  subscription_id: number;
  is_enabled: boolean;
  next_charge_at: string | null;
  attempt_count: number;
  last_attempt_at: string | null;
  last_failure_reason: string | null;
  supports_recurring: boolean;
  gateway: {
    id: number;
    name: string;
    slug: string;
    supports_recurring: boolean;
  } | null;
  token: {
    id: number;
    label: string | null;
    created_at: string | null;
  } | null;
  updated_at: string | null;
}

export interface AutoRenewalGatewayOption {
  id: number;
  name: string;
  slug: string;
  supports_recurring: boolean;
  has_saved_token: boolean;
}

export interface AutoRenewalState {
  auto_renewal: AutoRenewalSchedule | null;
  gateways: AutoRenewalGatewayOption[];
}

const INVALID_GATEWAY = "The payment service returned invalid gateway details.";

function requireRecord(value: unknown, message: string): Record<string, unknown> {
  if (!isRecord(value)) throw new Error(message);
  return value;
}

function nullableString(value: unknown): string | null {
  return typeof value === "string" ? value : null;
}

function parseMode(value: unknown): GatewayMode {
  return value === "production" ? "production" : "sandbox";
}

function parseAdminGateway(value: unknown): AdminPaymentGateway {
  const record = requireRecord(value, INVALID_GATEWAY);

  if (
    typeof record.id !== "number" ||
    typeof record.name !== "string" ||
    typeof record.slug !== "string" ||
    typeof record.driver !== "string" ||
    typeof record.is_active !== "boolean"
  ) {
    throw new Error(INVALID_GATEWAY);
  }

  const configured: Record<string, boolean> = {};
  if (isRecord(record.credentials_configured)) {
    for (const [key, flag] of Object.entries(record.credentials_configured)) {
      configured[key] = flag === true;
    }
  }

  return {
    id: record.id,
    name: record.name,
    slug: record.slug,
    driver: record.driver,
    driver_name: nullableString(record.driver_name),
    merchant_id: nullableString(record.merchant_id),
    mode: parseMode(record.mode),
    mode_label: typeof record.mode_label === "string" ? record.mode_label : "",
    is_active: record.is_active,
    sort_order: typeof record.sort_order === "number" ? record.sort_order : 0,
    supports_recurring: record.supports_recurring === true,
    credentials_configured: configured,
    created_at: nullableString(record.created_at),
    updated_at: nullableString(record.updated_at),
  };
}

function parseSupportedDriver(value: unknown): SupportedGatewayDriver {
  const record = requireRecord(value, INVALID_GATEWAY);

  if (
    typeof record.driver !== "string" ||
    typeof record.name !== "string" ||
    !Array.isArray(record.credential_keys) ||
    record.credential_keys.some((key) => typeof key !== "string")
  ) {
    throw new Error(INVALID_GATEWAY);
  }

  return {
    driver: record.driver,
    name: record.name,
    credential_keys: record.credential_keys as string[],
    supports_recurring: record.supports_recurring === true,
  };
}

async function mutateJson(url: string, method: string, input: unknown): Promise<unknown> {
  const token = await csrfToken();
  return request(url, {
    method,
    headers: {
      "Content-Type": "application/json",
      "X-XSRF-TOKEN": token,
    },
    body: JSON.stringify(input),
  });
}

export async function getAdminPaymentGateways(): Promise<{
  gateways: AdminPaymentGateway[];
  drivers: SupportedGatewayDriver[];
}> {
  const body = requireRecord(
    await request(`${apiBaseUrl()}/api/admin/payment-gateways`),
    INVALID_GATEWAY,
  );

  if (!Array.isArray(body.payment_gateways) || !Array.isArray(body.supported_drivers)) {
    throw new Error(INVALID_GATEWAY);
  }

  return {
    gateways: body.payment_gateways.map(parseAdminGateway),
    drivers: body.supported_drivers.map(parseSupportedDriver),
  };
}

export async function createPaymentGateway(
  input: PaymentGatewayInput,
): Promise<AdminPaymentGateway> {
  const body = requireRecord(
    await mutateJson(`${apiBaseUrl()}/api/admin/payment-gateways`, "POST", input),
    INVALID_GATEWAY,
  );

  return parseAdminGateway(body.payment_gateway);
}

export async function updatePaymentGateway(
  gatewayId: number,
  input: Partial<PaymentGatewayInput>,
): Promise<AdminPaymentGateway> {
  const body = requireRecord(
    await mutateJson(`${apiBaseUrl()}/api/admin/payment-gateways/${gatewayId}`, "PATCH", input),
    INVALID_GATEWAY,
  );

  return parseAdminGateway(body.payment_gateway);
}

export async function getHousePaymentGateways(): Promise<HousePaymentGateway[]> {
  const body = requireRecord(
    await request(`${apiBaseUrl()}/api/house/payment-gateways`),
    INVALID_GATEWAY,
  );

  if (!Array.isArray(body.payment_gateways)) {
    throw new Error(INVALID_GATEWAY);
  }

  return body.payment_gateways.map((value) => {
    const record = requireRecord(value, INVALID_GATEWAY);

    if (
      typeof record.id !== "number" ||
      typeof record.name !== "string" ||
      typeof record.slug !== "string" ||
      typeof record.driver !== "string"
    ) {
      throw new Error(INVALID_GATEWAY);
    }

    return {
      id: record.id,
      name: record.name,
      slug: record.slug,
      driver: record.driver,
      driver_name: nullableString(record.driver_name),
      mode: parseMode(record.mode),
      supports_recurring: record.supports_recurring === true,
    };
  });
}

export async function initiateGatewayCheckout(
  orderId: number,
  paymentGatewayId: number,
): Promise<GatewayCheckoutInit> {
  const body = requireRecord(
    await mutateJson(`${apiBaseUrl()}/api/house/orders/${orderId}/gateway-checkout`, "POST", {
      payment_gateway_id: paymentGatewayId,
    }),
    INVALID_GATEWAY,
  );

  if (typeof body.redirect_url !== "string") {
    throw new Error(INVALID_GATEWAY);
  }

  let redirectUrl: URL;
  try {
    redirectUrl = new URL(body.redirect_url);
  } catch {
    throw new Error(INVALID_GATEWAY);
  }

  if (redirectUrl.protocol !== "https:" && redirectUrl.protocol !== "http:") {
    throw new Error(INVALID_GATEWAY);
  }

  const checkout = requireRecord(body.checkout, INVALID_GATEWAY);

  if (
    typeof checkout.id !== "number" ||
    typeof checkout.reference !== "string" ||
    typeof checkout.amount !== "string" ||
    typeof checkout.currency !== "string" ||
    typeof checkout.status !== "string"
  ) {
    throw new Error(INVALID_GATEWAY);
  }

  return {
    checkout: {
      id: checkout.id,
      reference: checkout.reference,
      amount: checkout.amount,
      currency: checkout.currency,
      status: checkout.status,
    },
    redirect_url: redirectUrl.toString(),
  };
}

function parseAutoRenewalSchedule(value: unknown): AutoRenewalSchedule | null {
  if (value === null) return null;

  const record = requireRecord(value, INVALID_GATEWAY);

  if (
    typeof record.id !== "number" ||
    typeof record.subscription_id !== "number" ||
    typeof record.is_enabled !== "boolean" ||
    typeof record.attempt_count !== "number"
  ) {
    throw new Error(INVALID_GATEWAY);
  }

  let gateway: AutoRenewalSchedule["gateway"] = null;
  if (record.gateway !== null) {
    const raw = requireRecord(record.gateway, INVALID_GATEWAY);
    if (typeof raw.id !== "number" || typeof raw.name !== "string") {
      throw new Error(INVALID_GATEWAY);
    }
    gateway = {
      id: raw.id,
      name: raw.name,
      slug: typeof raw.slug === "string" ? raw.slug : "",
      supports_recurring: raw.supports_recurring === true,
    };
  }

  let token: AutoRenewalSchedule["token"] = null;
  if (record.token !== null) {
    const raw = requireRecord(record.token, INVALID_GATEWAY);
    if (typeof raw.id !== "number") {
      throw new Error(INVALID_GATEWAY);
    }
    token = {
      id: raw.id,
      label: nullableString(raw.label),
      created_at: nullableString(raw.created_at),
    };
  }

  return {
    id: record.id,
    subscription_id: record.subscription_id,
    is_enabled: record.is_enabled,
    next_charge_at: nullableString(record.next_charge_at),
    attempt_count: record.attempt_count,
    last_attempt_at: nullableString(record.last_attempt_at),
    last_failure_reason: nullableString(record.last_failure_reason),
    supports_recurring: record.supports_recurring === true,
    gateway,
    token,
    updated_at: nullableString(record.updated_at),
  };
}

function parseAutoRenewalGateways(value: unknown): AutoRenewalGatewayOption[] {
  if (!Array.isArray(value)) {
    throw new Error(INVALID_GATEWAY);
  }

  return value.map((item) => {
    const record = requireRecord(item, INVALID_GATEWAY);
    if (typeof record.id !== "number" || typeof record.name !== "string") {
      throw new Error(INVALID_GATEWAY);
    }

    return {
      id: record.id,
      name: record.name,
      slug: typeof record.slug === "string" ? record.slug : "",
      supports_recurring: record.supports_recurring === true,
      has_saved_token: record.has_saved_token === true,
    };
  });
}

export async function getSubscriptionAutoRenewal(
  subscriptionId: number,
): Promise<AutoRenewalState> {
  const body = requireRecord(
    await request(`${apiBaseUrl()}/api/house/subscriptions/${subscriptionId}/auto-renewal`),
    INVALID_GATEWAY,
  );

  return {
    auto_renewal: parseAutoRenewalSchedule(body.auto_renewal ?? null),
    gateways: parseAutoRenewalGateways(body.gateways ?? []),
  };
}

export async function enableSubscriptionAutoRenewal(
  subscriptionId: number,
  paymentGatewayId: number,
): Promise<AutoRenewalSchedule | null> {
  const body = requireRecord(
    await mutateJson(
      `${apiBaseUrl()}/api/house/subscriptions/${subscriptionId}/auto-renewal`,
      "PUT",
      { payment_gateway_id: paymentGatewayId },
    ),
    INVALID_GATEWAY,
  );

  return parseAutoRenewalSchedule(body.auto_renewal ?? null);
}

export async function disableSubscriptionAutoRenewal(
  subscriptionId: number,
): Promise<AutoRenewalSchedule | null> {
  const token = await csrfToken();
  const body = requireRecord(
    await request(`${apiBaseUrl()}/api/house/subscriptions/${subscriptionId}/auto-renewal`, {
      method: "DELETE",
      headers: { "X-XSRF-TOKEN": token },
    }),
    INVALID_GATEWAY,
  );

  return parseAutoRenewalSchedule(body.auto_renewal ?? null);
}
