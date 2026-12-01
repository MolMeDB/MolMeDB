import { test, expect, Page } from "@playwright/test";

// The menu of a phone is a bar at the bottom of the screen; a desktop keeps
// the menu at the top.
const phone = { width: 390, height: 844 };
const desktop = { width: 1280, height: 800 };

async function signIn(page: Page) {
  await page.goto("/login");
  await page.locator('input[name="email"]').fill("user@example.test");
  await page.locator('input[name="password"]').fill("correct-password");
  await page
    .getByRole("main")
    .getByRole("button", { name: "Login", exact: true })
    .click();
  await expect(page).toHaveURL(/\/lab$/);
}

function bottomBar(page: Page) {
  return page.getByRole("navigation", { name: "Main menu" });
}

/**
 * How many fades the browser ran while a tab of the bar opened its dialog.
 * framer-motion ends such a fade one frame before it sets the final
 * opacity, so the page flashes; the fades must run frame by frame instead
 * (or as CSS transitions, which end cleanly).
 */
async function browserFadesWhileOpening(
  page: Page,
  tab: string,
): Promise<number> {
  await expect(bottomBar(page)).toBeVisible();

  return page.evaluate(async (tab) => {
    const button = [
      ...document.querySelectorAll("[data-mobile-bottom-nav] button"),
    ].find((candidate) => candidate.textContent?.includes(tab)) as HTMLElement;
    const fades = new Set<Animation>();

    button.click();
    for (let frame = 0; frame < 30; frame++) {
      await new Promise((resolve) => requestAnimationFrame(resolve));
      for (const animation of document.getAnimations()) {
        const isBrowserFade =
          animation.constructor === Animation &&
          (animation.effect as KeyframeEffect)
            .getKeyframes()
            .some((keyframe) => "opacity" in keyframe);
        if (isBrowserFade) {
          fades.add(animation);
        }
      }
    }

    return fades.size;
  }, tab);
}

test.describe("the menu on a phone", () => {
  test.use({ viewport: phone });

  test("is a bar at the bottom of the screen", async ({ page }) => {
    await page.goto("/stats");

    const bar = bottomBar(page);
    await expect(bar).toBeVisible();
    const box = (await bar.boundingBox())!;
    expect(box.y + box.height).toBeLessThanOrEqual(phone.height);
    expect(box.y + box.height).toBeGreaterThan(phone.height - 40);

    await expect(bar.getByRole("link", { name: "Stats" })).toHaveAttribute(
      "aria-current",
      "page",
    );
    await expect(bar.getByRole("link", { name: "Lab" })).not.toHaveAttribute(
      "aria-current",
    );
  });

  test("leads to the pages to browse from a sheet", async ({ page }) => {
    await page.goto("/stats");

    await bottomBar(page).getByRole("button", { name: "Browse" }).click();
    await page
      .getByRole("dialog")
      .getByRole("link", { name: "Proteins" })
      .click();

    await expect(page).toHaveURL(/\/browse\/proteins$/);
    await expect(page.getByRole("dialog")).toBeHidden();
  });

  test("opens the search", async ({ page }) => {
    await page.goto("/stats");

    await bottomBar(page).getByRole("button", { name: "Search" }).click();

    await expect(
      page.getByRole("dialog").getByPlaceholder(/Name, identifier/),
    ).toBeVisible();
  });

  test("opens a sheet without a flash", async ({ page }) => {
    await page.goto("/stats");

    expect(await browserFadesWhileOpening(page, "More")).toBe(0);
    await expect(page.getByRole("dialog")).toBeVisible();
  });

  test("closes a sheet when the dimmed page is tapped", async ({ page }) => {
    await page.goto("/stats");

    await bottomBar(page).getByRole("button", { name: "Browse" }).click();
    await expect(page.getByRole("dialog")).toBeVisible();

    await page.mouse.click(phone.width / 2, 100);

    await expect(page.getByRole("dialog")).toBeHidden();
    await expect(page).toHaveURL(/\/stats$/);
  });

  test("offers the login to a visitor", async ({ page }) => {
    await page.goto("/stats");

    await bottomBar(page).getByRole("button", { name: "More" }).click();
    const sheet = page.getByRole("dialog");

    await expect(
      sheet.getByRole("link", { name: "Documentation" }),
    ).toBeVisible();
    await expect(sheet.getByRole("link", { name: "Login" })).toBeVisible();
    await expect(sheet.getByRole("link", { name: "Log out" })).toHaveCount(0);
  });

  test("tells a signed-in user of unread notifications", async ({ page }) => {
    await signIn(page);

    // The mock backend reports one unread notification.
    const more = bottomBar(page).getByRole("button", { name: /More/ });
    // The name first, then the count.
    await expect(more).toHaveAccessibleName(/^More\W+1 unread$/);

    // The count is asked for again as the sheet opens: the menu outlives
    // the pages where notifications are read.
    const reload = page.waitForRequest(
      (request) => new URL(request.url()).pathname === "/api/notifications",
    );
    await more.click();
    await reload;
    const sheet = page.getByRole("dialog");

    await expect(
      sheet.getByRole("link", { name: /Notifications.*1 unread/ }),
    ).toHaveAttribute("href", "/account/notifications");
    await expect(
      sheet.getByRole("link", { name: "Account settings" }),
    ).toBeVisible();
    await expect(sheet.getByRole("link", { name: "Log out" })).toBeVisible();
  });

  test("covers neither the end of the page nor the floating buttons", async ({
    page,
  }) => {
    await page.goto("/stats");
    await expect(bottomBar(page)).toBeVisible();
    await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));

    const bar = (await bottomBar(page).boundingBox())!;
    const footerContent = (await page
      .locator("footer > div")
      .last()
      .boundingBox())!;
    const dock = (await page
      .getByRole("button", { name: "Drag to move" })
      .boundingBox())!;

    expect(footerContent.y + footerContent.height).toBeLessThanOrEqual(bar.y);
    expect(dock.y + dock.height).toBeLessThanOrEqual(bar.y);
  });
});

