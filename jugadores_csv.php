<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/repository.php';
require_once __DIR__ . '/lib/player_roster_csv.php';
require_once __DIR__ . '/lib/schema.php';

require_directivo_or_admin();

$format = $_GET['exportar'] ?? '';
$exportView = ($_GET['modo'] ?? '') === 'exportar';
if (in_array($format, ['1', 'rendimiento', 'completo', 'personalizado'], true)) {
    $fields = player_roster_csv_selected_fields($format, (array) ($_GET['campos'] ?? []));
    $onlyActive = ($_GET['alcance'] ?? 'activos') !== 'todos';
    // The basic template always represents the active roster for a safe round trip.
    if ($format === '1') $onlyActive = true;
    $filename = $format === '1' ? 'jugadores-goodfellas.csv' : "jugadores-goodfellas-{$format}.csv";
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store');
    player_roster_csv_write(fopen('php://output', 'wb'), repo_all_players($onlyActive), $fields);
    exit;
}

$pdo = db();
if (!$exportView) schema_add_column($pdo, 'players', 'position_gen', 'position_gen JSON NULL');
$error = '';
$validationErrors = [];
$preview = null;
$replace = false;
$snapshot = static function (bool $lock = false) use ($pdo): array {
    return $pdo->query('SELECT * FROM players ORDER BY id' . ($lock ? ' FOR UPDATE' : ''))->fetchAll(PDO::FETCH_ASSOC);
};
$_SESSION['player_roster_csv_csrf'] ??= bin2hex(random_bytes(32));
$csrf = $_SESSION['player_roster_csv_csrf'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$exportView) {
    $replace = ($_POST['scope'] ?? '') === 'replace';
    try {
        if (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) throw new InvalidArgumentException('La sesión de importación venció. Volvé a abrir la página.');
        if (($_POST['action'] ?? '') === 'apply') {
            $pending = $_SESSION['player_roster_csv_pending'] ?? null;
            unset($_SESSION['player_roster_csv_pending']);
            if (!$pending || !hash_equals($pending['token'], (string) ($_POST['preview'] ?? '')) || !isset($_POST['confirm'])) {
                throw new InvalidArgumentException('Volvé a revisar el CSV y confirmá la importación.');
            }
            $pdo->beginTransaction();
            $players = $snapshot(true);
            if ($pending['version'] !== hash('sha256', serialize($players))) {
                throw new InvalidArgumentException('El padrón cambió desde la vista previa. Volvé a cargar el CSV.');
            }
            player_roster_csv_apply($pdo, $pending['changes']);
            $pdo->commit();
            flash('success', 'Padrón actualizado desde el CSV.');
            header('Location: jugadores2.php', true, 303);
            exit;
        }

        unset($_SESSION['player_roster_csv_pending']);
        $upload = $_FILES['roster'] ?? [];
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'] ?? '')) {
            throw new InvalidArgumentException('Elegí un archivo CSV válido.');
        }
        $content = file_get_contents($upload['tmp_name'], false, null, 0, 1024 * 1024 + 1);
        if ($content === false) throw new InvalidArgumentException('No se pudo leer el archivo.');
        $rows = player_roster_csv_read($content);
        $players = $snapshot();
        $changes = player_roster_csv_plan($rows, $players, $replace);
        $preview = ['changes' => $changes, 'replace' => $replace, 'token' => bin2hex(random_bytes(32)), 'version' => hash('sha256', serialize($players))];
        $_SESSION['player_roster_csv_pending'] = $preview;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($exception instanceof PlayerRosterCsvErrors) {
            $validationErrors = $exception->errors;
        } elseif ($exception instanceof InvalidArgumentException) {
            $error = $exception->getMessage();
        } else {
            error_log('Padrón CSV: ' . $exception->getMessage());
            $error = 'No se pudo completar la importación.';
        }
    }
}

