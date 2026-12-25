const { test, expect } = require('@playwright/test');
const { readFileSync } = require('node:fs');

const base = process.env.BASE_URL || 'http://127.0.0.1:8000';
const policy = readFileSync('assets/player-rating-policy.json', 'utf8');
const screenshots = '.tmp/sorteo-redisenio';

async function openWorkspace(page, numTeams) {
  const roles = ['ARQ', 'DEF', 'DEF', 'MED', 'DEL'];
  const players = Array.from({ length: numTeams * roles.length }, (_, index) => ({
    id: index + 1,
    name: index === 0 ? 'Álvaro Arquero' : `Jugador de prueba ${index + 1}`,
    positions: roles[index % roles.length],
    skill: 4,
    availability_percent: index === 1 ? 88 : 100,
  }));
  const payload = {
    players, numTeams, matchId: 987654, allowRedraw: true, redrawLimit: 6,
    savedGoalkeeperIds: players.filter(player => player.positions === 'ARQ').map(player => String(player.id)),
    match: { title: 'Fecha de prueba', matchDate: '27/12/2026' },
    links: { finish: 'finalizar_partido.php?match_id=987654' },
  };
  await page.route('**/__draw_workspace', route => route.fulfill({
    contentType: 'text/html; charset=utf-8',
    body: `<!doctype html><html lang="es"><head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/assets/tailwind.css"><link rel="stylesheet" href="/assets/pitch-cards.css"></head><body class="page-sorteo-legacy sorteo-page"><main class="content"><script src="/assets/player-rating.js"></script><script type="application/json" data-player-rating-policy>${policy}</script><div data-react-root data-react-island="sorteo_legacy_page" data-payload='${JSON.stringify(payload)}'></div></main><script type="module" src="/assets/react/react-app.js"></script></body></html>`,
  }));
  await page.goto(`${base}/__draw_workspace`);
  await expect(page.locator('#generateTeamsButton')).toBeEnabled();
}

test('roster search, fitness control and setup remain usable on mobile', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await openWorkspace(page, 2);
  await page.getByRole('button', { name: 'Contraer preparación', exact: true }).click();
  await expect(page.locator('#gf-preparation-content')).toBeHidden();
  await page.getByRole('button', { name: 'Mostrar preparación', exact: true }).click();
  await page.getByRole('button', { name: 'Ver 10 jugadores seleccionados' }).click();
  const roster = page.getByRole('dialog', { name: 'Jugadores de la fecha' });
  expect(await roster.evaluate(node => Math.round(node.getBoundingClientRect().width))).toBe(390);
  await expect(roster.getByRole('checkbox')).toHaveCount(0);
  await roster.getByRole('searchbox', { name: 'Buscar jugador' }).fill('alvaro');
  await expect(roster.locator('.gf-roster-row')).toHaveCount(1);
  await expect(roster.getByRole('slider')).toBeHidden();
  await page.route('**/guardar_estado_jugadores.php', route => route.fulfill({ json: { ok: true } }));
  await roster.locator('.gf-roster-health summary').click();
  const slider = roster.getByRole('slider');
  await expect(slider).toBeVisible();
  const persisted = page.waitForRequest(request => request.url().endsWith('/guardar_estado_jugadores.php') && request.postDataJSON().players[0].availability_percent === 99);
  await slider.press('ArrowLeft');
  await persisted;
  await expect(roster.locator('.gf-roster-health summary')).toHaveText('99%');
  await roster.getByRole('searchbox').clear();
  await roster.getByRole('combobox', { name: 'Filtrar jugadores' }).selectOption('reduced');
  await expect(roster.locator('.gf-roster-row')).toHaveCount(2);
  await roster.screenshot({ path: `${screenshots}/despues-estado-fisico.png` });
  await page.keyboard.press('Escape');

  await page.getByRole('button', { name: 'Editar', exact: true }).click();
  await page.locator('.gf-goalkeeper-preparation').screenshot({ path: `${screenshots}/despues-arqueros.png` });
  await page.getByRole('button', { name: 'Cerrar', exact: true }).click();
  await page.getByRole('button', { name: 'Nueva restricción' }).click();
  await page.getByRole('dialog', { name: 'Jugadores que no pueden compartir equipo' }).screenshot({ path: `${screenshots}/despues-restricciones.png` });
  await page.keyboard.press('Escape');
  await page.getByRole('combobox', { name: 'Equipo 1' }).selectOption('CAMISADO');
  await page.getByRole('combobox', { name: 'Equipo 2' }).selectOption('DESCAMISADO');
  await expect(page.locator('.gf-shirt-warning')).toBeVisible();
  await page.locator('.gf-draw-shirts').screenshot({ path: `${screenshots}/despues-camisetas.png` });
  await page.getByRole('combobox', { name: 'Modalidad de sorteo' }).selectOption('pots');
  await page.locator('#configuracion-sorteo').screenshot({ path: `${screenshots}/despues-configuracion-expandida.png` });
  await page.getByText('Acciones', { exact: true }).click();
  await expect(page.getByRole('button', { name: 'Finalizar fecha' })).toBeVisible();
  page.once('dialog', dialog => dialog.dismiss());
  await page.getByRole('button', { name: 'Finalizar fecha' }).click();
  await expect(page).toHaveURL(/__draw_workspace$/);
});

for (const numTeams of [2, 3, 4]) {
  test(`generates ${numTeams} teams and keeps results usable and exportable`, async ({ page }) => {
    test.setTimeout(150000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.setViewportSize({ width: 390, height: 844 });
    await openWorkspace(page, numTeams);
    await page.getByRole('button', { name: 'Generar equipos desde barra inferior' }).click();
    await expect(page.locator('.team-formation')).toHaveCount(numTeams, { timeout: 120000 });
    await expect(page.locator('#configuracion-sorteo')).toBeHidden();
    await page.getByRole('button', { name: 'Editar preparación y configuración' }).click();
    await expect(page.locator('#configuracion-sorteo')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Contraer preparación y configuración', exact: true })).toHaveCount(0);
    const courts = page.getByRole('group', { name: 'Elegir cancha' });
    await courts.getByRole('button').last().click();
    await expect(courts.getByRole('button').last()).toHaveAttribute('aria-pressed', 'true');
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
    await page.locator('#equipos-generados').screenshot({ path: `${screenshots}/despues-${numTeams}-canchas-movil.png` });
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.locator('#equipos-generados').screenshot({ path: `${screenshots}/despues-${numTeams}-canchas-escritorio.png` });
    if (numTeams === 2) {
      const actions = page.locator('#download-controls');
      await actions.getByText('Exportar', { exact: true }).click();
      const download = page.waitForEvent('download');
      await actions.getByRole('button', { name: 'Exportar JPG', exact: true }).click();
      expect((await download).suggestedFilename()).toMatch(/\.jpg$/i);
    }
    expect(errors).toEqual([]);
  });
}