test.describe("the search on a phone", () => {
  test.use({ viewport: phone });

  function searchScreen(page: Page) {
    return page.locator("[data-search-engine]");
  }

  test("is a screen of its own under the bar", async ({ page }) => {
    await page.goto("/stats");
    const search = bottomBar(page).getByRole("button", { name: "Search" });

    await search.click();

    await expect(searchScreen(page)).toBeVisible();
    await expect(page.getByLabel("Search query")).toBeFocused();
    await expect(search).toHaveAttribute("aria-expanded", "true");
    // The screen fills the phone, the bar stays on top of it and in reach.
    const screen = (await searchScreen(page).boundingBox())!;
    expect(screen.width).toBe(phone.width);
    expect(screen.height).toBe(phone.height);
    const bar = (await bottomBar(page).boundingBox())!;
    const topmost = await page.evaluate(
      ([x, y]) =>
        document.elementFromPoint(x, y)?.closest("[data-mobile-bottom-nav]") !==
        null,
      [bar.x + bar.width / 2, bar.y + bar.height / 2],
    );
    expect(topmost).toBe(true);

    // The tab closes it again.
    await search.click();
    await expect(searchScreen(page)).toBeHidden();
    await expect(search).toHaveAttribute("aria-expanded", "false");
  });

  test("opens without a flash", async ({ page }) => {
    await page.goto("/stats");

    expect(await browserFadesWhileOpening(page, "Search")).toBe(0);
    await expect(searchScreen(page)).toBeVisible();
  });

  test("gives way to another tab", async ({ page }) => {
    await page.goto("/stats");
    await bottomBar(page).getByRole("button", { name: "Search" }).click();
    await expect(searchScreen(page)).toBeVisible();

    await bottomBar(page).getByRole("link", { name: "Lab" }).click();

    await expect(page).toHaveURL(/\/lab$/);
    await expect(searchScreen(page)).toBeHidden();
  });

  test("keeps the last result clear of the bar", async ({ page }) => {
    await page.goto("/stats");
    await bottomBar(page).getByRole("button", { name: "Search" }).click();

    await searchScreen(page)
      .getByRole("group", { name: "Search in" })
      .getByRole("button", { name: "Membranes" })
      .click();
    await page.getByLabel("Search query").fill("lipid");
    await page.keyboard.press("Enter");

    const result = searchScreen(page).getByText("Sample title").last();
    await expect(result).toBeVisible();
    await result.scrollIntoViewIfNeeded();
    await searchScreen(page)
      .locator(".overflow-y-auto")
      .first()
      .evaluate((body) => body.scrollTo(0, body.scrollHeight));

    const last = (await result.boundingBox())!;
    const bar = (await bottomBar(page).boundingBox())!;
    expect(last.y + last.height).toBeLessThanOrEqual(bar.y);
  });
});

