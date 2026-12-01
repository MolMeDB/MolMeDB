import { test, expect, Page } from "@playwright/test";

// The charts of the statistics fill the width of the page on a phone or a
// tablet (amCharts draws into whatever box it gets) and keep their size on
// a desktop.
const LINE_CHART = "#interactionLineRoot";
const BAR_CHART = "#chartdiv";

async function chartWidth(page: Page, chart: string): Promise<number> {
  const box = page.locator(chart);
  // Drawn into the box, as wide as the box.
  await expect(box.locator("canvas").first()).toBeVisible();
  await expect
    .poll(() =>
      box.evaluate(
        (element) =>
          Math.round(
            element.querySelector("canvas")!.getBoundingClientRect().width,
          ) === Math.round(element.getBoundingClientRect().width),
      ),
    )
    .toBe(true);

  return Math.round((await box.boundingBox())!.width);
}

async function pageWidth(page: Page): Promise<number> {
  return page.evaluate(() => document.documentElement.scrollWidth);
}

test("on a phone the charts fill the width between the margins", async ({
  page,
}) => {
  await page.setViewportSize({ width: 360, height: 800 });
  await page.goto("/stats");

  // 2rem margins on either side.
  expect(await chartWidth(page, LINE_CHART)).toBe(360 - 64);
  expect(await chartWidth(page, BAR_CHART)).toBe(360 - 64);
  expect(await pageWidth(page)).toBeLessThanOrEqual(360);
});

test("turned sideways, a phone redraws the charts wider", async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto("/stats");
  expect(await chartWidth(page, LINE_CHART)).toBe(390 - 64);

  await page.setViewportSize({ width: 844, height: 390 });

  // 4rem margins from sm up.
  await expect.poll(() => chartWidth(page, LINE_CHART)).toBe(844 - 128);
  expect(await pageWidth(page)).toBeLessThanOrEqual(844);
});

test("on a tablet the line chart fills the width", async ({ page }) => {
  await page.setViewportSize({ width: 800, height: 900 });
  await page.goto("/stats");

  expect(await chartWidth(page, LINE_CHART)).toBe(800 - 128);
  // The bars stay at most 600px wide.
  expect(await chartWidth(page, BAR_CHART)).toBe(600);
  expect(await pageWidth(page)).toBeLessThanOrEqual(800);
});

for (const width of [1280, 1440]) {
  test(`on a desktop ${width}px wide the charts keep their size inside the page`, async ({
    page,
  }) => {
    await page.setViewportSize({ width, height: 900 });
    await page.goto("/stats");

    expect(await chartWidth(page, LINE_CHART)).toBe(700);
    expect(await chartWidth(page, BAR_CHART)).toBe(600);
    expect(await pageWidth(page)).toBeLessThanOrEqual(width);
  });
}
