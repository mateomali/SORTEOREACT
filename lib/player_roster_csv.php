<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/player_profile_visual.php';

const PLAYER_ROSTER_CSV_HEADER = ['Jugador', 'Pos. 1', 'Media 1', 'Pos. 2', 'Media 2'];
const PLAYER_ROSTER_CSV_BASIC_FIELDS = ['name', 'position_1', 'gen_1', 'position_2', 'gen_2'];

function player_roster_csv_fields(): array
{
    return array_combine(PLAYER_ROSTER_CSV_BASIC_FIELDS, PLAYER_ROSTER_CSV_HEADER)
        + ['active' => 'Estado', 'pace' => 'Ritmo']
        + shared_profile_stat_labels()
        + ['photo_path' => 'Foto (ruta)', 'photo_position_x' => 'Encuadre X', 'photo_position_y' => 'Encuadre Y', 'photo_zoom' => 'Zoom de foto'];
}

function player_roster_csv_export_fields(): array
{
    return array_diff_key(player_roster_csv_fields(), array_flip(['photo_path', 'photo_position_x', 'photo_position_y', 'photo_zoom']));
}

function player_roster_csv_selected_fields(string $format, array $requested = []): array
{
    $fields = player_roster_csv_export_fields();
    if ($format === 'completo') return array_keys($fields);
    if ($format === 'rendimiento') return array_merge(PLAYER_ROSTER_CSV_BASIC_FIELDS, array_keys(shared_profile_stat_labels()));
    if ($format !== 'personalizado') return PLAYER_ROSTER_CSV_BASIC_FIELDS;
    return array_values(array_intersect(array_keys($fields), array_merge(['name'], array_filter($requested, 'is_string'))));
}

function player_roster_csv_key(string $name): string
{
    return mb_strtolower(preg_replace('/\s+/u', ' ', trim($name)), 'UTF-8');
}

function player_roster_csv_columns(array $player): array
{
    $positions = parse_positions_csv((string) $player['positions']);
    return [
        $player['name'],
        $positions[0] ?? 'MED',
        player_rating_gen(player_overall_rating($player)),
        $positions[1] ?? '',
        isset($positions[1]) ? player_rating_gen(player_position_rating($player, $positions[1])) : '',
    ];
}

function player_roster_csv_export_cell($value)
{
    return is_string($value) && preg_match("/^[\\s']*[=+@-]/u", $value) ? "'" . $value : $value;
}

function player_roster_csv_write($stream, array $players, array $fields = PLAYER_ROSTER_CSV_BASIC_FIELDS): void
{
    fwrite($stream, "\xEF\xBB\xBF");
    $labels = player_roster_csv_export_fields();
    $fields = array_values(array_intersect($fields, array_keys($labels)));
    fputcsv($stream, array_map(static fn(string $field): string => $labels[$field], $fields), ';', '"', '');
    foreach ($players as $player) {
        $values = player_roster_csv_values($player);
        $columns = array_map(static fn(string $field) => player_roster_csv_export_cell($values[$field]), $fields);
        fputcsv($stream, $columns, ';', '"', '');
    }
}

function player_roster_csv_values(array $player): array
{
    $photo = player_photo_path($player);
    $values = array_combine(PLAYER_ROSTER_CSV_BASIC_FIELDS, player_roster_csv_columns($player)) + [
        'active' => (int) $player['active'] === 1 ? 'Activo' : 'Inactivo',
        'pace' => ($player['pace'] ?? '') === 'lento' ? 'Lento' : 'Rápido',
        'photo_path' => $photo === 'assets/players/default-player-silhouette.png' ? '' : $photo,
        'photo_position_x' => player_photo_position_x($player),
        'photo_position_y' => player_photo_position_y($player),
        'photo_zoom' => player_photo_zoom($player),
    ];
    foreach (player_stat_fields() as $field) $values[$field] = player_rating_gen(player_effective_stat($player, $field));
    return $values;
}

final class PlayerRosterCsvErrors extends InvalidArgumentException
{
    public array $errors;

