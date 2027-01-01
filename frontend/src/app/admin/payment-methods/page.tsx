"use client";

import { useCallback, useEffect, useRef, useState, type FormEvent } from "react";
import Image from "next/image";
import { useRouter } from "next/navigation";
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
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "@/components/ui";
import { PlusIcon, TrendUpIcon } from "@/components/icons";
import {
  AuthError,
  getSessionUser,
  peekSessionUser,
  type AuthUser,
} from "@/lib/auth";
import {
  PAYMENT_METHOD_TYPES,
  createPaymentMethod,
  deletePaymentMethodLogo,
  getAdminPaymentMethods,
  updatePaymentMethod,
  uploadPaymentMethodLogo,
  type PaymentMethod,
  type PaymentMethodInput,
  type PaymentMethodType,
} from "@/lib/payments";

const textareaClassName =
  "w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-[1rem] text-zinc-900 outline-none transition placeholder:text-zinc-400 focus:border-orange-500 focus:ring-2 focus:ring-orange-500/20 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100 dark:placeholder:text-zinc-500";

const selectClassName =
  "w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-[1rem] text-zinc-900 outline-none transition focus:border-orange-500 focus:ring-2 focus:ring-orange-500/20 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100";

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

function FieldError({ id, message }: { id: string; message?: string }) {
  if (!message) return null;

  return (
    <p id={id} role="alert" className="mt-1.5 text-[0.8462rem] text-red-600 dark:text-red-400">
      {message}
    </p>
  );
}

type MethodForm = {
  name: string;
  payment_type: PaymentMethodType;
  account_number: string;
  account_type: string;
  instructions: string;
  is_active: boolean;
};

const emptyForm: MethodForm = {
  name: "",
  payment_type: "bkash",
  account_number: "",
  account_type: "",
  instructions: "",
  is_active: true,
};

