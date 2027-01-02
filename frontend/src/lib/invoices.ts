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

export interface BillingHistory {
  orders: unknown[];
  payments: unknown[];
  invoices: InvoiceRecord[];
  renewals: unknown[];
  plan_changes: PlanChangeRecord[];
}

function requireRecord(value: unknown, message: string): Record<string, unknown> {
  if (!isRecord(value)) throw new Error(message);
  return value;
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
    status: typeof invoice.status === "string" ? invoice.status : "issued",
    status_label: typeof invoice.status_label === "string" ? invoice.status_label : "Issued",
    house_id: typeof invoice.house_id === "string" ? invoice.house_id : "",
    order_id: typeof invoice.order_id === "number" ? invoice.order_id : null,
    payment_id: typeof invoice.payment_id === "number" ? invoice.payment_id : null,
    currency: invoice.currency,
    subtotal: typeof invoice.subtotal === "string" ? invoice.subtotal : "0.00",
    discount: typeof invoice.discount === "string" ? invoice.discount : "0.00",
    tax: typeof invoice.tax === "string" ? invoice.tax : "0.00",
    total: typeof invoice.total === "string" ? invoice.total : "0.00",
    paid_amount: typeof invoice.paid_amount === "string" ? invoice.paid_amount : "0.00",
    billing_period_start:
      typeof invoice.billing_period_start === "string" ? invoice.billing_period_start : null,
    billing_period_end:
      typeof invoice.billing_period_end === "string" ? invoice.billing_period_end : null,
    payment_date: typeof invoice.payment_date === "string" ? invoice.payment_date : null,
    transaction_id: invoice.transaction_id,
    distributor_name:
      typeof invoice.distributor_name === "string" ? invoice.distributor_name : "OrangeFlow",
    house_snapshot: requireRecord(invoice.house_snapshot ?? {}, message),
    plan_snapshot: requireRecord(invoice.plan_snapshot ?? {}, message),
    pricing_snapshot: requireRecord(invoice.pricing_snapshot ?? {}, message),
    payment_method_snapshot: requireRecord(invoice.payment_method_snapshot ?? {}, message),
    issued_at: typeof invoice.issued_at === "string" ? invoice.issued_at : null,
    pdf_url: typeof invoice.pdf_url === "string" ? invoice.pdf_url : "",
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

export async function getHouseBillingHistory(): Promise<BillingHistory> {
  const body = requireRecord(
    await request(`${apiBaseUrl()}/api/house/billing-history`),
    "The billing-history service returned an invalid response.",
  );

  return {
    orders: Array.isArray(body.orders) ? body.orders : [],
    payments: Array.isArray(body.payments) ? body.payments : [],
    invoices: Array.isArray(body.invoices) ? body.invoices.map(parseInvoice) : [],
    renewals: Array.isArray(body.renewals) ? body.renewals : [],
    plan_changes: Array.isArray(body.plan_changes)
      ? body.plan_changes.map((change) => parsePlanChangeRecord(change))
      : [],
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
