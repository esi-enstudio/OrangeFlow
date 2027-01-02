import { apiBaseUrl, isRecord, request } from "@/lib/auth";
import { parsePlanChangeRecord, type PlanChangeRecord } from "@/lib/plan-change";

export interface InvoiceRecord {
  id: number;
  invoice_number: string;
  status: string;
  status_label: string;
  house_id: string;
  order_id: number | null;
  payment_id: number | null;
  currency: string;
  subtotal: string;
  discount: string;
  tax: string;
  total: string;
  paid_amount: string;
  billing_period_start: string | null;
  billing_period_end: string | null;
  payment_date: string | null;
  transaction_id: string;
  distributor_name: string;
  house_snapshot: Record<string, unknown>;
  plan_snapshot: Record<string, unknown>;
  pricing_snapshot: Record<string, unknown>;
  payment_method_snapshot: Record<string, unknown>;
  issued_at: string | null;
  pdf_url: string;
}

export interface BillingOrderRecord {
  id: number;
  order_number: string;
  status: string;
  status_label: string;
  order_type: string;
  plan_name: string | null;
  billing_cycle: string;
  total: string;
  currency: string;
  created_at: string | null;
}

export interface BillingPaymentRecord {
  id: number;
  order_number: string | null;
  method_name: string | null;
  channel: string;
  amount: string;
  currency: string;
  transaction_id: string;
  status: string;
  status_label: string;
  payment_date: string | null;
  created_at: string | null;
}

export interface BillingRenewalRecord {
  id: number;
  order_number: string | null;
  plan_name: string | null;
  transaction_id: string | null;
  new_start_date: string | null;
  new_end_date: string | null;
  billing_cycle: string;
  amount: string;
  currency: string;
  approved_at: string | null;
}

export interface InvoiceListMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface BillingHistory {
  orders: BillingOrderRecord[];
  payments: BillingPaymentRecord[];
  invoices: InvoiceRecord[];
  renewals: BillingRenewalRecord[];
  plan_changes: PlanChangeRecord[];
}

function requireRecord(value: unknown, message: string): Record<string, unknown> {
  if (!isRecord(value)) throw new Error(message);
  return value;
}

function text(value: unknown, fallback = ""): string {
  return typeof value === "string" ? value : fallback;
}

function nullableText(value: unknown): string | null {
  return typeof value === "string" ? value : null;
}

function parseInvoice(value: unknown): InvoiceRecord {
  const message = "The invoice service returned an invalid invoice.";
  const invoice = requireRecord(value, message);

  if (
    typeof invoice.id !== "number" ||
    typeof invoice.invoice_number !== "string" ||
    typeof invoice.currency !== "string" ||
    typeof invoice.transaction_id !== "string"
  ) {
    throw new Error(message);
  }

  return {
    id: invoice.id,
    invoice_number: invoice.invoice_number,
    status: text(invoice.status, "issued"),
    status_label: text(invoice.status_label, "Issued"),
    house_id: text(invoice.house_id),
    order_id: typeof invoice.order_id === "number" ? invoice.order_id : null,
    payment_id: typeof invoice.payment_id === "number" ? invoice.payment_id : null,
    currency: invoice.currency,
    subtotal: text(invoice.subtotal, "0.00"),
    discount: text(invoice.discount, "0.00"),
    tax: text(invoice.tax, "0.00"),
    total: text(invoice.total, "0.00"),
    paid_amount: text(invoice.paid_amount, "0.00"),
    billing_period_start: nullableText(invoice.billing_period_start),
    billing_period_end: nullableText(invoice.billing_period_end),
    payment_date: nullableText(invoice.payment_date),
    transaction_id: invoice.transaction_id,
    distributor_name: text(invoice.distributor_name, "OrangeFlow"),
    house_snapshot: requireRecord(invoice.house_snapshot ?? {}, message),
    plan_snapshot: requireRecord(invoice.plan_snapshot ?? {}, message),
    pricing_snapshot: requireRecord(invoice.pricing_snapshot ?? {}, message),
    payment_method_snapshot: requireRecord(invoice.payment_method_snapshot ?? {}, message),
    issued_at: nullableText(invoice.issued_at),
    pdf_url: text(invoice.pdf_url),
  };
}

function parseOrder(value: unknown): BillingOrderRecord {
  const message = "The billing-history service returned an invalid order.";
  const order = requireRecord(value, message);

  if (typeof order.id !== "number" || typeof order.order_number !== "string") {
    throw new Error(message);
  }

  const plan = isRecord(order.plan) ? order.plan : {};

  return {
    id: order.id,
    order_number: order.order_number,
    status: text(order.status),
    status_label: text(order.status_label),
    order_type: text(order.order_type, "new"),
    plan_name: nullableText(plan.name),
    billing_cycle: text(order.billing_cycle),
    total: text(order.total, "0.00"),
    currency: text(order.currency, "BDT"),
    created_at: nullableText(order.created_at),
  };
}

