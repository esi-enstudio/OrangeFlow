import {
  expect,
  request as playwrightRequest,
  test,
  type APIRequestContext,
  type APIResponse,
} from "@playwright/test";

const superAdminEmail = process.env.E2E_SUPER_ADMIN_EMAIL;
const superAdminPassword = process.env.E2E_SUPER_ADMIN_PASSWORD;
const houseAdminEmail = process.env.E2E_HOUSE_ADMIN_EMAIL;
const houseAdminPassword = process.env.E2E_HOUSE_ADMIN_PASSWORD;
const apiUrl = (process.env.E2E_API_URL ?? "http://localhost:8002").replace(/\/$/, "");
const frontendOrigin = (process.env.E2E_BASE_URL ?? "http://localhost:3000").replace(
  /\/$/,
  "",
);

async function csrfHeaders(api: APIRequestContext): Promise<Record<string, string>> {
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

async function rawApiRequest(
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

async function apiRequest(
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

async function apiLogin(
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

test.describe("PRD-03 Subscription order management", () => {
  test.skip(
    !superAdminEmail ||
      !superAdminPassword ||
      !houseAdminEmail ||
      !houseAdminPassword,
    "Set E2E_SUPER_ADMIN_EMAIL, E2E_SUPER_ADMIN_PASSWORD, E2E_HOUSE_ADMIN_EMAIL, and E2E_HOUSE_ADMIN_PASSWORD to run the House Admin order flow.",
  );

  test("House Admin confirms an order, reads order history/details, cancels it, and can create a replacement order", async ({
    page,
  }) => {
    const stamp = Date.now();
    const planName = `E2E Orders Plan ${stamp}`;
    const planSlug = `e2e-orders-plan-${stamp}`;
    let planId: number | null = null;

    const superApi = await playwrightRequest.newContext({ baseURL: apiUrl });
    const houseApi = await playwrightRequest.newContext({ baseURL: apiUrl });

    try {
      await apiLogin(superApi, superAdminEmail!, superAdminPassword!);

      const planResponse = await apiRequest(superApi, "POST", "/admin/plans", {
        name: planName,
        slug: planSlug,
        description: "Plan created for E2E order management coverage",
        display_order: 1,
        is_active: true,
        prices: [
          {
            billing_cycle: "monthly",
            price: "1200.00",
            discount: "200.00",
            duration_days: 30,
          },
        ],
        feature_ids: [],
        limits: [],
      });
      const plan = planResponse.plan as { id: number };
      planId = plan.id;

      await apiLogin(houseApi, houseAdminEmail!, houseAdminPassword!);
      const contextBody = await apiRequest(houseApi, "GET", "/house/context");

      if (!contextBody.house) {
        const houses = contextBody.houses as Array<{ id: string }>;
        expect(houses.length).toBeGreaterThan(0);
        await apiRequest(houseApi, "PUT", "/house/context", {
          house_id: houses[0].id,
        });
      }

      const guestApi = await playwrightRequest.newContext({ baseURL: apiUrl });
      try {
        const guestResponse = await guestApi.get("/api/house/orders", {
          headers: { Accept: "application/json", Origin: frontendOrigin },
        });
        expect(guestResponse.status()).toBe(401);
      } finally {
        await guestApi.dispose();
      }

      const superOrdersResponse = await superApi.get("/api/house/orders", {
        headers: { Accept: "application/json", Origin: frontendOrigin },
      });
      expect(superOrdersResponse.status()).toBe(403);

      const houseAdminState = await houseApi.storageState();
      await page.context().addCookies(houseAdminState.cookies);

      await page.goto(`/billing/checkout?plan=${planId}&cycle=monthly`);
      const checkoutMain = page.getByRole("main");
      await expect(
        checkoutMain.getByRole("heading", { name: "Checkout summary" }),
      ).toBeVisible();
      await expect(
        checkoutMain.getByRole("heading", { name: planName, level: 2 }),
      ).toBeVisible();
      await expect(checkoutMain.getByText("৳1,200", { exact: true })).toBeVisible();
      await expect(checkoutMain.getByText("৳200", { exact: true })).toBeVisible();
      await expect(checkoutMain.getByText("৳1,000", { exact: true })).toBeVisible();

      await checkoutMain.getByRole("button", { name: "Confirm checkout" }).click();
      await expect(
        checkoutMain.getByRole("heading", { name: "Checkout confirmed" }),
      ).toBeVisible();
      const orderNumber = (
        await checkoutMain.getByText(/^SO-\d{8}-[A-Z0-9]{8}$/).textContent()
      )?.trim();
      expect(orderNumber).toBeTruthy();
      await expect(checkoutMain.getByText("Payment awaiting")).toBeVisible();
      await expect(checkoutMain.getByText("৳1,000", { exact: true })).toBeVisible();

      const pendingOrdersBody = await apiRequest(
        houseApi,
        "GET",
        "/house/orders?status=pending_payment",
      );
      const pendingOrders = pendingOrdersBody.orders as Array<Record<string, unknown>>;
      const createdOrder = pendingOrders.find(
        (order) => order.order_number === orderNumber,
      );
      expect(createdOrder).toBeTruthy();
      expect(createdOrder!.status).toBe("pending_payment");
      expect(createdOrder!.status_label).toBe("Payment awaiting");
      expect(createdOrder!.plan).toMatchObject({ name: planName });
      expect(typeof createdOrder!.order_date).toBe("string");
      expect(typeof createdOrder!.expires_at).toBe("string");
      expect(new Date(String(createdOrder!.expires_at)).getTime()).toBeGreaterThan(
        Date.now(),
      );
      expect(pendingOrdersBody.meta).toMatchObject({
        current_page: 1,
        per_page: 20,
      });

      const orderId = Number(createdOrder!.id);
      const detailBody = await apiRequest(houseApi, "GET", `/house/orders/${orderId}`);
      const detail = detailBody.order as {
        id: number;
        status: string;
        total: string;
        plan: { limits: unknown; name: string };
        plan_snapshot: { limits: unknown; name: string };
        pricing_snapshot: { plan_price: string; total: string };
      };
      expect(detail.id).toBe(orderId);
      expect(detail.status).toBe("pending_payment");
      expect(detail.total).toBe("1000.00");
      expect(detail.plan.name).toBe(planName);
      expect(Array.isArray(detail.plan.limits)).toBe(false);
      expect(detail.plan.limits).toEqual({});
      expect(Array.isArray(detail.plan_snapshot.limits)).toBe(false);
      expect(detail.plan_snapshot.limits).toEqual({});
      expect(detail.plan_snapshot.name).toBe(planName);
      expect(detail.pricing_snapshot.plan_price).toBe("1200.00");
      expect(detail.pricing_snapshot.total).toBe("1000.00");

      const invalidFilter = await rawApiRequest(
        houseApi,
        "GET",
        "/house/orders?status=not-a-status",
      );
      expect(invalidFilter.status()).toBe(422);

      await page.goto("/billing/payments");
      const orderRow = page.locator("tbody tr", { hasText: orderNumber! });
      await expect(orderRow).toBeVisible();
      await expect(orderRow).toContainText("Payment awaiting");
      await expect(orderRow).toContainText("৳1,000");
      const expiryCellText = (await orderRow.locator("td").nth(3).innerText()).trim();
      expect(expiryCellText.length).toBeGreaterThan(0);
      expect(expiryCellText).not.toBe("—");

      const cancelledBody = await apiRequest(
        houseApi,
        "POST",
        `/house/orders/${orderId}/cancel`,
      );
      const cancelled = cancelledBody.order as Record<string, unknown>;
      expect(cancelled.status).toBe("cancelled");
      expect(cancelled.status_label).toBe("Cancelled");
      expect(cancelled.total).toBe("1000.00");

      const repeatCancel = await rawApiRequest(
        houseApi,
        "POST",
        `/house/orders/${orderId}/cancel`,
      );
      expect(repeatCancel.status()).toBe(409);

      const cancelledListBody = await apiRequest(
        houseApi,
        "GET",
        "/house/orders?status=cancelled",
      );
      const cancelledOrders = cancelledListBody.orders as Array<Record<string, unknown>>;
      expect(cancelledOrders.some((order) => order.id === orderId)).toBe(true);

      await page.goto("/billing/payments");
      await expect(page.getByRole("heading", { name: "Payments" })).toBeVisible();
      await expect(page.locator("tbody tr", { hasText: orderNumber! })).toHaveCount(0);

      const secondConfirmBody = await apiRequest(
        houseApi,
        "POST",
        "/house/checkout/confirm",
        {
          plan_id: planId,
          billing_cycle: "monthly",
        },
      );
      const secondOrder = secondConfirmBody.order as {
        id: number;
        order_number: string;
        status: string;
      };
      expect(secondOrder.status).toBe("pending_payment");
      expect(secondOrder.id).not.toBe(orderId);
      expect(secondOrder.order_number).not.toBe(orderNumber);

      await apiRequest(houseApi, "POST", `/house/orders/${secondOrder.id}/cancel`);
    } finally {
      if (planId !== null) {
        await apiRequest(superApi, "DELETE", `/admin/plans/${planId}`).catch(() => {});
      }

      await houseApi.dispose();
      await superApi.dispose();
    }
  });
});