test.describe("the search on a desktop", () => {
  test.use({ viewport: desktop });

  test("opens from the keyboard and again from the menu", async ({ page }) => {
    await page.goto("/stats");
    await expect(page.getByRole("button", { name: "Search" })).toBeVisible();
    const search = page.locator("[data-search-engine]");

    await page.keyboard.press("Control+k");
    await expect(search).toBeVisible();
    await page.keyboard.press("Escape");
    await expect(search).toBeHidden();

    await page.getByRole("button", { name: "Search" }).click();
    await expect(search).toBeVisible();
  });

  test("stays a dialog with its description", async ({ page }) => {
    await page.goto("/stats");

    await page.getByRole("button", { name: "Search" }).click();

    await expect(page.getByText("Find records across MolMeDB.")).toBeVisible();
    const dialog = (await page.locator("[data-search-engine]").boundingBox())!;
    expect(dialog.width).toBeLessThan(desktop.width);
  });
});

test.describe("the floating buttons on a phone", () => {
  test.use({ viewport: phone });

  test("open the feedback form across the screen", async ({ page }) => {
    await page.goto("/stats");

    await page.getByRole("button", { name: "Send feedback" }).click();
    const form = page.getByText("Enter your email address.");
    await expect(form).toBeVisible();

    const panel = (await page
      .getByRole("button", { name: "Close feedback form" })
      .locator("xpath=ancestor::div[@aria-hidden][1]")
      .boundingBox())!;
    expect(panel.x).toBeGreaterThanOrEqual(0);
    expect(panel.x + panel.width).toBeLessThanOrEqual(phone.width);
    expect(panel.y).toBeGreaterThanOrEqual(0);

    // Nothing of the dock, open or closed, widens the page.
    expect(
      await page.evaluate(() => document.documentElement.scrollWidth),
    ).toBeLessThanOrEqual(phone.width);
  });
});

test.describe("the floating buttons on a phone held sideways", () => {
  test.use({ viewport: { width: 844, height: 390 } });

  test("keep the feedback form on the screen", async ({ page }) => {
    await page.goto("/stats");

    await page.getByRole("button", { name: "Send feedback" }).click();
    await expect(page.getByText("Enter your email address.")).toBeVisible();

    const close = (await page
      .getByRole("button", { name: "Close feedback form" })
      .boundingBox())!;
    expect(close.y).toBeGreaterThanOrEqual(0);
    const panel = (await page
      .getByRole("button", { name: "Close feedback form" })
      .locator("xpath=ancestor::div[@aria-hidden][1]")
      .boundingBox())!;
    expect(panel.y).toBeGreaterThanOrEqual(0);
    expect(panel.x + panel.width).toBeLessThanOrEqual(844);
  });
});

test.describe("the menu on a desktop", () => {
  test.use({ viewport: desktop });

  test("stays at the top without the bottom bar", async ({ page }) => {
    await page.goto("/stats");

    await expect(page.getByRole("button", { name: "Search" })).toBeVisible();
    await expect(bottomBar(page)).toBeHidden();
  });
});

test.describe("the footer on a mid-sized screen", () => {
  test.use({ viewport: { width: 625, height: 900 } });

  test("keeps the university logo modest", async ({ page }) => {
    await page.goto("/stats");

    const logo = (await page
      .locator("footer")
      .getByRole("img", { name: "Palacky University Olomouc" })
      .boundingBox())!;
    expect(logo.width).toBeLessThanOrEqual(300);
  });
});

test.describe("the footer on a small desktop", () => {
  test.use({ viewport: { width: 1100, height: 900 } });

  test("keeps the university logo beside the address as before", async ({
    page,
  }) => {
    await page.goto("/stats");

    const logo = (await page
      .locator("footer")
      .getByRole("img", { name: "Palacky University Olomouc" })
      .boundingBox())!;
    expect(logo.width).toBeGreaterThan(400);
  });
});

test.describe("the charts of the statistics", () => {
  for (const viewport of [
    { width: 390, height: 844 },
    { width: 800, height: 900 },
  ]) {
    test(`fill the width of the page at ${viewport.width}px`, async ({
      page,
    }) => {
      await page.setViewportSize(viewport);
      await page.goto("/stats");

      for (const chart of ["#interactionLineRoot", "#chartdiv"]) {
        const box = page.locator(chart);
        // Drawn into the box, whatever its width.
        await expect(box.locator("canvas").first()).toBeVisible();
        const width = (await box.boundingBox())!.width;
        expect(width).toBeGreaterThanOrEqual(
          Math.min(viewport.width - 2 * 32 - 1, 600),
        );
        expect(width).toBeLessThanOrEqual(viewport.width);
      }
    });
  }

  test("keep their size on a wide desktop", async ({ page }) => {
    await page.setViewportSize({ width: 1400, height: 900 });
    await page.goto("/stats");

    expect(
      (await page.locator("#interactionLineRoot").boundingBox())!.width,
    ).toBe(700);
    expect((await page.locator("#chartdiv").boundingBox())!.width).toBe(600);
  });
});