$title = 'Padrón de jugadores por CSV | ' . APP_NAME;
$activePage = 'jugadores2.php';
$labels = player_roster_csv_fields();
require __DIR__ . '/includes/header.php';
?>
<section class="mx-auto grid max-w-4xl gap-5 p-4">
  <a class="btn btn-muted justify-self-start" href="jugadores2.php">Volver a jugadores</a>
  <?php if ($exportView): ?>
    <h1>Exportar jugadores</h1>
    <form method="get" action="jugadores_csv.php" class="grid gap-4">
      <section class="grid gap-3 rounded-xl border border-emerald-200 bg-white p-4" aria-labelledby="csv-presets">
        <h2 id="csv-presets">Formatos rápidos</h2>
        <div class="grid gap-3 md:grid-cols-3">
          <div class="grid content-between gap-2 rounded-lg border border-emerald-100 p-3">
            <p><strong>Básico</strong><br>Las cinco columnas del padrón activo.</p>
            <button class="btn" name="exportar" value="1" type="submit">Descargar básico</button>
          </div>
          <div class="grid content-between gap-2 rounded-lg border border-emerald-100 p-3">
            <p><strong>Rendimiento</strong><br>Posiciones, medias y atributos del jugador en escala GEN.</p>
            <button class="btn btn-muted" name="exportar" value="rendimiento" type="submit">Descargar rendimiento</button>
          </div>
          <div class="grid content-between gap-2 rounded-lg border border-emerald-100 p-3">
            <p><strong>Ficha completa</strong><br>Posiciones, medias, atributos deportivos, estado y ritmo.</p>
            <button class="btn btn-muted" name="exportar" value="completo" type="submit">Descargar ficha completa</button>
          </div>
        </div>
        <label class="grid gap-1 justify-self-start">
          Jugadores para informes y exportación personalizada
          <select name="alcance">
            <option value="activos">Solo activos</option>
            <option value="todos">Activos e inactivos</option>
          </select>
        </label>
      </section>
      <fieldset class="grid gap-3 rounded-xl border border-emerald-200 bg-white p-4">
        <legend class="px-2 font-bold">Elegir columnas</legend>
        <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
          <span class="text-sm">Jugador (siempre incluido)</span>
          <?php foreach (array_slice(player_roster_csv_export_fields(), 1, null, true) as $key => $label): ?>
            <label class="flex min-h-10 items-center gap-2">
              <input type="checkbox" name="campos[]" value="<?= h($key) ?>" <?= checked_attr(in_array($key, PLAYER_ROSTER_CSV_BASIC_FIELDS, true)) ?>>
              <?= h($label) ?>
            </label>
          <?php endforeach; ?>
        </div>
        <button class="btn justify-self-start" name="exportar" value="personalizado" type="submit">Descargar selección</button>
      </fieldset>
    </form>
  <?php else: ?>
  <div class="grid gap-2">
    <h1>Padrón de jugadores por CSV</h1>
    <p>Podés importar el CSV básico, de rendimiento, completo o personalizado. Conservá los encabezados y el nombre del jugador.</p>
    <a class="btn btn-muted justify-self-start" href="jugadores_csv.php?modo=exportar">Elegir un formato para descargar</a>
  </div>
  <?php if ($error !== ''): ?><p role="alert" class="rounded-lg border border-red-200 bg-red-50 p-3 text-red-800"><?= h($error) ?></p><?php endif; ?>
  <?php if ($validationErrors): ?>
    <section role="alert" class="grid gap-2 rounded-lg border border-red-200 bg-red-50 p-4 text-red-800">
      <h2><?= count($validationErrors) ?> <?= count($validationErrors) === 1 ? 'error en el CSV' : 'errores en el CSV' ?></h2>
      <p>Corregí los campos indicados y volvé a cargar el archivo.</p>
      <ul class="list-disc pl-5">
        <?php foreach ($validationErrors as $message): ?><li><?= h($message) ?></li><?php endforeach; ?>
      </ul>
    </section>
  <?php endif; ?>
  <form method="post" enctype="multipart/form-data" class="grid gap-3 rounded-xl border border-emerald-200 bg-white p-4">
    <h2>Importar CSV</h2>
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <label class="grid gap-1">Archivo CSV<input type="file" name="roster" accept=".csv,text/csv" required></label>
    <fieldset class="grid gap-2">
      <legend class="font-bold">Modo de importación</legend>
      <label><input type="radio" name="scope" value="update" <?= checked_attr(!$replace) ?>> Actualizar los campos incluidos</label>
      <label><input type="radio" name="scope" value="replace" <?= checked_attr($replace) ?>> Reemplazar el padrón activo y desactivar a quienes falten del CSV</label>
    </fieldset>
    <button class="btn justify-self-start" type="submit">Revisar cambios</button>
  </form>
  <?php if ($preview !== null): ?>
    <section class="grid gap-3 rounded-xl border border-emerald-200 bg-white p-4" aria-labelledby="roster-preview">
      <h2 id="roster-preview">Vista previa</h2>
      <?php if (!$preview['changes']): ?>
        <p>El CSV coincide con los datos actuales.</p>
      <?php else: ?>
        <ul class="grid gap-1">
          <?php foreach ($preview['changes'] as $row): ?>
            <li>
              <strong><?= h($row['name']) ?></strong>
              <?php if ($row['omitted']): ?> · Desactivar porque falta en el CSV
              <?php else: ?>
                · <?= $row['id'] === null ? 'Agregar' : 'Actualizar' ?>
                <?php foreach ($row['fields'] as $field => $value): ?> · <?= h($labels[$field]) ?> <?= h($value === '' ? 'vacío' : (string) $value) ?><?php endforeach; ?>
              <?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
        <form method="post" class="grid gap-3">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
          <input type="hidden" name="action" value="apply">
          <input type="hidden" name="preview" value="<?= h($preview['token']) ?>">
          <label><input name="confirm" type="checkbox" required> <?= $preview['replace'] ? 'Confirmo el reemplazo del padrón activo con este CSV.' : 'Confirmo los cambios de la vista previa.' ?></label>
          <button class="btn justify-self-start" type="submit"><?= $preview['replace'] ? 'Aplicar reemplazo' : 'Aplicar cambios' ?></button>
        </form>
      <?php endif; ?>
    </section>
  <?php endif; ?>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
