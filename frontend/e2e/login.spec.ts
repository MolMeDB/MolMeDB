import { test, expect, Page } from "@playwright/test";

// HeroUI/react-aria's <Input> renders a second, name-less input alongside
// the real one for native autofill support — both match getByLabel(), so
// select by the actual form field name instead to avoid ambiguity.
async function fillLoginForm(page: Page, email: string, password: string) {
  await page.locator('input[name="email"]').fill(email);
  await page.locator('input[name="password"]').fill(password);
  await page
    .getByRole("main")
    .getByRole("button", { name: "Login", exact: true })
    .click();
}

test.describe("login", () => {
  test("redirects to the default page after a successful login", async ({
    page,
  }) => {
    await page.goto("/login");
    await fillLoginForm(page, "user@example.test", "correct-password");

    await expect(page).toHaveURL(/\/lab$/);
  });

  // Regression test for the open-redirect fix in
  // frontend/utils/safeRedirect.ts: a crafted `?redirect=` pointing at an
  // external site must never be followed after a real login.
  test("never redirects off-site even when ?redirect= points at an external URL", async ({
    page,
  }) => {
    await page.goto("/login?redirect=https://evil.example.test/phish");
    await fillLoginForm(page, "user@example.test", "correct-password");

    await expect(page).toHaveURL(/^http:\/\/127\.0\.0\.1:\d+\/lab$/);
    await expect(page).not.toHaveURL(/evil\.example\.test/);
  });

  test("also ignores a protocol-relative //evil.example redirect", async ({
    page,
  }) => {
    await page.goto("/login?redirect=%2F%2Fevil.example.test%2Fphish");
    await fillLoginForm(page, "user@example.test", "correct-password");

    await expect(page).toHaveURL(/^http:\/\/127\.0\.0\.1:\d+\/lab$/);
    await expect(page).not.toHaveURL(/evil\.example\.test/);
  });
});

for (const viewport of [
  { name: "phone", width: 390, height: 844 },
  { name: "desktop", width: 1280, height: 800 },
]) {
  test.describe(`the login form on a ${viewport.name}`, () => {
    test.use({ viewport: { width: viewport.width, height: viewport.height } });

    test("keeps the way home inside its card", async ({ page }) => {
      await page.goto("/login");

      const card = (await page
        .getByRole("main")
        .locator("> div")
        .boundingBox())!;
      const home = (await page
        .getByRole("link", { name: "← Home" })
        .boundingBox())!;

      expect(home.y).toBeGreaterThanOrEqual(card.y + 8);
      expect(home.x).toBeGreaterThanOrEqual(card.x + 8);
      expect(card.x).toBeGreaterThanOrEqual(0);
      expect(card.x + card.width).toBeLessThanOrEqual(viewport.width);
    });
  });
}

test.describe("the logo of the sign-in pages", () => {
  // It filled two thirds of a mid-sized screen (346px at 767px).
  for (const path of [
    "/login",
    "/register",
    "/reset-password",
    "/password-reset/e2e?email=user@example.test",
  ]) {
    for (const width of [360, 640, 767, 1280]) {
      for (const colorScheme of ["light", "dark"] as const) {
        test(`stays modest on ${path} at ${width}px in ${colorScheme}`, async ({
          page,
        }) => {
          await page.emulateMedia({ colorScheme });
          await page.setViewportSize({ width, height: 900 });
          await page.goto(path);

          const logo = (await page
            .getByRole("main")
            .getByRole("img", { name: "MolMeDB" })
            .and(page.locator(":visible"))
            .boundingBox())!;
          const form = (await page
            .getByRole("main")
            .locator("form")
            .boundingBox())!;

          // Small, but the card and its form keep their width: the card no
          // longer takes its width from the logo.
          if (width < 768) {
            expect(logo.width).toBeLessThanOrEqual(208);
          } else {
            expect(logo.width).toBeLessThanOrEqual(175);
          }
          expect(form.width).toBeGreaterThanOrEqual(
            Math.min(width - 2 * 32 - 2 * 40, 380),
          );
          if (width >= 1024) {
            const card = (await page
              .getByRole("main")
              .locator("> div")
              .boundingBox())!;
            expect(Math.round(card.width)).toBe(552);
            expect(Math.round(logo.width)).toBe(173);
          }
        });
      }
    }
  }
});