export default function AdminPaymentMethodsPage() {
  const router = useRouter();
  const [user, setUser] = useState<AuthUser | null>(() => peekSessionUser() ?? null);
  const [authState, setAuthState] = useState<"checking" | "ready" | "error">(
    () => (peekSessionUser() ? "ready" : "checking"),
  );
  const [authError, setAuthError] = useState("");
  const [methods, setMethods] = useState<PaymentMethod[]>([]);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState("");
  const [pageError, setPageError] = useState("");
  const [pageSuccess, setPageSuccess] = useState("");
  const [form, setForm] = useState<MethodForm>(emptyForm);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [logoFile, setLogoFile] = useState<File | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);
  const [busyId, setBusyId] = useState<number | null>(null);
  const formRef = useRef<HTMLDivElement>(null);
  const logoInputRef = useRef<HTMLInputElement>(null);

  const refreshMethods = useCallback(async () => {
    setLoading(true);
    try {
      setMethods(await getAdminPaymentMethods());
      setLoadError("");
    } catch (error) {
      setLoadError(getErrorMessage(error, "Unable to load payment methods."));
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    let active = true;

    getSessionUser()
      .then((sessionUser) => {
        if (!active) return;
        if (!sessionUser) {
          router.replace("/login");
          return;
        }
        if (sessionUser.role !== "super_admin") {
          router.replace("/dashboard");
          return;
        }

        setUser(sessionUser);
        setAuthState("ready");
        void refreshMethods();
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
  }, [refreshMethods, router]);

  const clearAlerts = () => {
    setPageError("");
    setPageSuccess("");
  };

  const resetForm = () => {
    setEditingId(null);
    setForm(emptyForm);
    setFieldErrors({});
    setLogoFile(null);
    if (logoInputRef.current) {
      logoInputRef.current.value = "";
    }
  };

  const startCreating = () => {
    clearAlerts();
    resetForm();
    formRef.current?.scrollIntoView({ behavior: "smooth", block: "start" });
  };

  const startEditing = (method: PaymentMethod) => {
    clearAlerts();
    setEditingId(method.id);
    setForm({
      name: method.name,
      payment_type: method.payment_type,
      account_number: method.account_number,
      account_type: method.account_type,
      instructions: method.instructions ?? "",
      is_active: method.is_active,
    });
    setFieldErrors({});
    setLogoFile(null);
    if (logoInputRef.current) {
      logoInputRef.current.value = "";
    }
    formRef.current?.scrollIntoView({ behavior: "smooth", block: "start" });
  };

  const handleSave = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (saving) return;

    const errors: Record<string, string> = {};
    if (form.name.trim().length === 0) errors.name = "Enter a method name.";
    if (form.account_number.trim().length === 0) {
      errors.account_number = "Enter the account number.";
    }
    if (form.account_type.trim().length === 0) {
      errors.account_type = "Enter the account type.";
    }
    setFieldErrors(errors);
    if (Object.keys(errors).length > 0) {
      setPageError("Please fix the highlighted fields before saving.");
      setPageSuccess("");
      return;
    }

    const input: PaymentMethodInput = {
      name: form.name.trim(),
      payment_type: form.payment_type,
      account_number: form.account_number.trim(),
      account_type: form.account_type.trim(),
      instructions:
        form.instructions.trim() === "" ? null : form.instructions.trim(),
      is_active: form.is_active,
    };

    setSaving(true);
    clearAlerts();
    try {
      if (editingId === null) {
        await createPaymentMethod(input, logoFile);
      } else {
        await updatePaymentMethod(editingId, input);
        if (logoFile) {
          await uploadPaymentMethodLogo(editingId, logoFile);
        }
      }
      await refreshMethods();
      resetForm();
      setPageSuccess(editingId === null ? "Payment method created." : "Payment method updated.");
    } catch (error) {
      if (error instanceof AuthError && error.status === 401) {
        router.replace("/login");
        return;
      }
      if (error instanceof AuthError) {
        setFieldErrors(normalizeFieldErrors(error));
      }
      setPageError(getErrorMessage(error, "Unable to save the payment method."));
    } finally {
      setSaving(false);
    }
  };

  const handleToggleActive = async (method: PaymentMethod) => {
    if (busyId !== null) return;

    setBusyId(method.id);
    clearAlerts();
    try {
      await updatePaymentMethod(method.id, { is_active: !method.is_active });
      await refreshMethods();
      setPageSuccess(
        method.is_active
          ? `${method.name} deactivated.`
          : `${method.name} activated.`,
      );
    } catch (error) {
      if (error instanceof AuthError && error.status === 401) {
        router.replace("/login");
        return;
      }
      setPageError(getErrorMessage(error, "Unable to update the payment method."));
    } finally {
      setBusyId(null);
    }
  };

  const handleRemoveLogo = async (method: PaymentMethod) => {
    if (busyId !== null) return;

    setBusyId(method.id);
    clearAlerts();
    try {
      await deletePaymentMethodLogo(method.id);
      await refreshMethods();
      setPageSuccess(`Logo removed from ${method.name}.`);
    } catch (error) {
      if (error instanceof AuthError && error.status === 401) {
        router.replace("/login");
        return;
      }
      setPageError(getErrorMessage(error, "Unable to remove the payment method logo."));
    } finally {
      setBusyId(null);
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

  const editingMethod = methods.find((method) => method.id === editingId) ?? null;

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Payment Methods"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[1180px] space-y-5">
        <header className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h1 className="text-balance text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
              Payment methods
            </h1>
            <p className="mt-1 text-pretty text-[1rem] text-zinc-500 dark:text-zinc-400">
              Configure the manual payment channels and instructions shown to Houses.
            </p>
          </div>
          {editingId !== null && (
            <Button type="button" variant="secondary" size="small" onClick={startCreating}>
              <PlusIcon className="h-4 w-4" />
              New method
            </Button>
          )}
        </header>

        <div className="space-y-3" aria-live="polite">
          {pageError && <Alert variant="error">{pageError}</Alert>}
          {pageSuccess && <Alert variant="success">{pageSuccess}</Alert>}
          {loadError && <Alert variant="error">{loadError}</Alert>}
        </div>

        <div ref={formRef} className="scroll-mt-24">
          <Card className="min-w-0 overflow-hidden">
            <SectionHeader
              icon={<TrendUpIcon className="h-4 w-4" />}
              title={editingMethod ? `Edit ${editingMethod.name}` : "Add payment method"}
              description={
                editingMethod
                  ? "Existing payment history keeps the snapshot captured at submission time."
                  : "Create a manual payment method with account details and instructions."
              }
              action={
                editingMethod ? (
                  <Button type="button" variant="secondary" size="small" onClick={startCreating}>
                    Cancel editing
                  </Button>
                ) : undefined
              }
            />

            <form onSubmit={handleSave} className="space-y-5 p-5" noValidate>
              <div className="grid gap-4 md:grid-cols-2">
                <div>
                  <Label htmlFor="payment-method-name">Name</Label>
                  <Input
                    id="payment-method-name"
                    value={form.name}
                    maxLength={100}
                    invalid={Boolean(fieldErrors.name)}
                    aria-describedby={fieldErrors.name ? "payment-method-name-error" : undefined}
                    onChange={(event) =>
                      setForm((current) => ({ ...current, name: event.target.value }))
                    }
                    placeholder="bKash Personal"
                  />
                  <FieldError id="payment-method-name-error" message={fieldErrors.name} />
                </div>
                <div>
                  <Label htmlFor="payment-method-type">Payment type</Label>
                  <select
                    id="payment-method-type"
                    value={form.payment_type}
                    aria-invalid={Boolean(fieldErrors.payment_type) || undefined}
                    aria-describedby={
                      fieldErrors.payment_type ? "payment-method-type-error" : undefined
                    }
                    onChange={(event) =>
                      setForm((current) => ({
                        ...current,
                        payment_type: event.target.value as PaymentMethodType,
                      }))
                    }
                    className={`mt-0 ${selectClassName}`}
                  >
                    {PAYMENT_METHOD_TYPES.map((type) => (
                      <option key={type.value} value={type.value}>
                        {type.label}
                      </option>
                    ))}
                  </select>
                  <FieldError
                    id="payment-method-type-error"
                    message={fieldErrors.payment_type}
                  />
                </div>
              </div>

              <div className="grid gap-4 md:grid-cols-2">
                <div>
                  <Label htmlFor="payment-method-account-number">Account number</Label>
                  <Input
                    id="payment-method-account-number"
                    value={form.account_number}
                    maxLength={100}
                    invalid={Boolean(fieldErrors.account_number)}
                    aria-describedby={
                      fieldErrors.account_number
                        ? "payment-method-account-number-error"
                        : undefined
                    }
                    onChange={(event) =>
                      setForm((current) => ({
                        ...current,
                        account_number: event.target.value,
                      }))
                    }
                    placeholder="01712345678"
                  />
                  <FieldError
                    id="payment-method-account-number-error"
                    message={fieldErrors.account_number}
                  />
                </div>
                <div>
                  <Label htmlFor="payment-method-account-type">Account type</Label>
                  <Input
                    id="payment-method-account-type"
                    value={form.account_type}
                    maxLength={100}
                    invalid={Boolean(fieldErrors.account_type)}
                    aria-describedby={
                      fieldErrors.account_type
                        ? "payment-method-account-type-error"
                        : undefined
                    }
                    onChange={(event) =>
                      setForm((current) => ({
                        ...current,
                        account_type: event.target.value,
                      }))
                    }
                    placeholder="Personal"
                  />
                  <FieldError
                    id="payment-method-account-type-error"
                    message={fieldErrors.account_type}
                  />
                </div>
              </div>

              <div>
                <Label htmlFor="payment-method-instructions">Payment instructions</Label>
                <textarea
                  id="payment-method-instructions"
                  rows={3}
                  maxLength={5000}
                  value={form.instructions}
                  aria-invalid={Boolean(fieldErrors.instructions) || undefined}
                  aria-describedby={
                    fieldErrors.instructions ? "payment-method-instructions-error" : undefined
                  }
                  onChange={(event) =>
                    setForm((current) => ({
                      ...current,
                      instructions: event.target.value,
                    }))
                  }
                  className={`mt-1.5 ${textareaClassName}`}
                  placeholder="Send money using the Send Money option and submit the transaction ID."
                />
                <FieldError
                  id="payment-method-instructions-error"
                  message={fieldErrors.instructions}
                />
              </div>

              <div className="grid gap-4 md:grid-cols-2">
                <div>
                  <Label htmlFor="payment-method-logo">Logo (optional)</Label>
                  <input
                    ref={logoInputRef}
                    id="payment-method-logo"
                    type="file"
                    accept="image/jpeg,image/png,image/webp"
                    aria-describedby={
                      fieldErrors.logo ? "payment-method-logo-error" : "payment-method-logo-help"
                    }
                    onChange={(event) =>
                      setLogoFile(event.target.files?.[0] ?? null)
                    }
                    className="block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-[0.9231rem] text-zinc-700 file:mr-3 file:rounded-md file:border-0 file:bg-orange-50 file:px-3 file:py-1.5 file:text-[0.8462rem] file:font-medium file:text-orange-700 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300 dark:file:bg-orange-500/15 dark:file:text-orange-300"
                  />
                  <p id="payment-method-logo-help" className="mt-1.5 text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                    JPG, PNG, or WebP. Uploaded images are re-encoded to WebP.
                  </p>
                  <FieldError id="payment-method-logo-error" message={fieldErrors.logo} />
                </div>
                <label className="flex items-center gap-2.5 self-end rounded-lg border border-zinc-200 px-3 py-2.5 text-[0.9231rem] dark:border-zinc-800">
                  <input
                    type="checkbox"
                    className="h-4 w-4 accent-orange-600"
                    checked={form.is_active}
                    onChange={(event) =>
                      setForm((current) => ({
                        ...current,
                        is_active: event.target.checked,
                      }))
                    }
                  />
                  <span>
                    <span className="block font-medium text-zinc-800 dark:text-zinc-200">
                      Active
                    </span>
                    <span className="block text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                      Available for new payment submissions
                    </span>
                  </span>
                </label>
              </div>

              <div className="flex flex-wrap justify-end gap-2">
                {editingMethod && (
                  <Button type="button" variant="secondary" onClick={resetForm}>
                    Cancel
                  </Button>
                )}
                <Button type="submit" disabled={saving}>
                  {saving && <Spinner className="h-4 w-4" />}
                  {editingMethod ? "Save changes" : "Create payment method"}
                </Button>
              </div>
            </form>
          </Card>
        </div>

        <Card className="min-w-0 overflow-hidden">
          <SectionHeader
            icon={<TrendUpIcon className="h-4 w-4" />}
            title="Configured payment methods"
            description="Inactive methods are hidden from Houses but stay visible here."
          />
          <div className="p-5">
            {loading ? (
              <div className="space-y-3" role="status" aria-live="polite">
                <Skeleton className="h-10 w-full" />
                <Skeleton className="h-10 w-full" />
                <Skeleton className="h-10 w-full" />
              </div>
            ) : methods.length === 0 ? (
              <p className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                No payment methods configured yet. Add bKash, Nagad, bank transfer, or another manual method above.
              </p>
            ) : (
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Method</TableHead>
                    <TableHead>Account</TableHead>
                    <TableHead>Type</TableHead>
                    <TableHead>Status</TableHead>
                    <TableHead className="text-right">Actions</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {methods.map((method) => (
                    <TableRow key={method.id}>
                      <TableCell>
                        <div className="flex items-center gap-3">
                          {method.logo_url ? (
                            <Image
                              src={method.logo_url}
                              alt=""
                              width={36}
                              height={36}
                              unoptimized
                              className="h-9 w-9 shrink-0 rounded-lg border border-zinc-200 bg-white object-contain p-1 dark:border-zinc-700"
                            />
                          ) : (
                            <span
                              aria-hidden="true"
                              className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-orange-50 text-[0.8462rem] font-semibold text-orange-700 dark:bg-orange-500/15 dark:text-orange-300"
                            >
                              {method.payment_type_label.slice(0, 2).toUpperCase()}
                            </span>
                          )}
                          <div className="min-w-0">
                            <p className="font-medium text-zinc-900 dark:text-zinc-100">
                              {method.name}
                            </p>
                            {method.instructions && (
                              <p className="mt-0.5 max-w-[300px] text-pretty text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                                {method.instructions}
                              </p>
                            )}
                          </div>
                        </div>
                      </TableCell>
                      <TableCell>
                        <p className="font-mono text-[0.9231rem] text-zinc-800 dark:text-zinc-200">
                          {method.account_number}
                        </p>
                        <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                          {method.account_type}
                        </p>
                      </TableCell>
                      <TableCell>
                        <div className="flex flex-wrap items-center gap-2">
                          <Badge variant="orange">{method.payment_type_label}</Badge>
                          {method.requires_sender_number && (
                            <Badge variant="blue">Sender number</Badge>
                          )}
                        </div>
                      </TableCell>
                      <TableCell>
                        {method.is_active ? (
                          <Badge variant="green">Active</Badge>
                        ) : (
                          <Badge variant="violet">Inactive</Badge>
                        )}
                      </TableCell>
                      <TableCell className="text-right">
                        <div className="flex flex-wrap justify-end gap-2">
                          <Button
                            type="button"
                            variant="secondary"
                            size="compact"
                            onClick={() => startEditing(method)}
                          >
                            Edit
                          </Button>
                          <Button
                            type="button"
                            variant="secondary"
                            size="compact"
                            disabled={busyId === method.id}
                            onClick={() => void handleToggleActive(method)}
                          >
                            {method.is_active ? "Deactivate" : "Activate"}
                          </Button>
                          {method.logo_url && (
                            <Button
                              type="button"
                              variant="danger"
                              size="compact"
                              disabled={busyId === method.id}
                              onClick={() => void handleRemoveLogo(method)}
                            >
                              Remove logo
                            </Button>
                          )}
                        </div>
                      </TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            )}
          </div>
        </Card>
      </div>
    </WorkspaceLayout>
  );
}
