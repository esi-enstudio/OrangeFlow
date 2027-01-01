import { AuthError, apiBaseUrl, csrfToken, isRecord, request } from "@/lib/auth";

export type PaymentMethodType = "bkash" | "nagad" | "bank_transfer" | "other";

export const PAYMENT_METHOD_TYPES: ReadonlyArray<{
  value: PaymentMethodType;
  label: string;
}> = [
  { value: "bkash", label: "bKash" },
  { value: "nagad", label: "Nagad" },
  { value: "bank_transfer", label: "Bank Transfer" },
  { value: "other", label: "Other Manual Method" },
];

export interface PaymentMethod {
  id: number;
  name: string;
  payment_type: PaymentMethodType;
  payment_type_label: string;
  account_number: string;
  account_type: string;
  instructions: string | null;
  logo_url: string | null;
  is_active: boolean;
  requires_sender_number: boolean;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface PaymentMethodInput {
  name: string;
  payment_type: PaymentMethodType;
  account_number: string;
  account_type: string;
  instructions?: string | null;
  is_active?: boolean;
}

export interface PaymentConfig {
  screenshot_required: boolean;
  screenshot_max_size_kb: number;
  screenshot_mime_types: string[];
}

export interface PaymentOrderSummary {
  id: number;
  order_number: string;
  status: string;
  status_label: string | null;
  total: string;
  currency: string;
}

export interface PaymentMethodSnapshot {
  id: number;
  name: string | null;
  payment_type: PaymentMethodType | null;
  payment_type_label: string | null;
  account_number: string | null;
  account_type: string | null;
  instructions: string | null;
  logo_url: string | null;
  requires_sender_number: boolean;
}

export interface PaymentSubmission {
  id: number;
  order_id: number;
  order: PaymentOrderSummary | null;
  payment_method: PaymentMethodSnapshot;
  amount: string;
  currency: string;
  sender_number: string | null;
  transaction_id: string;
  payment_date: string | null;
  note: string | null;
  status: "pending_verification" | "approved" | "rejected";
  status_label: string;
  proof_available: boolean;
  proof_url: string | null;
  submitted_by: { id: number; name: string } | null;
  verified_by: { id: number; name: string } | null;
  verified_at: string | null;
  rejection_reason: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface PaymentListMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface PaymentListResult {
  payments: PaymentSubmission[];
  meta: PaymentListMeta;
}

export interface AdminPaymentHouse {
  id: string;
  name: string | null;
  code: string | null;
  email: string | null;
  address: string | null;
  district: string | null;
  region: string | null;
  is_active: boolean;
}

export interface AdminPaymentOrder extends PaymentOrderSummary {
  plan: {
    id: number | null;
    name: string | null;
    slug: string | null;
    description: string | null;
  } | null;
  billing_cycle: string | null;
  duration_days: number | null;
  plan_price: string | null;
  subtotal: string | null;
  total_discount: string | null;
  tax_amount: string | null;
  order_date: string | null;
  created_at: string | null;
  expires_at: string | null;
}

export interface AdminPaymentSubmission extends PaymentSubmission {
  house: AdminPaymentHouse | null;
  order: AdminPaymentOrder | null;
}

export interface AdminPaymentListResult {
  payments: AdminPaymentSubmission[];
  meta: PaymentListMeta;
}

export interface PaymentSummary {
  total_payments: number;
  pending_payments: number;
  approved_payments: number;
  rejected_payments: number;
  total_collected_amount: string;
  currency: string;
}

export interface AdminPaymentListParams {
  status?: string;
  houseId?: string;
  orderId?: number;
  transactionId?: string;
  page?: number;
  perPage?: number;
}

export interface PaymentSubmissionInput {
  payment_method_id: number;
  amount: string;
  sender_number?: string | null;
  transaction_id: string;
  payment_date: string;
  note?: string | null;
}

const VALID_METHOD_TYPES: readonly string[] = [
  "bkash",
  "nagad",
  "bank_transfer",
  "other",
];

function requireRecord(value: unknown, message: string): Record<string, unknown> {
  if (!isRecord(value)) {
    throw new Error(message);
  }

  return value;
}

function nullableString(value: unknown, message: string): string | null {
  if (value === null) return null;
  if (typeof value !== "string") {
    throw new Error(message);
  }

  return value;
}

function parseMethodType(value: unknown, message: string): PaymentMethodType {
  if (typeof value === "string" && VALID_METHOD_TYPES.includes(value)) {
    return value as PaymentMethodType;
  }

  throw new Error(message);
}

function parsePaymentMethod(value: unknown): PaymentMethod {
  const message = "The payment service returned an invalid payment method.";
  const method = requireRecord(value, message);

  if (
    typeof method.id !== "number" ||
    typeof method.name !== "string" ||
    typeof method.account_number !== "string" ||
    typeof method.account_type !== "string" ||
    typeof method.is_active !== "boolean" ||
    typeof method.requires_sender_number !== "boolean"
  ) {
    throw new Error(message);
  }

  return {
    id: method.id,
    name: method.name,
    payment_type: parseMethodType(method.payment_type, message),
    payment_type_label:
      typeof method.payment_type_label === "string" ? method.payment_type_label : "",
    account_number: method.account_number,
    account_type: method.account_type,
    instructions: nullableString(method.instructions, message),
    logo_url: nullableString(method.logo_url, message),
    is_active: method.is_active,
    requires_sender_number: method.requires_sender_number,
    created_at: nullableString(method.created_at, message),
    updated_at: nullableString(method.updated_at, message),
  };
}

function parsePaymentConfig(value: unknown): PaymentConfig {
  const message = "The payment service returned an invalid payment configuration.";
  const config = requireRecord(value, message);

  if (
    typeof config.screenshot_required !== "boolean" ||
    typeof config.screenshot_max_size_kb !== "number" ||
    !Array.isArray(config.screenshot_mime_types) ||
    !config.screenshot_mime_types.every((item) => typeof item === "string")
  ) {
    throw new Error(message);
  }

  return {
    screenshot_required: config.screenshot_required,
    screenshot_max_size_kb: config.screenshot_max_size_kb,
    screenshot_mime_types: config.screenshot_mime_types,
  };
}

function parsePaymentOrder(value: unknown): PaymentOrderSummary | null {
  if (value === null) return null;

  const message = "The payment service returned an invalid order summary.";
  const order = requireRecord(value, message);

  if (
    typeof order.id !== "number" ||
    typeof order.order_number !== "string" ||
    typeof order.status !== "string" ||
    typeof order.total !== "string" ||
    typeof order.currency !== "string"
  ) {
    throw new Error(message);
  }

  return {
    id: order.id,
    order_number: order.order_number,
    status: order.status,
    status_label: nullableString(order.status_label, message),
    total: order.total,
    currency: order.currency,
  };
}

function parsePaymentMethodSnapshot(value: unknown): PaymentMethodSnapshot {
  const message = "The payment service returned an invalid payment method snapshot.";
  const method = requireRecord(value, message);

  if (typeof method.id !== "number" || typeof method.requires_sender_number !== "boolean") {
    throw new Error(message);
  }

  const rawType = method.payment_type;

  return {
    id: method.id,
    name: nullableString(method.name, message),
    payment_type:
      typeof rawType === "string" && VALID_METHOD_TYPES.includes(rawType)
        ? (rawType as PaymentMethodType)
        : null,
    payment_type_label: nullableString(method.payment_type_label, message),
    account_number: nullableString(method.account_number, message),
    account_type: nullableString(method.account_type, message),
    instructions: nullableString(method.instructions, message),
    logo_url: nullableString(method.logo_url, message),
    requires_sender_number: method.requires_sender_number,
  };
}

function parsePayment(value: unknown): PaymentSubmission {
  const message = "The payment service returned an invalid payment submission.";
  const payment = requireRecord(value, message);
  const status = payment.status;

  if (
    typeof payment.id !== "number" ||
    typeof payment.order_id !== "number" ||
    typeof payment.amount !== "string" ||
    typeof payment.currency !== "string" ||
    (status !== "pending_verification" && status !== "approved" && status !== "rejected") ||
    typeof payment.transaction_id !== "string" ||
    typeof payment.proof_available !== "boolean"
  ) {
    throw new Error(message);
  }

  let submittedBy: { id: number; name: string } | null = null;
  if (payment.submitted_by !== null) {
    const user = requireRecord(payment.submitted_by, message);
    if (typeof user.id !== "number" || typeof user.name !== "string") {
      throw new Error(message);
    }
    submittedBy = { id: user.id, name: user.name };
  }

  let verifiedBy: { id: number; name: string } | null = null;
  const rawVerifiedBy = payment.verified_by ?? null;
  if (rawVerifiedBy !== null) {
    const verifier = requireRecord(rawVerifiedBy, message);
    if (typeof verifier.id !== "number" || typeof verifier.name !== "string") {
      throw new Error(message);
    }
    verifiedBy = { id: verifier.id, name: verifier.name };
  }

  return {
    id: payment.id,
    order_id: payment.order_id,
    order: parsePaymentOrder(payment.order),
    payment_method: parsePaymentMethodSnapshot(payment.payment_method),
    amount: payment.amount,
    currency: payment.currency,
    sender_number: nullableString(payment.sender_number, message),
    transaction_id: payment.transaction_id,
    payment_date: nullableString(payment.payment_date, message),
    note: nullableString(payment.note, message),
    status,
    status_label:
      typeof payment.status_label === "string" ? payment.status_label : status,
    proof_available: payment.proof_available,
    proof_url: nullableString(payment.proof_url, message),
    submitted_by: submittedBy,
    verified_by: verifiedBy,
    verified_at: nullableString(payment.verified_at ?? null, message),
    rejection_reason: nullableString(payment.rejection_reason ?? null, message),
    created_at: nullableString(payment.created_at, message),
    updated_at: nullableString(payment.updated_at, message),
  };
}

function parsePaymentListMeta(value: unknown): PaymentListMeta {
  const message = "The payment service returned an invalid pagination summary.";
  const meta = requireRecord(value, message);

  if (
    typeof meta.current_page !== "number" ||
    typeof meta.last_page !== "number" ||
    typeof meta.per_page !== "number" ||
    typeof meta.total !== "number"
  ) {
    throw new Error(message);
  }

  return {
    current_page: meta.current_page,
    last_page: meta.last_page,
    per_page: meta.per_page,
    total: meta.total,
  };
}

function parseAdminHouse(value: unknown): AdminPaymentHouse | null {
  if (value === null || value === undefined) return null;

  const message = "The payment service returned invalid House information.";
  const house = requireRecord(value, message);

  if (typeof house.id !== "string" || typeof house.is_active !== "boolean") {
    throw new Error(message);
  }

  return {
    id: house.id,
    name: nullableString(house.name ?? null, message),
    code: nullableString(house.code ?? null, message),
    email: nullableString(house.email ?? null, message),
    address: nullableString(house.address ?? null, message),
    district: nullableString(house.district ?? null, message),
    region: nullableString(house.region ?? null, message),
    is_active: house.is_active,
  };
}

function parseAdminOrder(value: unknown): AdminPaymentOrder | null {
  if (value === null || value === undefined) return null;

  const base = parsePaymentOrder(value);
  if (base === null) return null;

  const message = "The payment service returned invalid order information.";
  const order = requireRecord(value, message);
  const rawPlan = order.plan;
  let plan: AdminPaymentOrder["plan"] = null;

  if (isRecord(rawPlan)) {
    plan = {
      id: typeof rawPlan.id === "number" ? rawPlan.id : null,
      name: nullableString(rawPlan.name ?? null, message),
      slug: nullableString(rawPlan.slug ?? null, message),
      description: nullableString(rawPlan.description ?? null, message),
    };
  }

  return {
    ...base,
    plan,
    billing_cycle: nullableString(order.billing_cycle ?? null, message),
    duration_days: typeof order.duration_days === "number" ? order.duration_days : null,
    plan_price: nullableString(order.plan_price ?? null, message),
    subtotal: nullableString(order.subtotal ?? null, message),
    total_discount: nullableString(order.total_discount ?? null, message),
    tax_amount: nullableString(order.tax_amount ?? null, message),
    order_date: nullableString(order.order_date ?? null, message),
    created_at: nullableString(order.created_at ?? null, message),
    expires_at: nullableString(order.expires_at ?? null, message),
  };
}

function parseAdminPayment(value: unknown): AdminPaymentSubmission {
  const payment = parsePayment(value);
  const record = requireRecord(
    value,
    "The payment service returned an invalid payment submission.",
  );

  return {
    ...payment,
    house: parseAdminHouse(record.house),
    order: parseAdminOrder(record.order),
  };
}

function parsePaymentSummary(value: unknown): PaymentSummary {
  const message = "The payment service returned an invalid payment summary.";
  const summary = requireRecord(value, message);

  if (
    typeof summary.total_payments !== "number" ||
    typeof summary.pending_payments !== "number" ||
    typeof summary.approved_payments !== "number" ||
    typeof summary.rejected_payments !== "number" ||
    typeof summary.total_collected_amount !== "string" ||
    typeof summary.currency !== "string"
  ) {
    throw new Error(message);
  }

  return {
    total_payments: summary.total_payments,
    pending_payments: summary.pending_payments,
    approved_payments: summary.approved_payments,
    rejected_payments: summary.rejected_payments,
    total_collected_amount: summary.total_collected_amount,
    currency: summary.currency,
  };
}

function adminUrl(path: string): string {
  return `${apiBaseUrl()}/api/admin/${path}`;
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

async function mutateForm(url: string, method: string, form: FormData): Promise<unknown> {
  const token = await csrfToken();
  return request(url, {
    method,
    headers: {
      "X-XSRF-TOKEN": token,
    },
    body: form,
  });
}

export async function getAdminPaymentMethods(): Promise<PaymentMethod[]> {
  const body = requireRecord(
    await request(adminUrl("payment-methods")),
    "The payment service returned an invalid payment method list.",
  );

  if (!Array.isArray(body.payment_methods)) {
    throw new Error("The payment service returned an invalid payment method list.");
  }

  return body.payment_methods.map(parsePaymentMethod);
}

function buildPaymentMethodForm(
  input: Partial<PaymentMethodInput>,
  logo?: File | null,
): FormData {
  const form = new FormData();

  for (const field of [
    "name",
    "payment_type",
    "account_number",
    "account_type",
    "instructions",
  ] as const) {
    const value = input[field];
    if (value !== undefined && value !== null) {
      form.append(field, String(value));
    }
  }

  if (input.is_active !== undefined) {
    form.append("is_active", input.is_active ? "1" : "0");
  }

  if (logo) {
    form.append("logo", logo);
  }

  return form;
}

export async function createPaymentMethod(
  input: PaymentMethodInput,
  logo?: File | null,
): Promise<PaymentMethod> {
  const body = requireRecord(
    await mutateForm(
      adminUrl("payment-methods"),
      "POST",
      buildPaymentMethodForm(input, logo),
    ),
    "The payment service returned an invalid payment method.",
  );

  return parsePaymentMethod(body.payment_method);
}

export async function updatePaymentMethod(
  methodId: number,
  input: Partial<PaymentMethodInput>,
): Promise<PaymentMethod> {
  const body = requireRecord(
    await mutateJson(adminUrl(`payment-methods/${methodId}`), "PATCH", input),
    "The payment service returned an invalid payment method.",
  );

  return parsePaymentMethod(body.payment_method);
}

export async function uploadPaymentMethodLogo(
  methodId: number,
  logo: File,
): Promise<PaymentMethod> {
  const form = new FormData();
  form.append("logo", logo);

  const body = requireRecord(
    await mutateForm(adminUrl(`payment-methods/${methodId}/logo`), "POST", form),
    "The payment service returned an invalid payment method.",
  );

  return parsePaymentMethod(body.payment_method);
}

export async function deletePaymentMethodLogo(methodId: number): Promise<PaymentMethod> {
  const token = await csrfToken();
  const body = requireRecord(
    await request(adminUrl(`payment-methods/${methodId}/logo`), {
      method: "DELETE",
      headers: {
        "X-XSRF-TOKEN": token,
      },
    }),
    "The payment service returned an invalid payment method.",
  );

  return parsePaymentMethod(body.payment_method);
}

export async function getHousePaymentMethods(): Promise<{
  methods: PaymentMethod[];
  config: PaymentConfig;
}> {
  const body = requireRecord(
    await request(`${apiBaseUrl()}/api/house/payment-methods`),
    "The payment service returned an invalid payment method list.",
  );

  if (!Array.isArray(body.payment_methods)) {
    throw new Error("The payment service returned an invalid payment method list.");
  }

  return {
    methods: body.payment_methods.map(parsePaymentMethod),
    config: parsePaymentConfig(body.payment_config),
  };
}

export async function getHousePayments(params: {
  status?: string;
  orderId?: number;
  page?: number;
  perPage?: number;
} = {}): Promise<PaymentListResult> {
  const query = new URLSearchParams();

  if (params.status) query.set("status", params.status);
  if (params.orderId !== undefined) query.set("order_id", String(params.orderId));
  if (params.page !== undefined) query.set("page", String(params.page));
  if (params.perPage !== undefined) query.set("per_page", String(params.perPage));

  const serialized = query.toString();
  const body = requireRecord(
    await request(
      `${apiBaseUrl()}/api/house/payments${serialized ? `?${serialized}` : ""}`,
    ),
    "The payment service returned an invalid payment history.",
  );

  if (!Array.isArray(body.payments)) {
    throw new Error("The payment service returned an invalid payment history.");
  }

  return {
    payments: body.payments.map(parsePayment),
    meta: parsePaymentListMeta(body.meta),
  };
}

export async function getHousePayment(paymentId: number): Promise<PaymentSubmission> {
  const body = requireRecord(
    await request(`${apiBaseUrl()}/api/house/payments/${paymentId}`),
    "The payment service returned an invalid payment submission.",
  );

  return parsePayment(body.payment);
}

export async function submitHousePayment(
  orderId: number,
  input: PaymentSubmissionInput,
  screenshot?: File | null,
): Promise<PaymentSubmission> {
  const form = new FormData();
  form.append("payment_method_id", String(input.payment_method_id));
  form.append("amount", input.amount);
  form.append("transaction_id", input.transaction_id);
  form.append("payment_date", input.payment_date);
  if (input.sender_number) form.append("sender_number", input.sender_number);
  if (input.note) form.append("note", input.note);
  if (screenshot) form.append("screenshot", screenshot);

  const body = requireRecord(
    await mutateForm(
      `${apiBaseUrl()}/api/house/orders/${orderId}/payments`,
      "POST",
      form,
    ),
    "The payment service returned an invalid payment submission.",
  );

  return parsePayment(body.payment);
}

async function fetchProofObjectUrl(url: string): Promise<string> {
  const response = await fetch(url, {
    credentials: "include",
    headers: { Accept: "image/webp,image/*;q=0.8" },
  });

  if (!response.ok) {
    let message = `Unable to load payment proof (${response.status}).`;

    try {
      const body: unknown = await response.json();
      if (isRecord(body) && typeof body.message === "string") {
        message = body.message;
      }
    } catch {
      // Ignore non-JSON error responses.
    }

    throw new AuthError(message, response.status);
  }

  return URL.createObjectURL(await response.blob());
}

export async function fetchPaymentProofUrl(paymentId: number): Promise<string> {
  return fetchProofObjectUrl(`${apiBaseUrl()}/api/house/payments/${paymentId}/proof`);
}

export async function fetchAdminPaymentProofUrl(paymentId: number): Promise<string> {
  return fetchProofObjectUrl(`${apiBaseUrl()}/api/admin/payments/${paymentId}/proof`);
}

export async function getAdminPaymentSummary(): Promise<PaymentSummary> {
  const body = requireRecord(
    await request(adminUrl("payments/summary")),
    "The payment service returned an invalid payment summary.",
  );

  return parsePaymentSummary(body.summary);
}

export async function getAdminPayments(
  params: AdminPaymentListParams = {},
): Promise<AdminPaymentListResult> {
  const query = new URLSearchParams();

  if (params.status) query.set("status", params.status);
  if (params.houseId) query.set("house_id", params.houseId);
  if (params.orderId !== undefined) query.set("order_id", String(params.orderId));
  if (params.transactionId) query.set("transaction_id", params.transactionId);
  if (params.page !== undefined) query.set("page", String(params.page));
  if (params.perPage !== undefined) query.set("per_page", String(params.perPage));

  const serialized = query.toString();
  const body = requireRecord(
    await request(adminUrl(`payments${serialized ? `?${serialized}` : ""}`)),
    "The payment service returned an invalid payment list.",
  );

  if (!Array.isArray(body.payments)) {
    throw new Error("The payment service returned an invalid payment list.");
  }

  return {
    payments: body.payments.map(parseAdminPayment),
    meta: parsePaymentListMeta(body.meta),
  };
}

export async function getAdminPayment(paymentId: number): Promise<AdminPaymentSubmission> {
  const body = requireRecord(
    await request(adminUrl(`payments/${paymentId}`)),
    "The payment service returned an invalid payment submission.",
  );

  return parseAdminPayment(body.payment);
}

export async function approveAdminPayment(
  paymentId: number,
): Promise<AdminPaymentSubmission> {
  const body = requireRecord(
    await mutateJson(adminUrl(`payments/${paymentId}/approve`), "POST", {}),
    "The payment service returned an invalid payment submission.",
  );

  return parseAdminPayment(body.payment);
}

export async function rejectAdminPayment(
  paymentId: number,
  rejectionReason: string,
): Promise<AdminPaymentSubmission> {
  const body = requireRecord(
    await mutateJson(adminUrl(`payments/${paymentId}/reject`), "POST", {
      rejection_reason: rejectionReason,
    }),
    "The payment service returned an invalid payment submission.",
  );

  return parseAdminPayment(body.payment);
}

export function paymentStatusLabel(status: string): string {
  const labels: Record<string, string> = {
    pending_verification: "Pending verification",
    approved: "Approved",
    rejected: "Rejected",
  };

  return labels[status] ?? status.replaceAll("_", " ");
}
