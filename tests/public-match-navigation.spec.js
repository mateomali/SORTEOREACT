const { test, expect } = require('@playwright/test');
const base = process.env.BASE_URL || 'http://127.0.0.1:8000';

for (const width of [320, 390, 1440]) {
  test('Public match navigation at ' + width + 'px', async ({ page }) => {
    await page.setViewportSize({ width, height: 850 });
    await page.goto(base + '/propuestas_equipos.php', { waitUntil: 'domcontentloaded' });
    const rules = page.locator('.proposal-rules');
    await rules.locator('summary').click();
    await expect(rules.locator('p').first()).toBeVisible();
    await page.locator('.proposal-page > a[href="votacion_formaciones.php"]').click();
    await expect(page.locator('.community-status h1')).toBeVisible();
    await expect(page.locator('.community-dates > .card').first()).toBeVisible();
    if (await page.locator('.community-empty').count()) {
      await page.locator('.community-empty a').click();
      await expect(page.locator('.proposal-page h1')).toBeVisible();
    }
    expect(await page.evaluate(() => document.body.scrollWidth)).toBeLessThanOrEqual(width);
  });
}
