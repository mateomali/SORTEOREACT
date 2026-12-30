const { test, expect } = require('@playwright/test');
const { readFileSync } = require('node:fs');

const base = process.env.BASE_URL || 'http://127.0.0.1:8000';
const policy = readFileSync('assets/player-rating-policy.json', 'utf8');
const screenshots = '.tmp/sorteo-redisenio';

async function openWorkspace(page, numTeams, overrides = {}) {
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
    ...overrides,
  };
  await page.route('**/__draw_workspace', route => route.fulfill({
    contentType: 'text/html; charset=utf-8',
    body: `<!doctype html><html lang="es"><head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/assets/night-home.css"><link rel="stylesheet" href="/assets/night-draw.css"><link rel="stylesheet" href="/assets/tailwind.css"><link rel="stylesheet" href="/assets/pitch-cards.css"></head><body class="page-sorteo-legacy sorteo-page"><main class="content"><script src="/assets/player-rating.js"></script><script type="application/json" data-player-rating-policy>${policy}</script><div data-react-root data-react-island="sorteo_legacy_page" data-payload='${JSON.stringify(payload)}'></div></main><script type="module" src="/assets/react/react-app.js"></script></body></html>`,
  }));
  await page.goto(`${base}/__draw_workspace`);
  await expect(page.locator('#generateTeamsButton')).toBeEnabled();
}

function teamMembership(page) {
  return page.locator('[data-sorteo-team-card]').evaluateAll(cards => cards.map(card =>
    Array.from(card.querySelectorAll('[data-sorteo-drag-player]'), player => player.dataset.playerKey).sort().join(',')
  ).sort());
}

test('redraws keep different team memberships and respect restrictions after reload', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await openWorkspace(page, 2, { separatedPairs: [['2', '7']] });
  const compositions = [];
  const generate = page.getByRole('button', { name: 'Generar equipos desde barra inferior' });
  const redraw = page.getByRole('button', { name: 'Volver a sortear', exact: true });
  const assertFreshDraw = async () => {
    await expect.poll(async () => {
      const membership = await teamMembership(page);
      return membership.length === 2 && !compositions.includes(membership.join('|'));
    }).toBe(true);
    const membership = await teamMembership(page);
    const teams = membership.map(team => team.split(','));
    expect(teams.every(team => team.length === 5 && team.filter(id => ['1', '6'].includes(id)).length === 1)).toBe(true);
    expect(teams.some(team => team.includes('2') && team.includes('7'))).toBe(false);
    compositions.push(membership.join('|'));
  };

  await generate.click();
  await assertFreshDraw();
  for (let attempt = 0; attempt < 2; attempt += 1) {
    page.once('dialog', dialog => dialog.accept());
    await redraw.click();
    await assertFreshDraw();
  }
  await page.reload();
  await generate.click();
  await assertFreshDraw();
});

test('a redraw preserves the current teams and attempt when there is no other valid split', async ({ page }) => {
  const separatedPairs = [1, 2, 3, 4, 5].flatMap(left => [6, 7, 8, 9, 10].map(right => [left, right]));
  await openWorkspace(page, 2, { separatedPairs });
  const generate = page.locator('#generateTeamsButton');
  await generate.click();
  await expect(page.locator('.team-formation')).toHaveCount(2);
  const membership = await teamMembership(page);
  const attemptLabel = await generate.textContent();
  page.once('dialog', dialog => dialog.accept());
  await generate.click();
  await expect(page.getByText(/No se encontró otro reparto válido respetando/)).toBeVisible();
  expect(await teamMembership(page)).toEqual(membership);
  await expect(generate).toHaveText(attemptLabel);
});

