const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const BASE_URL = process.env.BASE_URL || 'http://127.0.0.1:8000';
const policy = fs.readFileSync('assets/player-rating-policy.json', 'utf8');
const portrait = fs.readFileSync('assets/players/default-player-silhouette.png');
const formations = [
  ['ARQ', 'DEF', 'DEF', 'DEF', 'DEF', 'DEF', 'LAT', 'MED', 'MED', 'DEL', 'DEL'],
  ['ARQ', 'DEF', 'DEF', 'DEF', 'MED', 'MED', 'MED', 'MED', 'DEL', 'DEL', 'DEL'],
  ['ARQ', 'DEF', 'DEF', 'MED', 'MED', 'MED', 'DEL', 'DEL', 'DEL', 'DEL', 'DEL'],
  ['ARQ', 'DEF', 'DEF', 'DEF', 'DEF', 'MED', 'MED', 'MED', 'DEL', 'DEL', 'DEL'],
];

async function openDraw(page, teamCount) {
  const teams = formations.slice(0, teamCount).map((positions, teamIndex) => positions.map((position, index) => ({
    id: teamIndex * 11 + index + 1,
    name: index === 1 ? 'Juan Francisco del Campo González' : `Jugador ${teamIndex * 11 + index + 1}`,
    positions: index === 2 ? 'MED/DEF' : position,
    assigned_position: position,
    rating: index === 1 ? 6 : 3,
    availability_percent: index === 1 ? 80 : 100,
    photo_path: index === 1 ? 'uploads/players/export-fixture.png' : '',
  })));
  const payload = {
    players: teams.flat(), initialTeams: teams, numTeams: teamCount, matchId: 42,
    positionRatingMode: 'penalty', savedGoalkeeperIds: teams.map(team => String(team[0].id)), links: {},
  };
  await page.route('**/uploads/players/export-fixture.png', route => route.fulfill({ contentType: 'image/png', body: portrait }));
  await page.route('**/__export-draw', route => route.fulfill({
    contentType: 'text/html; charset=utf-8',
    body: `<html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="/assets/tailwind.css"></head><body class="page-sorteo-legacy sorteo-page"><main class="content"><script src="/assets/player-rating.js"></script><script type="application/json" data-player-rating-policy>${policy}</script><div data-react-root data-react-island="sorteo_legacy_page" data-payload='${JSON.stringify(payload)}'></div></main><script type="module" src="/assets/react/react-app.js"></script></body></html>`,
  }));
  await page.goto(`${BASE_URL}/__export-draw`);
  await expect(page.locator('[data-sorteo-team-card]')).toHaveCount(teamCount);
  await page.getByLabel('Mostrar fuerza por línea').check();
}