function parsePayment(value: unknown): BillingPaymentRecord {
  const message = "The billing-history service returned an invalid payment.";
  const payment = requireRecord(value, message);

  if (
    typeof payment.id !== "number" ||
    typeof payment.transaction_id !== "string" ||
    typeof payment.amount !== "string"
  ) {
    throw new Error(message);
  }

  const method = isRecord(payment.payment_method) ? payment.payment_method : {};
  const order = isRecord(payment.order) ? payment.order : {};

  return {
    id: payment.id,
    order_number: nullableText(order.order_number),
    method_name: nullableText(method.name),
    channel: text(payment.channel, "manual"),
    amount: payment.amount,
    currency: text(payment.currency, "BDT"),
    transaction_id: payment.transaction_id,
    status: text(payment.status),
    status_label: text(payment.status_label),
    payment_date: nullableText(payment.payment_date),
    created_at: nullableText(payment.created_at),
  };
}

function parseRenewal(value: unknown): BillingRenewalRecord {
  const message = "The billing-history service returned an invalid renewal.";
  const renewal = requireRecord(value, message);

  if (typeof renewal.id !== "number" || typeof renewal.amount !== "string") {
    throw new Error(message);
  }

  const plan = isRecord(renewal.plan) ? renewal.plan : {};

  return {
    id: renewal.id,
    order_number: nullableText(renewal.order_number),
    plan_name: nullableText(plan.name),
    transaction_id: nullableText(renewal.transaction_id),
    new_start_date: nullableText(renewal.new_start_date),
    new_end_date: nullableText(renewal.new_end_date),
    billing_cycle: text(renewal.billing_cycle),
    amount: renewal.amount,
    currency: text(renewal.currency, "BDT"),
    approved_at: nullableText(renewal.approved_at),
  };
}

function parseList<T>(value: unknown, parser: (item: unknown) => T, label: string): T[] {
  if (!Array.isArray(value)) return [];

  return value.map((item) => {
    try {
      return parser(item);
    } catch {
      throw new Error(`The billing-history service returned an invalid ${label}.`);
    }
  });
}

function parseMeta(value: unknown): InvoiceListMeta {
  const meta = isRecord(value) ? value : {};
  const number = (key: string, fallback: number): number =>
    typeof meta[key] === "number" ? (meta[key] as number) : fallback;

  return {
    current_page: number("current_page", 1),
    last_page: number("last_page", 1),
    per_page: number("per_page", 20),
    total: number("total", 0),
  };
}

export async function getHouseInvoices(): Promise<InvoiceRecord[]> {
  const body = requireRecord(
    await request(`${apiBaseUrl()}/api/house/invoices`),
    "The invoice service returned an invalid invoice list.",
  );

  if (!Array.isArray(body.invoices)) {
    throw new Error("The invoice service returned an invalid invoice list.");
  }

  return body.invoices.map(parseInvoice);
}

export async function getAdminInvoices(options: { page?: number; perPage?: number } = {}): Promise<{
  invoices: InvoiceRecord[];
  meta: InvoiceListMeta;
}> {
  const params = new URLSearchParams({
    page: String(options.page ?? 1),
    per_page: String(options.perPage ?? 20),
  });
  const body = requireRecord(
    await request(`${apiBaseUrl()}/api/admin/invoices?${params.toString()}`),
    "The invoice service returned an invalid invoice list.",
  );

  if (!Array.isArray(body.invoices)) {
    throw new Error("The invoice service returned an invalid invoice list.");
  }

  return {
    invoices: body.invoices.map(parseInvoice),
    meta: parseMeta(body.meta),
  };
}

export async function getHouseBillingHistory(): Promise<BillingHistory> {
  const body = requireRecord(
    await request(`${apiBaseUrl()}/api/house/billing-history`),
    "The billing-history service returned an invalid response.",
  );

  return {
    orders: parseList(body.orders, parseOrder, "order"),
    payments: parseList(body.payments, parsePayment, "payment"),
    invoices: parseList(body.invoices, parseInvoice, "invoice"),
    renewals: parseList(body.renewals, parseRenewal, "renewal"),
    plan_changes: parseList(body.plan_changes, parsePlanChangeRecord, "plan change"),
  };
}

export async function downloadInvoicePdf(invoice: InvoiceRecord): Promise<void> {
  const response = await fetch(`${apiBaseUrl()}${invoice.pdf_url}`, {
    method: "GET",
    credentials: "include",
  });

  if (!response.ok) {
    throw new Error("Unable to download the invoice PDF.");
  }

  const blob = await response.blob();
  const objectUrl = URL.createObjectURL(blob);
  const link = document.createElement("a");
  link.href = objectUrl;
  link.download = `${invoice.invoice_number}.pdf`;
  document.body.appendChild(link);
  link.click();
  link.remove();
  URL.revokeObjectURL(objectUrl);
}