test('draw controls inherit site typography and have distinct button surfaces', async ({ page }) => {
  await openWorkspace(page, 2);
  const generate = page.locator('#generateTeamsButton');
  const roster = page.getByRole('button', { name: 'Ver 10 jugadores seleccionados' });
  const siteFont = await page.locator('body').evaluate(node => getComputedStyle(node).fontFamily);

  for (const width of [1440, 390]) {
    await page.setViewportSize({ width, height: 900 });
    await expect(generate).toHaveCSS('font-family', siteFont);
    await expect(roster).toHaveCSS('font-family', siteFont);
    await expect(generate).toHaveCSS('background-color', 'rgb(203, 255, 104)');
    await expect(roster).toHaveCSS('background-color', 'rgb(23, 62, 53)');
    await expect(page.locator('.gf-draw-section-nav [aria-current=step]')).toHaveCSS('color', 'rgb(6, 29, 25)');
    await expect(page.locator('#gf-draw-current-step')).toHaveCSS('color', 'rgb(25, 56, 40)');
    const steps = page.locator('.gf-draw-section-nav > *');
    const stepColors = await steps.evaluateAll(nodes => nodes.map(node => getComputedStyle(node).backgroundColor));
    expect(new Set(stepColors).size).toBe(4);
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    await page.screenshot({ path: `${screenshots}/controles-${width}.png` });
  }
});

test('all four navigation links reach their sections before and after the draw', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await openWorkspace(page, 2);
  const navigation = page.getByRole('navigation', { name: 'Secciones del sorteo' });
  const sections = [
    ['Preparación', 'preparacion-sorteo'],
    ['Configuración', 'configuracion-sorteo'],
    ['Equipos', 'equipos-generados'],
    ['Guardar y compartir', 'download-controls'],
  ];

  for (const [label, id] of sections) {
    await navigation.getByRole('link', { name: label, exact: true }).click();
    await expect(page).toHaveURL(new RegExp(`#${id}$`));
    await expect(page.locator(`#${id}`)).toBeFocused();
    await expect(page.locator(`#${id}`).getByRole('heading', { level: 2 })).toBeInViewport();
  }
  await expect(page.locator('#download-controls')).toContainText('Disponible después del sorteo.');
  await expect(page.locator('#download-controls').getByText('Exportar', { exact: true })).toHaveCount(0);

  await page.getByRole('button', { name: 'Generar equipos desde barra inferior' }).click();
  await expect(page.locator('.team-formation')).toHaveCount(2);
  await expect(page.locator('#configuracion-sorteo')).toBeHidden();
  await navigation.getByRole('link', { name: 'Configuración', exact: true }).click();
  await expect(page.locator('#configuracion-sorteo')).toBeFocused();
  await page.getByRole('button', { name: 'Contraer preparación', exact: true }).click();
  await expect(page.locator('#gf-preparation-content')).toBeHidden();
  await navigation.getByRole('link', { name: 'Preparación', exact: true }).click();
  await expect(page.locator('#gf-preparation-content')).toBeVisible();
  await expect(page.locator('#preparacion-sorteo')).toBeFocused();
  await navigation.getByRole('link', { name: 'Guardar y compartir', exact: true }).click();
  await expect(page.locator('#download-controls')).toBeFocused();
  await expect(page.locator('#download-controls').getByText('Exportar', { exact: true })).toBeAttached();
});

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
    await expect(page.locator('#equipos-generados .gf-draw-stage-header').first()).toHaveCSS('background-color', 'rgb(41, 45, 71)');
    await expect(page.locator('#download-controls .gf-draw-stage-header').first()).toHaveCSS('background-color', 'rgb(67, 54, 38)');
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