async function exportJpg(page, name, teamCount) {
  await page.evaluate(() => {
    window.exportObserver?.disconnect();
    window.exportGeometry = null;
    const overlap = (a, b) => a.left < b.right - 1 && a.right > b.left + 1 && a.top < b.bottom - 1 && a.bottom > b.top + 1;
    const contains = (outer, inner) => inner.left >= outer.left - 1 && inner.right <= outer.right + 1 && inner.top >= outer.top - 1 && inner.bottom <= outer.bottom + 1;
    window.exportObserver = new MutationObserver(() => {
      const root = document.querySelector('[data-export-formations]');
      if (!root) return;
      const pitches = [...root.querySelectorAll('.team-formation')];
      if (!pitches.every(pitch => pitch.style.gridTemplateRows)) return;
      const errors = [];
      const cards = [...root.querySelectorAll('[data-sorteo-drag-player]')];
      for (const pitch of pitches) {
        const pitchBounds = pitch.getBoundingClientRect();
        for (const row of pitch.querySelectorAll('.formation-line')) {
          const bounds = row.getBoundingClientRect();
          const heading = row.querySelector('.gf-export-line-heading').getBoundingClientRect();
          const rowCards = [...row.querySelectorAll('[data-sorteo-drag-player]')];
          rowCards.forEach((card, index) => {
            const rect = card.getBoundingClientRect();
            if (!contains(bounds, rect) || !contains(pitchBounds, rect)) errors.push('Tarjeta fuera de su línea o cancha');
            if (overlap(rect, heading)) errors.push('Tarjeta sobre encabezado o fuerza de línea');
            if (rowCards.slice(index + 1).some(other => overlap(rect, other.getBoundingClientRect()))) errors.push('Tarjetas superpuestas');
            const name = card.querySelector('.gf-player-name');
            const text = name.querySelector('.gf-player-name-text');
            if (!contains(rect, name.getBoundingClientRect()) || text.scrollHeight > name.clientHeight + 1 || text.scrollWidth > name.clientWidth + 1) errors.push(`Nombre cortado: ${text.textContent}`);
            const elements = [...card.querySelectorAll('.sorteo-compact-rating, .sorteo-compact-photo, .gf-player-rank-star, .gf-player-injury-icon, .sorteo-position-penalty, [data-player-position-locked], .gf-player-name')];
            elements.forEach((element, innerIndex) => {
              const box = element.getBoundingClientRect();
              if (!contains(rect, box)) errors.push(`Elemento fuera de la tarjeta: ${element.className}`);
              if (elements.slice(innerIndex + 1).some(other => overlap(box, other.getBoundingClientRect()))) errors.push(`Elementos superpuestos: ${element.className}`);
            });
          });
        }
      }
      const rect = root.getBoundingClientRect();
      window.exportGeometry = {
        errors, width: Math.ceil(rect.width), height: Math.ceil(rect.height),
        pitches: pitches.map(pitch => ({ width: pitch.clientWidth, height: pitch.clientHeight, rows: [...pitch.querySelectorAll('.formation-line')].map(row => row.clientHeight) })),
        cardCount: cards.length,
        names: cards.map(card => card.querySelector('.gf-player-name-text').textContent),
        hasInjury: Boolean(root.querySelector('[data-player-injured]')),
        hasPhoto: Boolean(root.querySelector('[data-player-photo-frame] img')),
        hasPenalty: Boolean(root.querySelector('.sorteo-position-penalty')),
        comparison: root.querySelector('[data-export-comparison]')?.textContent,
        headings: root.querySelectorAll('.gf-export-line-heading').length,
        editingControls: root.querySelectorAll('select, button:not([data-sorteo-drag-player]), [data-team-bench]').length,
        strengths: root.querySelectorAll('.gf-export-line-heading .gf-pitch-line-strength').length,
      };
    });
    window.exportObserver.observe(document.body, { childList: true, subtree: true, attributes: true });
  });
  const ready = page.waitForEvent('download', { timeout: 60000 });
  const menu = page.viewportSize().width <= 760 ? page.locator('.gf-mobile-export > summary') : page.locator('#download-controls details > summary').first();
  await menu.click();
  await page.getByRole('button', { name: 'Exportar JPG', exact: true }).click();
  const download = await ready;
  const path = `test-results/${name}.jpg`;
  await download.saveAs(path);
  const geometry = await page.evaluate(() => window.exportGeometry);
  expect(geometry.errors).toEqual([]);
  expect(geometry.cardCount).toBe(teamCount * 11);
  expect(geometry.headings).toBe(teamCount * 4);
  expect(geometry.strengths).toBe(teamCount * 3);
  expect(geometry.editingControls).toBe(0);
  expect(geometry.hasInjury).toBe(true);
  expect(geometry.hasPhoto).toBe(true);
  expect(geometry.hasPenalty).toBe(true);
  expect(geometry.names).toContain('Juan Francisco del Campo González');
  expect(geometry.comparison).toContain('Comparación rápida');
  expect(geometry.comparison).toContain('General');
  geometry.pitches.forEach(pitch => expect(pitch).toEqual(geometry.pitches[0]));
  const dimensions = await page.evaluate(async base64 => {
    const image = new Image();
    image.src = `data:image/jpeg;base64,${base64}`;
    await image.decode();
    const canvas = document.createElement('canvas');
    canvas.width = image.naturalWidth;
    canvas.height = image.naturalHeight;
    const context = canvas.getContext('2d');
    context.drawImage(image, 0, 0);
    const bottom = [0.25, 0.5, 0.75].map(fraction => [...context.getImageData(Math.floor(canvas.width * fraction), canvas.height - 8, 1, 1).data]);
    return { width: image.naturalWidth, height: image.naturalHeight, bottom };
  }, fs.readFileSync(path).toString('base64'));
  expect(dimensions.width).toBe(geometry.width * 2);
  expect(dimensions.height).toBe(geometry.height * 2);
  dimensions.bottom.forEach(([r, g, b]) => {
    expect(Math.abs(r - 246)).toBeLessThan(4);
    expect(Math.abs(g - 250)).toBeLessThan(4);
    expect(Math.abs(b - 248)).toBeLessThan(4);
  });
  return { width: dimensions.width, height: dimensions.height };
}

test('el JPG de dos equipos mantiene dimensiones y tarjetas sin superposición en móvil y escritorio', async ({ page }) => {
  test.setTimeout(120000);
  await page.setViewportSize({ width: 320, height: 844 });
  await openDraw(page, 2);
  const mobile = await exportJpg(page, 'sorteo-export-mobile-320', 2);
  await page.locator('.gf-pitch-size-toggle').first().click();
  expect(await exportJpg(page, 'sorteo-export-mobile-compact', 2)).toEqual(mobile);
  await page.setViewportSize({ width: 1440, height: 1000 });
  expect(await exportJpg(page, 'sorteo-export-desktop', 2)).toEqual(mobile);
});

test.describe('exportación multipantalla y multiequipos', () => {
  test.use({ deviceScaleFactor: 2 });
  for (const teamCount of [3, 4]) {
    test(`el JPG de ${teamCount} equipos reserva espacio para todas las líneas y nombres`, async ({ page }) => {
      test.setTimeout(120000);
      await page.setViewportSize({ width: 390, height: 844 });
      await openDraw(page, teamCount);
      const mobile = await exportJpg(page, `sorteo-export-${teamCount}-mobile`, teamCount);
      await page.setViewportSize({ width: 1440, height: 1000 });
      expect(await exportJpg(page, `sorteo-export-${teamCount}-desktop`, teamCount)).toEqual(mobile);
    });
  }
});

test('los botones de la barra móvil mantienen el área táctil y no desbordan', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await openDraw(page, 2);
  const bar = page.locator('[data-sorteo-mobile-actions="1"]');
  await expect(bar).toBeVisible();
  const controls = await bar.locator(':scope > button, :scope > details > summary').evaluateAll(nodes => nodes.map(node => ({
    height: node.getBoundingClientRect().height, overflows: node.scrollWidth > node.clientWidth + 1,
  })));
  expect(controls).toHaveLength(3);
  controls.forEach(control => {
    expect(control.height).toBeGreaterThanOrEqual(44);
    expect(control.overflows).toBe(false);
  });
  const bounds = await bar.boundingBox();
  expect(bounds.x + bounds.width).toBeLessThanOrEqual(390.5);
});
