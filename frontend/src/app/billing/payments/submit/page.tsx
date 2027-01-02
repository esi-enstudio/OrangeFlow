"use client";

import {
  Suspense,
  useCallback,
  useEffect,
  useRef,
  useState,
  type FormEvent,
} from "react";
import Image from "next/image";
import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import { Logo } from "@/components/logo";
import { SessionCheckingScreen } from "@/components/session-checking-screen";
import { WorkspaceLayout } from "@/components/workspace-layout";
import {
  Alert,
  Badge,
  Button,
  Card,
  Input,
  Label,
  SectionHeader,
  Skeleton,
  Spinner,
  buttonClassName,
} from "@/components/ui";
import {
  ArrowLeftIcon,
  CheckCircleIcon,
  TrendUpIcon,
  UploadIcon,
} from "@/components/icons";
import {
  AuthError,
  getSessionUser,
  peekSessionUser,
  type AuthUser,
} from "@/lib/auth";
import {
  billingCycleLabel,
  formatMoney,
  getHouseOrder,
  orderStatusLabel,
  type SubscriptionOrder,
} from "@/lib/billing-checkout";
import {
  getHousePaymentMethods,
  paymentStatusLabel,
  submitHousePayment,
  type PaymentConfig,
  type PaymentMethod,
  type PaymentSubmission,
} from "@/lib/payments";
import {
  getHousePaymentGateways,
  initiateGatewayCheckout,
  type HousePaymentGateway,
} from "@/lib/gateways";

const textareaClassName =
  "w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-[1rem] text-zinc-900 outline-none transition placeholder:text-zinc-400 focus:border-orange-500 focus:ring-2 focus:ring-orange-500/20 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100 dark:placeholder:text-zinc-500";

function getErrorMessage(error: unknown, fallback: string): string {
  return error instanceof Error ? error.message : fallback;
}

function normalizeFieldErrors(error: unknown): Record<string, string> {
  if (!(error instanceof AuthError)) return {};

  return Object.fromEntries(
    Object.entries(error.fieldErrors).map(([field, messages]) => [
      field,
      messages[0] ?? "Invalid value.",
    ]),
  );
}

function localDateString(): string {
  const now = new Date();
  const month = String(now.getMonth() + 1).padStart(2, "0");
  const day = String(now.getDate()).padStart(2, "0");
  return `${now.getFullYear()}-${month}-${day}`;
}

async function fetchPaymentPageData(targetOrderId: number) {
  const [orderResult, methodResult, gateways] = await Promise.all([
    getHouseOrder(targetOrderId),
    getHousePaymentMethods(),
    getHousePaymentGateways().catch(() => [] as HousePaymentGateway[]),
  ]);

  return { orderResult, methodResult, gateways };
}

function FieldError({ id, message }: { id: string; message?: string }) {
  if (!message) return null;

  return (
    <p id={id} role="alert" className="mt-1.5 text-[0.8462rem] text-red-600 dark:text-red-400">
      {message}
    </p>
  );
}

