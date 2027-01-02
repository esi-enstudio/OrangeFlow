"use client";

import { useCallback, useEffect, useRef, useState, type FormEvent } from "react";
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
  createPaymentGateway,
  getAdminPaymentGateways,
  updatePaymentGateway,
  type AdminPaymentGateway,
  type GatewayMode,
  type PaymentGatewayInput,
  type SupportedGatewayDriver,
} from "@/lib/gateways";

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

function credentialLabel(key: string): string {
  return key
    .split("_")
    .filter(Boolean)
    .map((part) => part.charAt(0).toUpperCase() + part.slice(1))
    .join(" ");
}

function FieldError({ id, message }: { id: string; message?: string }) {
  if (!message) return null;

  return (
    <p id={id} role="alert" className="mt-1.5 text-[0.8462rem] text-red-600 dark:text-red-400">
      {message}
    </p>
  );
}

type GatewayForm = {
  name: string;
  driver: string;
  merchant_id: string;
  mode: GatewayMode;
  is_active: boolean;
  sort_order: string;
  credentials: Record<string, string>;
};

const emptyForm: GatewayForm = {
  name: "",
  driver: "sslcommerz",
  merchant_id: "",
  mode: "sandbox",
  is_active: false,
  sort_order: "0",
  credentials: {},
};