    public function __construct(array $errors)
    {
        parent::__construct($errors[0] ?? 'El CSV contiene errores.');
        $this->errors = $errors;
    }
}

function player_roster_csv_error(int $line, string $field, string $message): string
{
    return "Fila {$line} · {$field} · {$message}";
}

function player_roster_csv_integer(string $value, int $min, int $max): int
{
    if (!preg_match('/^[0-9]{1,3}$/D', $value) || (int) $value < $min || (int) $value > $max) {
        throw new InvalidArgumentException("Ingresá un número entero entre {$min} y {$max}.");
    }
    return (int) $value;
}

function player_roster_csv_parse_value(string $field, string $value)
{
    if (preg_match('/[\x00-\x1F\x7F]/', $value)) throw new InvalidArgumentException('Quitá los caracteres de control o saltos de línea.');
    if (in_array($field, ['position_2', 'gen_2'], true) && in_array($value, ['', '—', '–', '-'], true)) return '';
    switch ($field) {
        case 'name':
            if (preg_match("/^'[\\s']*[=+@-]/u", $value)) $value = substr($value, 1);
            if ($value === '' || mb_strlen($value) > 120) throw new InvalidArgumentException('Ingresá un nombre de hasta 120 caracteres.');
            return $value;
        case 'position_1':
        case 'position_2':
            $value = strtoupper($value);
            if (!in_array($value, allowed_positions(), true)) throw new InvalidArgumentException('Usá ARQ, DEF, LAT, MED o DEL.');
            return $value;
        case 'gen_1':
        case 'gen_2':
            return player_roster_csv_integer($value, 1, 99);
        case 'active':
            $key = mb_strtolower($value);
            if ($key === 'activo') return 'Activo';
            if ($key === 'inactivo') return 'Inactivo';
            throw new InvalidArgumentException('Usá Activo o Inactivo.');
        case 'pace':
            $key = mb_strtolower($value);
            if (in_array($key, ['rapido', 'rápido'], true)) return 'Rápido';
            if ($key === 'lento') return 'Lento';
            throw new InvalidArgumentException('Usá Rápido o Lento.');
        case 'photo_path':
            if ($value !== '' && player_photo_path(['photo_path' => $value]) !== $value) {
                throw new InvalidArgumentException('Usá una ruta de foto de jugador que ya exista en el servidor, o dejá la celda vacía.');
            }
            return $value;
        case 'photo_position_x':
        case 'photo_position_y':
            return player_roster_csv_integer($value, 0, 100);
        case 'photo_zoom':
            return player_roster_csv_integer($value, 50, 180);
        default:
            return player_roster_csv_integer($value, (int) player_rating_policy()['anchors'][0][1], 99);
    }
}