function SubmitPaymentContent() {
  const router = useRouter();
  const searchParams = useSearchParams();
  const orderParam = searchParams.get("order");
  const orderId =
    orderParam !== null && /^\d+$/.test(orderParam) && Number(orderParam) > 0
      ? Number(orderParam)
      : null;

  const [user, setUser] = useState<AuthUser | null>(() => peekSessionUser() ?? null);
  const [authState, setAuthState] = useState<"checking" | "ready" | "error">(
    () => (peekSessionUser() ? "ready" : "checking"),
  );
  const [authError, setAuthError] = useState("");
  const [order, setOrder] = useState<SubscriptionOrder | null>(null);
  const [methods, setMethods] = useState<PaymentMethod[]>([]);
  const [gateways, setGateways] = useState<HousePaymentGateway[]>([]);
  const [startingGatewayId, setStartingGatewayId] = useState<number | null>(null);
  const [gatewayError, setGatewayError] = useState("");
  const [config, setConfig] = useState<PaymentConfig | null>(null);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState("");
  const [selectedMethodId, setSelectedMethodId] = useState<number | null>(null);
  const [amount, setAmount] = useState("");
  const [senderNumber, setSenderNumber] = useState("");
  const [transactionId, setTransactionId] = useState("");
  const [paymentDate, setPaymentDate] = useState(localDateString);
  const [note, setNote] = useState("");
  const [screenshot, setScreenshot] = useState<File | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [submitError, setSubmitError] = useState("");
  const [submitting, setSubmitting] = useState(false);
  const [submittedPayment, setSubmittedPayment] = useState<PaymentSubmission | null>(null);
  const screenshotInputRef = useRef<HTMLInputElement>(null);

  useEffect(() => {
    let active = true;
    const cached = peekSessionUser();

    if (cached?.role === "super_admin") {
      router.replace("/admin/payment-methods");
      return;
    }

    getSessionUser()
      .then((sessionUser) => {
        if (!active) return;
        if (!sessionUser) {
          router.replace("/login");
          return;
        }
        if (sessionUser.role === "super_admin") {
          router.replace("/admin/payment-methods");
          return;
        }

        setUser(sessionUser);
        setAuthState("ready");
      })
      .catch((error: unknown) => {
        if (!active) return;
        if (error instanceof AuthError && error.status === 401) {
          router.replace("/login");
          return;
        }
        setAuthError(getErrorMessage(error, "Unable to verify your session."));
        setAuthState("error");
      });

    return () => {
      active = false;
    };
  }, [router]);

  const loadData = useCallback(
    async (targetOrderId: number) => {
      try {
        const { orderResult, methodResult, gateways: gatewayOptions } =
          await fetchPaymentPageData(targetOrderId);
        setOrder(orderResult);
        setAmount(orderResult.total);
        setMethods(methodResult.methods);
        setGateways(gatewayOptions);
        setConfig(methodResult.config);
        setLoadError("");
      } catch (error) {
        if (error instanceof AuthError && error.status === 401) {
          router.replace("/login");
          return;
        }
        setLoadError(getErrorMessage(error, "Unable to load payment details."));
      } finally {
        setLoading(false);
      }
    },
    [router],
  );

  useEffect(() => {
    if (authState !== "ready" || orderId === null) return;

    let active = true;
    fetchPaymentPageData(orderId)
      .then(({ orderResult, methodResult, gateways: gatewayOptions }) => {
        if (!active) return;
        setOrder(orderResult);
        setAmount(orderResult.total);
        setMethods(methodResult.methods);
        setGateways(gatewayOptions);
        setConfig(methodResult.config);
        setLoadError("");
      })
      .catch((error: unknown) => {
        if (!active) return;
        if (error instanceof AuthError && error.status === 401) {
          router.replace("/login");
          return;
        }
        setLoadError(getErrorMessage(error, "Unable to load payment details."));
      })
      .finally(() => {
        if (active) setLoading(false);
      });

    return () => {
      active = false;
    };
  }, [authState, orderId, router]);

  const selectedMethod =
    methods.find((method) => method.id === selectedMethodId) ?? null;

  const handleGatewayCheckout = async (gateway: HousePaymentGateway) => {
    if (startingGatewayId !== null || order === null) return;

    setStartingGatewayId(gateway.id);
    setGatewayError("");
    try {
      const result = await initiateGatewayCheckout(order.id, gateway.id);
      window.location.assign(result.redirect_url);
    } catch (error) {
      if (error instanceof AuthError && error.status === 401) {
        router.replace("/login");
        return;
      }
      setGatewayError(getErrorMessage(error, "Unable to start the online payment."));
      setStartingGatewayId(null);
    }
  };

  const handleSubmit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (submitting || order === null || config === null) return;

    const errors: Record<string, string> = {};
    if (selectedMethodId === null) {
      errors.payment_method_id = "Choose a payment method.";
    }
    if (amount.trim().length === 0) {
      errors.amount = "Enter the paid amount.";
    } else if (!/^\d+(?:\.\d{1,2})?$/.test(amount.trim())) {
      errors.amount = "Enter a valid amount with up to 2 decimal places.";
    }
    if (selectedMethod?.requires_sender_number && senderNumber.trim().length === 0) {
      errors.sender_number = "Sender number is required for this method.";
    }
    if (transactionId.trim().length === 0) {
      errors.transaction_id = "Enter the transaction ID.";
    }
    if (paymentDate.trim().length === 0) {
      errors.payment_date = "Choose the payment date.";
    }
    if (screenshot) {
      if (!config.screenshot_mime_types.includes(screenshot.type)) {
        errors.screenshot = "Upload a JPG, PNG, or WebP image.";
      } else if (screenshot.size > config.screenshot_max_size_kb * 1024) {
        errors.screenshot = `The screenshot must be ${config.screenshot_max_size_kb} KB or smaller.`;
      }
    } else if (config.screenshot_required) {
      errors.screenshot = "The payment screenshot is required.";
    }

    setFieldErrors(errors);
    if (Object.keys(errors).length > 0) {
      setSubmitError("Please fix the highlighted fields before submitting.");
      return;
    }

    setSubmitting(true);
    setSubmitError("");
    try {
      const payment = await submitHousePayment(
        order.id,
        {
          payment_method_id: selectedMethodId as number,
          amount: amount.trim(),
          sender_number: senderNumber.trim() === "" ? null : senderNumber.trim(),
          transaction_id: transactionId.trim(),
          payment_date: paymentDate,
          note: note.trim() === "" ? null : note.trim(),
        },
        screenshot,
      );
      setSubmittedPayment(payment);
    } catch (error) {
      if (error instanceof AuthError && error.status === 401) {
        router.replace("/login");
        return;
      }
      if (error instanceof AuthError) {
        setFieldErrors(normalizeFieldErrors(error));
      }
      setSubmitError(getErrorMessage(error, "Unable to submit the payment."));
    } finally {
      setSubmitting(false);
    }
  };

  if (authState === "checking") return <SessionCheckingScreen />;

  if (authState === "error" || !user) {
    return (
      <main className="flex min-h-screen items-center justify-center bg-[#f6f7f9] px-4 dark:bg-zinc-950">
        <Card className="w-full max-w-[420px] p-6 text-center">
          <Logo />
          <p role="alert" className="mt-5 text-[1rem] text-red-600 dark:text-red-400">
            {authError || "Unable to verify your session."}
          </p>
          <Button
            variant="secondary"
            type="button"
            onClick={() => window.location.reload()}
            className="mt-4"
          >
            Try again
          </Button>
        </Card>
      </main>
    );
  }

  if (submittedPayment) {
    return (
      <WorkspaceLayout
        user={user}
        activeNav="Payments"
        onActiveNavChange={() => router.push("/dashboard")}
      >
        <div className="mx-auto w-full max-w-[880px]">
          <Card className="p-6 text-center sm:p-8">
            <span className="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-emerald-50 text-emerald-600 dark:bg-emerald-500/15 dark:text-emerald-400">
              <CheckCircleIcon className="h-6 w-6" />
            </span>
            <h1 className="mt-4 text-balance text-[1.5385rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
              Payment submitted
            </h1>
            <p className="mx-auto mt-1 max-w-[560px] text-pretty text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
              Your payment proof is stored securely. The subscription remains inactive until the payment is verified.
            </p>

            <div className="mt-5 inline-flex flex-col items-center rounded-xl border border-orange-200 bg-orange-50/70 px-6 py-3 dark:border-orange-900/60 dark:bg-orange-500/10">
              <span className="text-[0.7692rem] font-semibold uppercase tracking-[0.08em] text-orange-600 dark:text-orange-400">
                Transaction ID
              </span>
              <span className="mt-1 font-mono text-[1.2308rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
                {submittedPayment.transaction_id}
              </span>
            </div>

            <div className="mt-4 flex flex-wrap items-center justify-center gap-2 text-[0.9231rem] text-zinc-600 dark:text-zinc-300">
              <Badge variant="violet">
                {submittedPayment.order?.order_number ?? order?.order_number ?? "Order"}
              </Badge>
              <Badge variant="orange">
                {paymentStatusLabel(submittedPayment.status)}
              </Badge>
              <Badge variant="green">
                {formatMoney(submittedPayment.amount, submittedPayment.currency)}
              </Badge>
            </div>

            <div className="mt-6 flex flex-wrap items-center justify-center gap-2">
              <Link href="/billing/payments" className={buttonClassName()}>
                View payment history
              </Link>
              <Link
                href="/billing/plans"
                className={buttonClassName({ variant: "secondary" })}
              >
                Back to plans
              </Link>
            </div>
          </Card>
        </div>
      </WorkspaceLayout>
    );
  }

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Payments"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[1040px] space-y-5">
        <header>
          <Link
            href="/billing/payments"
            className="inline-flex items-center gap-1.5 text-[0.9231rem] font-medium text-orange-600 transition-colors hover:text-orange-700 dark:text-orange-400 dark:hover:text-orange-300"
          >
            <ArrowLeftIcon className="h-4 w-4" />
            Back to payments
          </Link>
          <h1 className="mt-2 text-balance text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
            Submit manual payment
          </h1>
          <p className="mt-1 text-pretty text-[1rem] text-zinc-500 dark:text-zinc-400">
            Send the exact order amount through an active payment method, then submit the transaction details.
          </p>
        </header>

        {orderId === null ? (
          <Card className="p-6">
            <Alert variant="error">
              Choose an order before submitting a payment.
            </Alert>
            <Link
              href="/billing/payments"
              className={buttonClassName({ className: "mt-4" })}
            >
              Back to payments
            </Link>
          </Card>
        ) : loading ? (
          <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_340px]" role="status" aria-live="polite">
            <Card className="space-y-4 p-5">
              <Skeleton className="h-5 w-40" />
              <Skeleton className="h-24 w-full" />
              <Skeleton className="h-10 w-full" />
            </Card>
            <Card className="space-y-4 p-5">
              <Skeleton className="h-5 w-32" />
              <Skeleton className="h-10 w-full" />
            </Card>
          </div>
        ) : loadError || !order || !config ? (
          <Card className="p-6">
            <Alert variant="error">{loadError || "Unable to load payment details."}</Alert>
            <div className="mt-4 flex flex-wrap gap-2">
              <Button
                type="button"
                variant="secondary"
                onClick={() => {
                  if (orderId === null) return;
                  setLoading(true);
                  void loadData(orderId);
                }}
              >
                Retry
              </Button>
              <Link
                href="/billing/payments"
                className={buttonClassName({ variant: "secondary" })}
              >
                Back to payments
              </Link>
            </div>
          </Card>
        ) : order.status !== "pending_payment" ? (
          <Card className="p-6">
            <Alert variant="info">
              Order {order.order_number} is not awaiting payment (current status:{" "}
              {orderStatusLabel(order.status, order.status_label)}).
            </Alert>
            <Link
              href="/billing/payments"
              className={buttonClassName({ className: "mt-4" })}
            >
              View payments
            </Link>
          </Card>
        ) : (
          <div className="space-y-5">
            <Card className="min-w-0 overflow-hidden">
              <SectionHeader
                icon={<TrendUpIcon className="h-4 w-4" />}
                title="Pay online"
                description="You will be redirected to the gateway. Payment is verified on the server before your subscription changes."
              />
              <div className="space-y-3 p-5" aria-live="polite">
                {gatewayError && <Alert variant="error">{gatewayError}</Alert>}
                {gateways.length === 0 ? (
                  <p className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                    No online payment gateways are available. Use the manual payment form below.
                  </p>
                ) : (
                  <>
                    <div className="flex flex-wrap gap-2">
                      {gateways.map((gateway) => (
                        <Button
                          key={gateway.id}
                          type="button"
                          disabled={startingGatewayId !== null}
                          onClick={() => void handleGatewayCheckout(gateway)}
                        >
                          {startingGatewayId === gateway.id && (
                            <Spinner className="h-4 w-4" />
                          )}
                          Pay with {gateway.name}
                        </Button>
                      ))}
                    </div>
                    <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                      After completing the online payment you will return to the Payments page with the result.
                    </p>
                  </>
                )}
              </div>
            </Card>

            <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_340px]">
            <Card className="min-w-0 overflow-hidden">
              <SectionHeader
                icon={<UploadIcon className="h-4 w-4" />}
                title="Manual payment details"
                description="Only active methods are shown. Inactive methods cannot receive new submissions."
              />
              <form onSubmit={handleSubmit} className="space-y-5 p-5" noValidate>
                {submitError && <Alert variant="error">{submitError}</Alert>}

                <fieldset>
                  <legend className="text-[0.9231rem] font-semibold text-zinc-800 dark:text-zinc-200">
                    Payment method
                  </legend>
                  <FieldError
                    id="payment-method-error"
                    message={fieldErrors.payment_method_id}
                  />
                  {methods.length === 0 ? (
                    <p className="mt-3 text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                      No active payment methods are configured. Contact the Super Admin.
                    </p>
                  ) : (
                    <div
                      className="mt-3 space-y-2.5"
                      role="radiogroup"
                      aria-label="Payment method"
                      aria-describedby={
                        fieldErrors.payment_method_id ? "payment-method-error" : undefined
                      }
                    >
                      {methods.map((method) => {
                        const selected = selectedMethodId === method.id;
                        return (
                          <label
                            key={method.id}
                            className={`flex cursor-pointer items-start gap-3 rounded-xl border p-3.5 transition focus-within:ring-2 focus-within:ring-orange-500/30 ${
                              selected
                                ? "border-orange-500 bg-orange-50/50 dark:border-orange-500 dark:bg-orange-500/10"
                                : "border-zinc-200 hover:border-zinc-300 dark:border-zinc-800 dark:hover:border-zinc-700"
                            }`}
                          >
                            <input
                              type="radio"
                              name="payment_method_id"
                              value={method.id}
                              checked={selected}
                              onChange={() => {
                                setSelectedMethodId(method.id);
                                if (!method.requires_sender_number) {
                                  setSenderNumber("");
                                }
                              }}
                              className="mt-1 h-4 w-4 shrink-0 accent-orange-600"
                            />
                            {method.logo_url ? (
                              <Image
                                src={method.logo_url}
                                alt=""
                                width={40}
                                height={40}
                                unoptimized
                                className="h-10 w-10 shrink-0 rounded-lg border border-zinc-200 bg-white object-contain p-1 dark:border-zinc-700"
                              />
                            ) : (
                              <span
                                aria-hidden="true"
                                className="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-orange-50 text-[0.8462rem] font-semibold text-orange-700 dark:bg-orange-500/15 dark:text-orange-300"
                              >
                                {method.payment_type_label.slice(0, 2).toUpperCase()}
                              </span>
                            )}
                            <div className="min-w-0 flex-1">
                              <div className="flex flex-wrap items-center gap-2">
                                <span className="font-medium text-zinc-900 dark:text-zinc-100">
                                  {method.name}
                                </span>
                                <Badge variant="orange">{method.payment_type_label}</Badge>
                              </div>
                              <p className="mt-1 font-mono text-[0.9231rem] text-zinc-700 dark:text-zinc-300">
                                {method.account_number}
                                <span className="font-sans text-zinc-500 dark:text-zinc-400">
                                  {" "}
                                  · {method.account_type}
                                </span>
                              </p>
                              {method.instructions && (
                                <p className="mt-1 text-pretty whitespace-pre-line text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                                  {method.instructions}
                                </p>
                              )}
                              {method.requires_sender_number && (
                                <p className="mt-1 text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                                  Sender number is required for this method.
                                </p>
                              )}
                            </div>
                          </label>
                        );
                      })}
                    </div>
                  )}
                </fieldset>

                <div className="grid gap-4 sm:grid-cols-2">
                  <div>
                    <Label htmlFor="payment-amount">Amount</Label>
                    <Input
                      id="payment-amount"
                      inputMode="decimal"
                      value={amount}
                      maxLength={13}
                      invalid={Boolean(fieldErrors.amount)}
                      aria-describedby={
                        fieldErrors.amount ? "payment-amount-error" : "payment-amount-help"
                      }
                      onChange={(event) => setAmount(event.target.value)}
                      placeholder="1000.00"
                    />
                    <p id="payment-amount-help" className="mt-1.5 text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                      Must match the order total exactly: {formatMoney(order.total, order.currency)}.
                    </p>
                    <FieldError id="payment-amount-error" message={fieldErrors.amount} />
                  </div>
                  <div>
                    <Label htmlFor="payment-date">Payment date</Label>
                    <Input
                      id="payment-date"
                      type="date"
                      value={paymentDate}
                      invalid={Boolean(fieldErrors.payment_date)}
                      aria-describedby={
                        fieldErrors.payment_date ? "payment-date-error" : undefined
                      }
                      onChange={(event) => setPaymentDate(event.target.value)}
                    />
                    <FieldError id="payment-date-error" message={fieldErrors.payment_date} />
                  </div>
                </div>

                {selectedMethod?.requires_sender_number && (
                  <div>
                    <Label htmlFor="sender-number">Sender number</Label>
                    <Input
                      id="sender-number"
                      value={senderNumber}
                      maxLength={50}
                      inputMode="tel"
                      invalid={Boolean(fieldErrors.sender_number)}
                      aria-describedby={
                        fieldErrors.sender_number ? "sender-number-error" : undefined
                      }
                      onChange={(event) => setSenderNumber(event.target.value)}
                      placeholder="01712345678"
                    />
                    <FieldError
                      id="sender-number-error"
                      message={fieldErrors.sender_number}
                    />
                  </div>
                )}

                <div>
                  <Label htmlFor="transaction-id">Transaction ID</Label>
                  <Input
                    id="transaction-id"
                    value={transactionId}
                    maxLength={100}
                    autoComplete="off"
                    spellCheck={false}
                    invalid={Boolean(fieldErrors.transaction_id)}
                    aria-describedby={
                      fieldErrors.transaction_id ? "transaction-id-error" : undefined
                    }
                    onChange={(event) => setTransactionId(event.target.value)}
                    placeholder="8N7A6B5C4D"
                  />
                  <FieldError
                    id="transaction-id-error"
                    message={fieldErrors.transaction_id}
                  />
                </div>

                <div>
                  <Label htmlFor="payment-screenshot">
                    Payment screenshot{config.screenshot_required ? "" : " (optional)"}
                  </Label>
                  <input
                    ref={screenshotInputRef}
                    id="payment-screenshot"
                    type="file"
                    accept="image/jpeg,image/png,image/webp"
                    aria-invalid={Boolean(fieldErrors.screenshot) || undefined}
                    aria-describedby={
                      fieldErrors.screenshot
                        ? "payment-screenshot-error"
                        : "payment-screenshot-help"
                    }
                    onChange={(event) =>
                      setScreenshot(event.target.files?.[0] ?? null)
                    }
                    className="block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-[0.9231rem] text-zinc-700 file:mr-3 file:rounded-md file:border-0 file:bg-orange-50 file:px-3 file:py-1.5 file:text-[0.8462rem] file:font-medium file:text-orange-700 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300 dark:file:bg-orange-500/15 dark:file:text-orange-300"
                  />
                  <p id="payment-screenshot-help" className="mt-1.5 text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                    JPG, PNG, or WebP up to {Math.round(config.screenshot_max_size_kb / 1024)} MB.
                    {screenshot ? ` Selected: ${screenshot.name}.` : ""}
                  </p>
                  <FieldError
                    id="payment-screenshot-error"
                    message={fieldErrors.screenshot}
                  />
                </div>

                <div>
                  <Label htmlFor="payment-note">Note (optional)</Label>
                  <textarea
                    id="payment-note"
                    rows={3}
                    maxLength={2000}
                    value={note}
                    aria-invalid={Boolean(fieldErrors.note) || undefined}
                    aria-describedby={fieldErrors.note ? "payment-note-error" : undefined}
                    onChange={(event) => setNote(event.target.value)}
                    className={`mt-1.5 ${textareaClassName}`}
                    placeholder="Any additional information about this payment."
                  />
                  <FieldError id="payment-note-error" message={fieldErrors.note} />
                </div>

                <div className="flex flex-wrap justify-end gap-2">
                  <Link
                    href="/billing/payments"
                    className={buttonClassName({ variant: "secondary" })}
                  >
                    Cancel
                  </Link>
                  <Button type="submit" disabled={submitting || methods.length === 0}>
                    {submitting && <Spinner className="h-4 w-4" />}
                    Submit payment
                  </Button>
                </div>
              </form>
            </Card>

            <Card className="min-w-0 overflow-hidden lg:sticky lg:top-24">
              <SectionHeader
                icon={<TrendUpIcon className="h-4 w-4" />}
                title="Order summary"
                description={`Order ${order.order_number}`}
              />
              <div className="space-y-4 p-5">
                <div>
                  <h2 className="text-[1.2308rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
                    {order.plan.name ?? "Selected plan"}
                  </h2>
                  <div className="mt-2 flex flex-wrap gap-2">
                    <Badge variant="blue">
                      {billingCycleLabel(order.billing_cycle)}
                    </Badge>
                    <Badge variant="green">{order.duration_days} days</Badge>
                    <Badge variant="orange">
                      {orderStatusLabel(order.status, order.status_label)}
                    </Badge>
                  </div>
                </div>

                <dl className="space-y-3 text-[0.9231rem]">
                  <div className="flex items-center justify-between gap-4">
                    <dt className="text-zinc-500 dark:text-zinc-400">Plan price</dt>
                    <dd className="font-medium text-zinc-900 dark:text-zinc-100">
                      {formatMoney(order.plan_price, order.currency)}
                    </dd>
                  </div>
                  <div className="flex items-center justify-between gap-4">
                    <dt className="text-zinc-500 dark:text-zinc-400">Discount</dt>
                    <dd className="font-medium text-zinc-900 dark:text-zinc-100">
                      {formatMoney(order.total_discount, order.currency)}
                    </dd>
                  </div>
                  <div className="flex items-center justify-between gap-4">
                    <dt className="text-zinc-500 dark:text-zinc-400">Tax</dt>
                    <dd className="font-medium text-zinc-900 dark:text-zinc-100">
                      {formatMoney(order.tax_amount, order.currency)}
                    </dd>
                  </div>
                  <div className="flex items-center justify-between gap-4 border-t border-zinc-200 pt-3 dark:border-zinc-800">
                    <dt className="text-[1.0769rem] font-semibold text-zinc-900 dark:text-zinc-100">
                      Total
                    </dt>
                    <dd className="text-[1.3077rem] font-semibold tracking-tight text-orange-600 dark:text-orange-400">
                      {formatMoney(order.total, order.currency)}
                    </dd>
                  </div>
                </dl>

                {order.expires_at && (
                  <p className="rounded-lg border border-zinc-200 px-3 py-2 text-[0.8462rem] text-zinc-500 dark:border-zinc-800 dark:text-zinc-400">
                    Payment expiry: {new Date(order.expires_at).toLocaleString()}
                  </p>
                )}
              </div>
            </Card>
            </div>
          </div>
        )}
      </div>
    </WorkspaceLayout>
  );
}

export default function SubmitPaymentPage() {
  return (
    <Suspense fallback={<SessionCheckingScreen />}>
      <SubmitPaymentContent />
    </Suspense>
  );
}