export default function AdminPaymentGatewaysPage() {
  const router = useRouter();
  const [user, setUser] = useState<AuthUser | null>(() => peekSessionUser() ?? null);
  const [authState, setAuthState] = useState<"checking" | "ready" | "error">(
    () => (peekSessionUser() ? "ready" : "checking"),
  );
  const [authError, setAuthError] = useState("");
  const [gateways, setGateways] = useState<AdminPaymentGateway[]>([]);
  const [drivers, setDrivers] = useState<SupportedGatewayDriver[]>([]);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState("");
  const [pageError, setPageError] = useState("");
  const [pageSuccess, setPageSuccess] = useState("");
  const [form, setForm] = useState<GatewayForm>(emptyForm);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);
  const [busyId, setBusyId] = useState<number | null>(null);
  const formRef = useRef<HTMLDivElement>(null);

  const refreshGateways = useCallback(async () => {
    setLoading(true);
    try {
      const result = await getAdminPaymentGateways();
      setGateways(result.gateways);
      setDrivers(result.drivers);
      setLoadError("");
      setForm((current) =>
        result.drivers.some((driver) => driver.driver === current.driver)
          ? current
          : {
              ...current,
              driver: result.drivers[0]?.driver ?? current.driver,
            },
      );
    } catch (error) {
      setLoadError(getErrorMessage(error, "Unable to load payment gateways."));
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
        void refreshGateways();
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
  }, [refreshGateways, router]);

  const clearAlerts = () => {
    setPageError("");
    setPageSuccess("");
  };

  const resetForm = () => {
    setEditingId(null);
    setForm(emptyForm);
    setFieldErrors({});
  };

  const startCreating = () => {
    clearAlerts();
    resetForm();
    formRef.current?.scrollIntoView({ behavior: "smooth", block: "start" });
  };

  const startEditing = (gateway: AdminPaymentGateway) => {
    clearAlerts();
    setEditingId(gateway.id);
    setForm({
      name: gateway.name,
      driver: gateway.driver,
      merchant_id: gateway.merchant_id ?? "",
      mode: gateway.mode,
      is_active: gateway.is_active,
      sort_order: String(gateway.sort_order),
      credentials: {},
    });
    setFieldErrors({});
    formRef.current?.scrollIntoView({ behavior: "smooth", block: "start" });
  };

  const editingGateway = gateways.find((gateway) => gateway.id === editingId) ?? null;
  const selectedDriver =
    drivers.find((driver) => driver.driver === form.driver) ?? drivers[0] ?? null;

  const handleDriverChange = (driver: string) => {
    setForm((current) => ({ ...current, driver, credentials: {} }));
    setFieldErrors({});
  };

  const handleSave = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (saving) return;

    const errors: Record<string, string> = {};
    if (form.name.trim().length === 0) errors.name = "Enter a gateway name.";
    if (form.driver.trim().length === 0) errors.driver = "Choose a gateway driver.";

    const credentialKeys = selectedDriver?.credential_keys ?? [];
    for (const key of credentialKeys) {
      const value = (form.credentials[key] ?? "").trim();
      const alreadyConfigured = editingGateway?.credentials_configured[key] === true;

      if (form.is_active && value === "" && !alreadyConfigured) {
        errors[`credentials.${key}`] = `${credentialLabel(key)} is required before activating this gateway.`;
      }
    }

    setFieldErrors(errors);
    if (Object.keys(errors).length > 0) {
      setPageError("Please fix the highlighted fields before saving.");
      setPageSuccess("");
      return;
    }

    const credentials: Record<string, string> = {};
    for (const key of credentialKeys) {
      const value = (form.credentials[key] ?? "").trim();
      if (value !== "") credentials[key] = value;
    }

    const input: PaymentGatewayInput = {
      name: form.name.trim(),
      driver: form.driver,
      merchant_id: form.merchant_id.trim() === "" ? null : form.merchant_id.trim(),
      mode: form.mode,
      is_active: form.is_active,
      sort_order: Math.max(0, Number.parseInt(form.sort_order, 10) || 0),
      credentials,
    };

    setSaving(true);
    clearAlerts();
    try {
      if (editingId !== null) {
        await updatePaymentGateway(editingId, input);
        setPageSuccess(`${input.name} updated.`);
      } else {
        await createPaymentGateway(input);
        setPageSuccess(`${input.name} created.`);
      }
      resetForm();
      await refreshGateways();
    } catch (error) {
      if (error instanceof AuthError && error.status === 401) {
        router.replace("/login");
        return;
      }
      if (error instanceof AuthError) {
        const mapped: Record<string, string> = {};
        for (const [field, message] of Object.entries(normalizeFieldErrors(error))) {
          mapped[field] = message;
        }
        setFieldErrors(mapped);
      }
      setPageError(getErrorMessage(error, "Unable to save the payment gateway."));
    } finally {
      setSaving(false);
    }
  };

  const handleToggleActive = async (gateway: AdminPaymentGateway) => {
    if (busyId !== null) return;

    setBusyId(gateway.id);
    clearAlerts();
    try {
      await updatePaymentGateway(gateway.id, { is_active: !gateway.is_active });
      await refreshGateways();
      setPageSuccess(
        gateway.is_active ? `${gateway.name} deactivated.` : `${gateway.name} activated.`,
      );
    } catch (error) {
      if (error instanceof AuthError && error.status === 401) {
        router.replace("/login");
        return;
      }
      setPageError(getErrorMessage(error, "Unable to update the payment gateway."));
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

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Payment Gateways"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[1180px] space-y-5">
        <header className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h1 className="text-balance text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
              Payment gateways
            </h1>
            <p className="mt-1 text-pretty text-[1rem] text-zinc-500 dark:text-zinc-400">
              Configure online payment gateways. Credentials are encrypted and never shown again.
            </p>
          </div>
          {editingId !== null && (
            <Button type="button" variant="secondary" size="small" onClick={startCreating}>
              <PlusIcon className="h-4 w-4" />
              New gateway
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
              title={editingGateway ? `Edit ${editingGateway.name}` : "Add payment gateway"}
              description={
                editingGateway
                  ? "Leave a credential blank to keep the saved value."
                  : "Choose a driver and enter the gateway API credentials."
              }
              action={
                editingGateway ? (
                  <Button type="button" variant="secondary" size="small" onClick={startCreating}>
                    Cancel editing
                  </Button>
                ) : undefined
              }
            />

            <form onSubmit={handleSave} className="space-y-5 p-5" noValidate>
              <div className="grid gap-4 md:grid-cols-2">
                <div>
                  <Label htmlFor="gateway-name">Gateway name</Label>
                  <Input
                    id="gateway-name"
                    value={form.name}
                    maxLength={100}
                    invalid={Boolean(fieldErrors.name)}
                    aria-describedby={fieldErrors.name ? "gateway-name-error" : undefined}
                    onChange={(event) =>
                      setForm((current) => ({ ...current, name: event.target.value }))
                    }
                    placeholder="SSLCommerz"
                  />
                  <FieldError id="gateway-name-error" message={fieldErrors.name} />
                </div>
                <div>
                  <Label htmlFor="gateway-driver">Driver</Label>
                  <select
                    id="gateway-driver"
                    value={form.driver}
                    aria-invalid={Boolean(fieldErrors.driver) || undefined}
                    aria-describedby={fieldErrors.driver ? "gateway-driver-error" : undefined}
                    onChange={(event) => handleDriverChange(event.target.value)}
                    className={`mt-0 ${selectClassName}`}
                  >
                    {drivers.map((driver) => (
                      <option key={driver.driver} value={driver.driver}>
                        {driver.name}
                        {driver.supports_recurring ? " (recurring supported)" : ""}
                      </option>
                    ))}
                  </select>
                  <FieldError id="gateway-driver-error" message={fieldErrors.driver} />
                </div>
              </div>

              <div className="grid gap-4 md:grid-cols-2">
                <div>
                  <Label htmlFor="gateway-merchant-id">Merchant ID (optional)</Label>
                  <Input
                    id="gateway-merchant-id"
                    value={form.merchant_id}
                    maxLength={100}
                    invalid={Boolean(fieldErrors.merchant_id)}
                    aria-describedby={
                      fieldErrors.merchant_id ? "gateway-merchant-id-error" : undefined
                    }
                    onChange={(event) =>
                      setForm((current) => ({ ...current, merchant_id: event.target.value }))
                    }
                    placeholder="MERCHANT-001"
                  />
                  <FieldError id="gateway-merchant-id-error" message={fieldErrors.merchant_id} />
                </div>
                <div>
                  <Label htmlFor="gateway-mode">Mode</Label>
                  <select
                    id="gateway-mode"
                    value={form.mode}
                    onChange={(event) =>
                      setForm((current) => ({
                        ...current,
                        mode: event.target.value === "production" ? "production" : "sandbox",
                      }))
                    }
                    className={`mt-0 ${selectClassName}`}
                  >
                    <option value="sandbox">Sandbox</option>
                    <option value="production">Production</option>
                  </select>
                </div>
              </div>

              {selectedDriver !== null && (
                <fieldset className="space-y-4">
                  <legend className="text-[0.9231rem] font-semibold text-zinc-800 dark:text-zinc-200">
                    API credentials ({selectedDriver.name})
                  </legend>
                  <div className="grid gap-4 md:grid-cols-2">
                    {selectedDriver.credential_keys.map((key) => {
                      const configured = editingGateway?.credentials_configured[key] === true;
                      return (
                        <div key={key}>
                          <Label htmlFor={`gateway-credential-${key}`}>
                            {credentialLabel(key)}
                            {configured ? " (configured)" : ""}
                          </Label>
                          <Input
                            id={`gateway-credential-${key}`}
                            type="password"
                            autoComplete="off"
                            value={form.credentials[key] ?? ""}
                            maxLength={500}
                            invalid={Boolean(fieldErrors[`credentials.${key}`])}
                            aria-describedby={
                              fieldErrors[`credentials.${key}`]
                                ? `gateway-credential-${key}-error`
                                : undefined
                            }
                            onChange={(event) =>
                              setForm((current) => ({
                                ...current,
                                credentials: {
                                  ...current.credentials,
                                  [key]: event.target.value,
                                },
                              }))
                            }
                            placeholder={
                              configured
                                ? "Leave blank to keep the saved value"
                                : credentialLabel(key)
                            }
                          />
                          <FieldError
                            id={`gateway-credential-${key}-error`}
                            message={fieldErrors[`credentials.${key}`]}
                          />
                        </div>
                      );
                    })}
                  </div>
                </fieldset>
              )}

              <div className="grid gap-4 md:grid-cols-2">
                <div>
                  <Label htmlFor="gateway-sort-order">Sort order</Label>
                  <Input
                    id="gateway-sort-order"
                    type="number"
                    min={0}
                    max={100000}
                    value={form.sort_order}
                    invalid={Boolean(fieldErrors.sort_order)}
                    onChange={(event) =>
                      setForm((current) => ({ ...current, sort_order: event.target.value }))
                    }
                  />
                  <FieldError id="gateway-sort-order-error" message={fieldErrors.sort_order} />
                </div>
                <label className="flex items-center gap-2.5 self-end rounded-lg border border-zinc-200 px-3 py-2.5 text-[0.9231rem] dark:border-zinc-800">
                  <input
                    type="checkbox"
                    className="h-4 w-4 accent-orange-600"
                    checked={form.is_active}
                    onChange={(event) =>
                      setForm((current) => ({ ...current, is_active: event.target.checked }))
                    }
                  />
                  <span>
                    <span className="block font-medium text-zinc-800 dark:text-zinc-200">
                      Active
                    </span>
                    <span className="block text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                      Available to Houses for online payment
                    </span>
                  </span>
                </label>
              </div>

              <div className="flex flex-wrap justify-end gap-2">
                {editingGateway && (
                  <Button type="button" variant="secondary" onClick={resetForm}>
                    Cancel
                  </Button>
                )}
                <Button type="submit" disabled={saving || drivers.length === 0}>
                  {saving && <Spinner className="h-4 w-4" />}
                  {editingGateway ? "Save changes" : "Create payment gateway"}
                </Button>
              </div>
            </form>
          </Card>
        </div>

        <Card className="min-w-0 overflow-hidden">
          <SectionHeader
            icon={<TrendUpIcon className="h-4 w-4" />}
            title="Configured payment gateways"
            description="Inactive gateways are hidden from Houses but stay visible here."
          />
          <div className="p-5">
            {loading ? (
              <div className="space-y-3" role="status" aria-live="polite">
                <Skeleton className="h-10 w-full" />
                <Skeleton className="h-10 w-full" />
              </div>
            ) : gateways.length === 0 ? (
              <p className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                No payment gateways configured yet. Add one above to enable online payment.
              </p>
            ) : (
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Gateway</TableHead>
                    <TableHead>Driver</TableHead>
                    <TableHead>Mode</TableHead>
                    <TableHead>Credentials</TableHead>
                    <TableHead>Status</TableHead>
                    <TableHead className="text-right">Actions</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {gateways.map((gateway) => (
                    <TableRow key={gateway.id}>
                      <TableCell>
                        <p className="font-medium text-zinc-900 dark:text-zinc-100">{gateway.name}</p>
                        <p className="font-mono text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                          {gateway.slug}
                        </p>
                        {gateway.merchant_id && (
                          <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                            Merchant: {gateway.merchant_id}
                          </p>
                        )}
                      </TableCell>
                      <TableCell>
                        <p>{gateway.driver_name ?? gateway.driver}</p>
                        {gateway.supports_recurring && (
                          <Badge variant="blue">Recurring</Badge>
                        )}
                      </TableCell>
                      <TableCell>
                        <Badge variant={gateway.mode === "production" ? "green" : "orange"}>
                          {gateway.mode_label || gateway.mode}
                        </Badge>
                      </TableCell>
                      <TableCell>
                        {Object.keys(gateway.credentials_configured).length === 0 ? (
                          <span className="text-zinc-500 dark:text-zinc-400">—</span>
                        ) : Object.values(gateway.credentials_configured).every(Boolean) ? (
                          <Badge variant="green">Configured</Badge>
                        ) : (
                          <Badge variant="violet">Incomplete</Badge>
                        )}
                      </TableCell>
                      <TableCell>
                        {gateway.is_active ? (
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
                            onClick={() => startEditing(gateway)}
                          >
                            Edit
                          </Button>
                          <Button
                            type="button"
                            variant="secondary"
                            size="compact"
                            disabled={busyId === gateway.id}
                            onClick={() => void handleToggleActive(gateway)}
                          >
                            {gateway.is_active ? "Deactivate" : "Activate"}
                          </Button>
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
