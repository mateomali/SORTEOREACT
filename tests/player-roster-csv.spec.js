const { test, expect } = require('@playwright/test');
const { execFileSync } = require('node:child_process');
const { readFile } = require('node:fs/promises');

const base = process.env.BASE_URL || 'http://127.0.0.1:8000';
const fixture = (action, id) => execFileSync('php', ['tests/live-matches-fixture.php', action, ...(id ? [String(id)] : [])], { encoding: 'utf8' }).trim();

async function download(page, format) {
  const [file] = await Promise.all([
    page.waitForEvent('download'),
    page.locator(`button[name="exportar"][value="${format}"]`).click(),
  ]);
  return readFile(await file.path());
}

async function preview(page, csv) {
  await page.locator('input[name=roster]').setInputFiles({ name: 'jugadores.csv', mimeType: 'text/csv', buffer: Buffer.from(csv) });
  await page.getByRole('button', { name: 'Revisar cambios' }).click();
}

test('admin can round-trip all four formats and sees each invalid field before applying', async ({ page }) => {
  await page.goto(`${base}/login.php?next=jugadores2.php`);
  await page.getByRole('button', { name: 'Administrador', exact: true }).click();
  await page.locator('#adminPassword').fill(process.env.GOODFELLAS_ADMIN_PASSWORD || 'Goodfellas2026');
  await page.getByRole('button', { name: 'Entrar como admin', exact: true }).click();
  await page.getByRole('link', { name: 'Exportar CSV', exact: true }).click();
  for (const format of ['1', 'rendimiento', 'completo', 'personalizado']) {
    if (format === 'completo') await page.locator('select[name=alcance]').selectOption('todos');
    if (format === 'personalizado') await page.locator('input[value=regularity]').check();
    const csv = await download(page, format);
    expect(csv.toString('utf8').split('\n')[0]).not.toMatch(/Foto|Encuadre|Zoom/);
    await page.goto(`${base}/jugadores_csv.php`);
    await preview(page, csv);
    await expect(page.getByText('El CSV coincide con los datos actuales.')).toBeVisible();
    await page.goto(`${base}/jugadores_csv.php?modo=exportar`);
  }
  await page.goto(`${base}/jugadores_csv.php`);
  await preview(page, 'Jugador;Tecnica;Zoom de foto\nEjemplo;103;34\nOtro ejemplo;texto;120\n');
  const errors = page.getByRole('alert');
  await expect(errors).toContainText('3 errores en el CSV');
  await expect(errors).toContainText('Fila 2 · Tecnica');
  await expect(errors).toContainText('Fila 2 · Zoom de foto');
  await expect(errors).toContainText('Fila 3 · Tecnica');
  await expect(page.getByRole('button', { name: 'Aplicar cambios' })).toHaveCount(0);
});

test('CSV controls and endpoints are available to directivos and blocked for players', async ({ browser }) => {
  const { id, players } = JSON.parse(fixture('create'));
  const director = await browser.newContext();
  const player = await browser.newContext();
  try {
    await director.addCookies([{ ...JSON.parse(fixture('director-session', id)), url: base }]);
    await player.addCookies([{ ...JSON.parse(fixture('player-session', id)), url: base }]);
    const directorPage = await director.newPage();
    await directorPage.goto(`${base}/jugadores2.php`);
    await expect(directorPage.getByRole('link', { name: 'Exportar CSV', exact: true })).toBeVisible();
    await directorPage.getByRole('link', { name: 'Exportar CSV', exact: true }).click();
    const csv = await download(directorPage, 'completo');
    await directorPage.goto(`${base}/jugadores_csv.php`);
    await preview(directorPage, csv);
    await expect(directorPage.getByText('El CSV coincide con los datos actuales.')).toBeVisible();
    await preview(directorPage, `Jugador;Media 1;Tecnica;Zoom de foto\n${players[0].name};81;79;118\n`);
    await expect(directorPage.getByRole('heading', { name: 'Vista previa' })).toBeVisible();
    await directorPage.locator('input[name=confirm]').check();
    await directorPage.getByRole('button', { name: 'Aplicar cambios' }).click();
    await expect(directorPage).toHaveURL(/jugadores2\.php$/);
    const saved = JSON.parse(fixture('inspect', id)).players.find(row => row.id === players[0].id);
    expect(JSON.parse(saved.position_gen)[players[0].positions]).toBe(81);
    expect(Number(saved.photo_zoom)).toBe(118);

    const playerPage = await player.newPage();
    await playerPage.goto(`${base}/jugadores2.php`);
    await expect(playerPage.getByRole('link', { name: 'Importar CSV', exact: true })).toHaveCount(0);
    for (const path of ['jugadores_csv.php?exportar=1', 'jugadores_csv.php']) {
      const response = await player.request.get(`${base}/${path}`, { maxRedirects: 0 });
      expect(response.status()).toBe(302);
      expect(response.headers().location).toMatch(/^login\.php/);
    }
    const denied = await player.request.post(`${base}/jugadores_csv.php`, { maxRedirects: 0, form: { action: 'apply', confirm: '1' } });
    expect(denied.status()).toBe(302);
  } finally {
    await player.close();
    await director.close();
    fixture('delete', id);
  }
});