test('the quick and full verdict agree and show field pace', async ({ page }) => {
  await openWorkspace(page, 2);
  await page.locator('#generateTeamsButton').click();
  await expect(page.locator('.team-formation')).toHaveCount(2);
  await page.locator('.gf-draw-analysis-toggle:visible').first().click({timeout:4000});
  const overview = page.locator('[data-draw-analysis-overview]');
  await expect(overview).toBeVisible();
  const verdict = overview.locator('[data-draw-verdict]');
  await expect(overview.locator(':scope > div').first()).toHaveCSS('background-color', 'rgb(243, 249, 237)');
  await expect(verdict).toHaveAttribute('data-draw-verdict', /green|amber|red/);
  await expect(page.locator('.gf-quick-analysis [data-draw-verdict]')).toHaveText(await verdict.textContent());
  await expect(overview.locator('[data-balance-reasons]')).toContainText('Velocidad sin arqueros');
  for (const width of [1440,390,320]) {
    await page.setViewportSize({width,height:900});
    await overview.evaluate(el=>el.scrollIntoView({behavior:'instant'}));
    await page.screenshot({path: 'outputs/pizarra-analisis-'+width+'.jpg'});
    expect(await overview.evaluate(el=>el.scrollWidth<=el.clientWidth+1)).toBeTruthy();
  }
});

test('verdict prioritizes mandatory conflicts and flags either pace imbalance', () => {
  const source = readFileSync('src/pages/SorteoLegacyPageIsland.jsx', 'utf8');
  const verdict = require('node:vm').runInNewContext(source.slice(source.indexOf('function drawVerdict('), source.indexOf('function DrawVerdict(')) + '\ndrawVerdict');
  const ok = [{ ok: true }];
  expect(verdict({ diff: 1 }, 0, ok).tone).toBe('green');
  expect(verdict({ diff: 0 }, 1, ok).tone).toBe('red');
  expect(verdict({ diff: 0 }, 0, [{ ok: false, required: true }]).tone).toBe('red');
  expect(verdict({ diff: 2.1 }, 0, ok).tone).toBe('red');
  expect(verdict({ diff: 1.2 }, 0, [{ ok: false }]).tone).toBe('amber');
  expect(verdict({ diff: 0 }, 0, [{ ok: false }]).tone).toBe('amber');
});

test('mobile export stays on one line and offers the same teams when clipboard access fails', async ({ page }) => {
  await page.setViewportSize({width:320,height:850});
  await openWorkspace(page, 2);
  await page.evaluate(() => Object.defineProperty(navigator, 'clipboard', {value: {
    writeText: async text => { window.copyAttempt = text; throw new Error('blocked'); }
  }}));
  await page.locator('#generateTeamsButton').click();
  const trigger = page.locator('.gf-sticky-save .gf-mobile-export > summary');
  await expect(trigger).toBeVisible();
  expect(await trigger.evaluate(el => el.scrollWidth <= el.clientWidth && getComputedStyle(el).whiteSpace === 'nowrap')).toBeTruthy();
  await trigger.click();
  await page.screenshot({path:'.tmp/export-open.jpg'});
  await page.getByRole('button', {name:'Copiar equipos',exact:true}).click();
  const dialog = page.getByRole('dialog',{name:'Copiar equipos'});
  await expect(dialog).toBeVisible();
  const text = await page.evaluate(() => window.copyAttempt);
  expect(text).toContain('Jugador de prueba 10'.toUpperCase());
  const field = dialog.locator('textarea');
  await expect(field).toHaveValue(text);
  await dialog.getByText('Seleccionar todo').click();
  expect(await field.evaluate(el => el.selectionEnd-el.selectionStart)).toBe(text.length);
  await page.screenshot({path:'.tmp/copy-dialog.jpg'});
  await page.keyboard.press('Escape');
  await expect(dialog).not.toBeVisible();
  await page.locator('.gf-sticky-save').getByText('Analizar',{exact:true}).click();
  const rows = page.locator('.gf-pace-table tbody tr');
  await expect(rows).toHaveCount(2);
  for (const row of await rows.all()) {
    const counts = await row.locator('td').allTextContents();
    expect(Number(counts[0])+Number(counts[1])).toBe(4);
  }
  const leader = page.locator('.gf-leader-name small').first();
  await expect(leader).toBeVisible();
  await leader.evaluate(el => el.scrollIntoView({block:'center',behavior:'instant'}));
  await page.screenshot({path:'.tmp/leaders.jpg', animations:'disabled'});
});
