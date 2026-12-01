import { test, expect, Page } from "@playwright/test";
import jwt from "jsonwebtoken";

// When the backend cannot be reached, a page says so (with the menu and the
// footer of the site around it) instead of staying blank. These tests run
// against the second server of playwright.config.ts, whose backend port has
// nothing listening on it, so every request to the backend is refused.
const UNREACHABLE_URL = "http://127.0.0.1:3101";
const MESSAGE = "The database is not reachable right now";

async function collectPageErrors(page: Page): Promise<string[]> {
  const pageErrors: string[] = [];
  page.on("pageerror", (error) => pageErrors.push(error.message));

  // The captcha is a third-party script; the tests stay off the network.
  await page.route(/challenges\.cloudflare\.com/, (route) => route.abort());

  return pageErrors;
}

async function expectMessageInSite(page: Page): Promise<void> {
  const message = page.getByTestId("backend-unavailable").first();

  await expect(message).toBeVisible();
  await expect(message.getByRole("heading", { name: MESSAGE })).toBeVisible();
  await expect(message.getByRole("button", { name: "Try again" })).toBeVisible();
  await expect(page.getByRole("navigation").first()).toBeVisible();
  await expect(page.locator("footer")).toContainText(
    "Palacky University Olomouc",
  );
}

/** The cookie of a signed-in user, as the login sets it. */
function signedInUserCookie() {
  return {
    name: "molmedb_fe_session_user",
    value: jwt.sign(
      {
        id: 1,
        name: "E2E Test User",
        email: "e2e@example.test",
        session: { remember: false, lifetime: 7200 },
      },
      "e2e-test-secret-not-for-production",
      { expiresIn: 7200 },
    ),
    url: UNREACHABLE_URL,
  };
}

test.describe("with the backend unreachable", () => {
  test.use({ baseURL: UNREACHABLE_URL });

  // Pages whose content comes from the backend while they are rendered on
  // the server, and pages that load it in the browser.
  const pages = [
    "/browse/membranes",
    "/browse/membranes?id=1",
    "/browse/methods",
    "/browse/proteins",
    "/browse/datasets",
    "/stats",
    "/docs",
    "/mol/MM00001",
    "/membrane/1",
    "/method/1",
    "/protein/1",
    "/publication/1",
    "/lab/running-predictions/1?token=e2e",
    // Outside the layout of the site: its own error.tsx draws the menu.
    "/verify-email/1/e2e-hash",
  ];

  for (const path of pages) {
    test(`${path} says the database is not reachable`, async ({ page }) => {
      const pageErrors = await collectPageErrors(page);

      await page.goto(path);
      await expectMessageInSite(page);

      expect(pageErrors).toEqual([]);
    });
  }

  test("the notifications of a signed-in user say so too", async ({
    page,
    context,
  }) => {
    await context.addCookies([signedInUserCookie()]);
    const pageErrors = await collectPageErrors(page);

    await page.goto("/account/notifications");
    await expect(page.getByRole("heading", { name: MESSAGE })).toBeVisible();

    await page.goto("/account/notifications/1");
    await expect(page.getByRole("heading", { name: MESSAGE })).toBeVisible();
    await expect(page.getByRole("link", { name: /all notifications/i })).toBeVisible();

    await page.goto("/account/settings");
    await expect(page.getByRole("heading", { name: "Account settings" })).toBeVisible();
    await expect(page.getByRole("heading", { name: MESSAGE })).toBeVisible();

    await page.goto("/lab/upload");
    await expect(page.getByRole("heading", { name: MESSAGE })).toBeVisible();
    await expect(page.getByText("No uploads found")).toHaveCount(0);

    expect(pageErrors).toEqual([]);
  });

  test("trying again keeps the message while the backend is down", async ({
    page,
  }) => {
    const pageErrors = await collectPageErrors(page);

    await page.goto("/browse/membranes");
    await expectMessageInSite(page);

    // The page is asked of the server again, and fails again.
    const retried = page.waitForRequest(
      (request) => new URL(request.url()).pathname === "/browse/membranes",
    );
    await page.getByRole("button", { name: "Try again" }).click();
    await retried;
    await expectMessageInSite(page);
    // A new message, not one still waiting.
    await expect(
      page.getByRole("button", { name: "Try again" }),
    ).not.toHaveAttribute("data-loading");

    expect(pageErrors).toEqual([]);
  });

  test("a table keeps its search next to the message", async ({ page }) => {
    const pageErrors = await collectPageErrors(page);

    await page.goto("/browse/datasets");
    await expectMessageInSite(page);
    await expect(page.getByPlaceholder("Search...")).toBeVisible();

    expect(pageErrors).toEqual([]);
  });

  test("pages that do not need the backend still show their content", async ({
    page,
  }) => {
    const pageErrors = await collectPageErrors(page);

    for (const [path, heading] of [
      ["/", "MolMeDB is an open chemical database"],
      ["/login", "Welcome back"],
      ["/lab", "Laboratory"],
    ]) {
      await page.goto(path);
      await expect(
        page.getByRole("heading", { name: heading }).first(),
      ).toBeVisible();
      await expect(page.getByText(MESSAGE)).toHaveCount(0);
    }

    expect(pageErrors).toEqual([]);
  });
});

test.describe("with the backend failing", () => {
  test("a 5xx answer says the database is not reachable, not that the compound is missing", async ({
    page,
  }) => {
    const pageErrors = await collectPageErrors(page);

    await page.goto("/mol/failing");
    await expectMessageInSite(page);
    await expect(page.getByText("Cannot find compound")).toHaveCount(0);

    expect(pageErrors).toEqual([]);
  });
});

test.describe("with the backend unreachable on a phone", () => {
  test.use({ baseURL: UNREACHABLE_URL, viewport: { width: 390, height: 844 } });

  // Inside the layout of the site, and outside it (its own error.tsx).
  for (const path of ["/browse/membranes", "/verify-email/1/e2e-hash"]) {
    test(`${path} keeps the bottom bar clear of the message`, async ({
      page,
    }) => {
      const pageErrors = await collectPageErrors(page);

      await page.goto(path);
      await expectMessageInSite(page);

      const bar = page.getByRole("navigation", { name: "Main menu" });
      await expect(bar).toBeVisible();
      const barBox = (await bar.boundingBox())!;
      const retry = (await page
        .getByRole("button", { name: "Try again" })
        .boundingBox())!;
      expect(retry.y + retry.height).toBeLessThanOrEqual(barBox.y);

      // The bar still leads on while the backend is down.
      await bar.getByRole("button", { name: "More" }).click();
      await expect(
        page.getByRole("dialog").getByRole("link", { name: "Documentation" }),
      ).toBeVisible();

      expect(pageErrors).toEqual([]);
    });
  }
});