function player_roster_csv_read(string $content): array
{
    if (strlen($content) > 1024 * 1024) throw new InvalidArgumentException('El CSV supera 1 MB.');
    if (!mb_check_encoding($content, 'UTF-8')) $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
    $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, $content);
    try {
        $header = [];
        $columnCount = 0;
        foreach ([';', ',', "\t"] as $candidate) {
            rewind($stream);
            $candidateHeader = fgetcsv($stream, 0, $candidate, '"', '') ?: [];
            if (count($candidateHeader) > $columnCount) {
                $header = array_map(static fn($cell): string => trim((string) $cell), $candidateHeader);
                $delimiter = $candidate;
                $columnCount = count($candidateHeader);
            }
        }
        if (!$header) throw new InvalidArgumentException('El CSV está vacío.');
        $keys = array_flip(player_roster_csv_fields());
        $errors = [];
        foreach ($header as $index => $label) {
            if (!isset($keys[$label])) $errors[] = player_roster_csv_error(1, $label ?: 'Columna ' . ($index + 1), 'Encabezado desconocido.');
            elseif (in_array($label, array_slice($header, 0, $index), true)) $errors[] = player_roster_csv_error(1, $label, 'La columna está repetida.');
        }
        if (!in_array('Jugador', $header, true)) $errors[] = player_roster_csv_error(1, 'Jugador', 'Falta esta columna obligatoria.');
        if ($errors) throw new PlayerRosterCsvErrors($errors);
        rewind($stream);
        fgetcsv($stream, 0, $delimiter, '"', '');
        $rows = [];
        $line = 1;
        while (($columns = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            $line++;
            if ($columns === [null]) continue;
            if (count($columns) !== $columnCount) {
                $field = count($columns) < $columnCount ? $header[count($columns)] : 'Columna ' . ($columnCount + 1);
                $errors[] = player_roster_csv_error($line, $field, 'La cantidad de celdas no coincide con los encabezados.');
                continue;
            }
            $values = [];
            foreach ($header as $index => $label) {
                try {
                    $values[$keys[$label]] = player_roster_csv_parse_value($keys[$label], trim($columns[$index]));
                } catch (InvalidArgumentException $exception) {
                    $errors[] = player_roster_csv_error($line, $label, $exception->getMessage());
                }
            }
            if (isset($values['position_1'], $values['position_2']) && $values['position_1'] === $values['position_2']) {
                $errors[] = player_roster_csv_error($line, 'Pos. 2', 'Elegí una posición distinta de Pos. 1.');
            }
            if (isset($values['position_2'], $values['gen_2']) && ($values['position_2'] === '') !== ($values['gen_2'] === '')) {
                $errors[] = player_roster_csv_error($line, 'Media 2', $values['position_2'] === '' ? 'Dejá la media vacía si no hay segunda posición.' : 'Ingresá la media para Pos. 2.');
            }
            if (!isset($values['name'])) continue;
            $key = player_roster_csv_key($values['name']);
            if (isset($rows[$key])) {
                $errors[] = player_roster_csv_error($line, 'Jugador', 'El jugador también aparece en la fila ' . $rows[$key]['line'] . '.');
                continue;
            }
            $rows[$key] = ['line' => $line, 'values' => $values];
        }
        if ($errors) throw new PlayerRosterCsvErrors($errors);
        if (!$rows) throw new InvalidArgumentException('El CSV debe contener al menos un jugador.');
        return $rows;
    } finally {
        fclose($stream);
    }
}

function player_roster_csv_plan(array $rows, array $players, bool $replace = true): array
{
    $existing = [];
    foreach ($players as $player) $existing[player_roster_csv_key($player['name'])][] = $player;
    $changes = [];
    $errors = [];
    $labels = player_roster_csv_fields();
    foreach ($rows as $key => $row) {
        $values = $row['values'];
        $line = $row['line'];
        if (count($existing[$key] ?? []) > 1) {
            $errors[] = player_roster_csv_error($line, 'Jugador', 'Hay más de un perfil con este nombre.');
            continue;
        }
        $player = $existing[$key][0] ?? null;
        $previous = $player ? player_roster_csv_values($player) : [];
        $first = $values['position_1'] ?? $previous['position_1'] ?? '';
        $second = $values['position_2'] ?? $previous['position_2'] ?? '';
        $rowErrors = [];
        if ($first === '') $rowErrors['position_1'] = 'La posición principal es obligatoria para un jugador nuevo.';
        if (!$player && !isset($values['gen_1'])) $rowErrors['gen_1'] = 'La media principal es obligatoria para un jugador nuevo.';
        if ($second !== '' && $second === $first) $rowErrors['position_2'] = 'Elegí una posición distinta de Pos. 1.';
        if (array_key_exists('gen_2', $values) && ($values['gen_2'] === '') !== ($second === '')) {
            $rowErrors['gen_2'] = $second === '' ? 'Dejá la media vacía si no hay segunda posición.' : 'Ingresá la media para Pos. 2.';
        }

        $updated = [];
        $visible = [];
        foreach ($values as $field => $value) {
            if (($previous[$field] ?? null) === $value) continue;
            $visible[$field] = $value;
            if (in_array($field, player_stat_fields(), true)) {
                $updated[$field] = normalize_player_stat(player_rating_from_gen($value));
            } elseif (in_array($field, ['name', 'photo_path', 'photo_position_x', 'photo_position_y', 'photo_zoom'], true)) {
                $updated[$field] = $field === 'photo_path' && $value === '' ? null : $value;
            }
        }
        if (isset($values['pace']) && (isset($updated['rhythm']) || isset($visible['pace']))) {
            $pace = $values['pace'] === 'Lento' ? 'lento' : 'rapido';
            if (isset($values['rhythm'])) {
                if ($pace !== player_pace_from_rhythm(normalize_player_stat(player_rating_from_gen($values['rhythm'])))) {
                    $rowErrors['pace'] = 'El ritmo no coincide con la velocidad indicada.';
                }
            } elseif ($player === null || isset($visible['pace'])) {
                $updated['rhythm'] = $pace === 'lento' ? 2.0 : 4.0;
            }
        }
        if ($rowErrors) {
            foreach ($rowErrors as $field => $message) $errors[] = player_roster_csv_error($line, $labels[$field], $message);
            continue;
        }
        if (isset($updated['rhythm'])) $updated['pace'] = player_pace_from_rhythm($updated['rhythm']);

        $active = isset($values['active']) ? (int) ($values['active'] === 'Activo') : ($replace || !$player ? 1 : (int) $player['active']);
        if (!$player || (int) $player['active'] !== $active) {
            $updated['active'] = $active;
            $visible['active'] = $active ? 'Activo' : 'Inactivo';
        }
        $positions = $second === '' ? [$first] : [$first, $second];
        $samePositions = $player && $first === $previous['position_1'] && $second === $previous['position_2'];
        if (!$samePositions) $updated['positions'] = implode('/', $positions);
        $stored = $player ? json_decode((string) ($player['position_gen'] ?? ''), true) : [];
        $stored = is_array($stored) ? $stored : [];
        $overrides = $samePositions ? $stored : array_intersect_key($stored, array_flip($positions));
        foreach (['gen_1' => $first, 'gen_2' => $second] as $field => $position) {
            if ($position !== '' && isset($values[$field]) && (!$samePositions || isset($visible[$field]))) {
                $overrides[$position] = $values[$field];
            }
        }
        if ($overrides !== $stored) $updated['position_gen'] = $overrides ? json_encode($overrides, JSON_THROW_ON_ERROR) : null;
        if (!$updated) continue;
        if (isset($updated['positions']) || array_key_exists('position_gen', $updated) || array_intersect_key($updated, array_flip(player_stat_fields()))) {
            $updated['skill'] = round(player_overall_rating(array_replace($player ?? ['skill' => 3.0], $updated)), 1);
        }
        $changes[] = [
            'id' => $player['id'] ?? null, 'name' => $values['name'],
            'fields' => $visible, 'values' => $updated, 'omitted' => false,
        ];
    }
    if ($errors) throw new PlayerRosterCsvErrors($errors);
    if ($replace) foreach ($players as $player) {
        if ((int) $player['active'] === 1 && !isset($rows[player_roster_csv_key($player['name'])])) {
            $changes[] = ['id' => $player['id'], 'name' => $player['name'], 'fields' => ['active' => 'Inactivo'], 'values' => ['active' => 0], 'omitted' => true];
        }
    }
    return $changes;
}

function player_roster_csv_apply(PDO $pdo, array $changes): void
{
    $writable = array_flip(array_merge(
        ['name', 'positions', 'position_gen', 'skill', 'active', 'pace', 'photo_path', 'photo_position_x', 'photo_position_y', 'photo_zoom'],
        player_stat_fields()
    ));
    foreach ($changes as $change) {
        $patch = array_intersect_key($change['values'], $writable);
        $columns = array_keys($patch);
        $values = array_values($patch);
        if ($change['id'] === null) {
            $markers = implode(', ', array_fill(0, count($columns), '?'));
            $pdo->prepare('INSERT INTO players (' . implode(', ', $columns) . ") VALUES ({$markers})")->execute($values);
        } else {
            $assignments = implode(', ', array_map(static fn(string $column): string => "{$column} = ?", $columns));
            $pdo->prepare("UPDATE players SET {$assignments} WHERE id = ?")->execute([...$values, $change['id']]);
        }
    }
}
