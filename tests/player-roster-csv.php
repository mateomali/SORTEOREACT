<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/player_roster_csv.php';

$check = static function (bool $passed, string $message): void {
    if (!$passed) throw new RuntimeException($message);
};
$players = [
    ['id' => 7, 'name' => 'Cris Podestá', 'positions' => 'DEF/MED/LAT', 'skill' => 4, 'active' => 1, 'position_gen' => '{"DEF":78,"MED":73}'],
    ['id' => 8, 'name' => '=Nombre', 'positions' => 'ARQ', 'skill' => 4, 'active' => 1, 'position_gen' => '{"ARQ":84}'],
    ['id' => 9, 'name' => 'Ale Cuervo', 'positions' => 'LAT/MED', 'skill' => 3, 'active' => 0, 'position_gen' => null],
];
$stream = fopen('php://temp', 'w+b');
player_roster_csv_write($stream, array_slice($players, 0, 2));
rewind($stream);
$csv = stream_get_contents($stream);
fclose($stream);
$rows = player_roster_csv_read($csv);
$check(str_starts_with($csv, "\xEF\xBB\xBFJugador;"), 'Excel CSV BOM and five-column header');
$check(str_contains($csv, "'=Nombre;ARQ;84;;"), 'Protect formula-like name and leave secondary cells empty');
$check($rows['cris podestá']['values'] === ['name' => 'Cris Podestá', 'position_1' => 'DEF', 'gen_1' => 78, 'position_2' => 'MED', 'gen_2' => 73], 'Keep each GEN with its position');
$check(player_roster_csv_plan($rows, $players) === [], 'Unedited CSV makes no changes, including third positions');

$complete = player_roster_csv_selected_fields('completo');
$check(array_diff(player_stat_fields(), $complete) === [], 'The full export includes every editable attribute');
$check(in_array('active', $complete, true), 'The full export includes status');
$check(!array_intersect(['photo_path', 'photo_position_x', 'photo_position_y', 'photo_zoom'], $complete), 'The full export excludes photos and framing');
$check(!in_array('photo_path', player_roster_csv_selected_fields('rendimiento'), true), 'The performance preset omits photo settings');
$custom = player_roster_csv_selected_fields('personalizado', ['technique', 'unknown', 'position_2', 'technique', 'photo_path', 'photo_zoom', ['nested']]);
$check($custom === ['name', 'position_2', 'technique'], 'Custom selection is ordered and rejects unsupported fields');
$stream = fopen('php://temp', 'w+b');
player_roster_csv_write($stream, [$players[0]], $custom);
rewind($stream);
fread($stream, 3);
$check(fgetcsv($stream, 0, ';', '"', '') === ['Jugador', 'Pos. 2', 'Tecnica'], 'Custom export header includes only selected fields');
$check(fgetcsv($stream, 0, ';', '"', '') === ['Cris Podestá', 'MED', (string) player_rating_gen(player_effective_stat($players[0], 'technique'))], 'Custom export uses the same attribute scale as the editor');
fclose($stream);

$edited = player_roster_csv_read("Jugador,Pos. 1,Media 1,Pos. 2,Media 2\r\nCris Podestá,DEF,81,MED,72\r\nAle Cuervo,LAT,70,MED,68\r\nGuille,ARQ,84,,\r\n");
$plan = player_roster_csv_plan($edited, $players);
$check(count($plan) === 4, 'Update, reactivate, create and deactivate');
$check($plan[0]['id'] === 7 && !isset($plan[0]['values']['positions']) && json_decode($plan[0]['values']['position_gen'], true) === ['DEF' => 81, 'MED' => 72], 'Preserve ID and existing third position when editing GEN');
$check($plan[1]['id'] === 9 && $plan[1]['values']['active'] === 1, 'Reactivate an existing ID');
$check($plan[2]['id'] === null && $plan[3]['id'] === 8 && $plan[3]['values']['active'] === 0, 'Add a new name and keep omitted ID inactive');
$check(player_rating_gen(player_position_rating($players[0], 'MED')) === 73, 'PHP uses the imported GEN without discounting it twice');

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE players (id INTEGER PRIMARY KEY, name TEXT, positions TEXT, skill REAL, active INTEGER, position_gen TEXT, photo_path TEXT)');
$seed = $pdo->prepare('INSERT INTO players VALUES (?, ?, ?, ?, ?, ?, ?)');
foreach ($players as $player) $seed->execute([...array_values($player), 'existing-photo.png']);
$pdo->beginTransaction();
player_roster_csv_apply($pdo, $plan);
$pdo->commit();
$stored = $pdo->query('SELECT * FROM players ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$check(array_map('intval', array_column($stored, 'id')) === [7, 8, 9, 10], 'Replacement preserves the original player IDs');
$check(array_map('intval', array_column($stored, 'active')) === [1, 0, 1, 1], 'Replacement applies additions and deactivation');
$check($stored[0]['photo_path'] === 'existing-photo.png' && player_roster_csv_columns($stored[0]) === ['Cris Podestá', 'DEF', 81, 'MED', 72], 'Stored row retains profile data and exports the edited GEN');

foreach (['1', 'rendimiento', 'completo', 'personalizado'] as $format) {
    $stream = fopen('php://temp', 'w+b');
    player_roster_csv_write($stream, $players, player_roster_csv_selected_fields($format, ['gen_2', 'technique', 'photo_zoom']));
    rewind($stream);
    $roundTrip = player_roster_csv_read(stream_get_contents($stream));
    fclose($stream);
    $check(player_roster_csv_plan($roundTrip, $players, false) === [], "Unmodified {$format} export imports without changes");
}

$partial = player_roster_csv_read("Jugador;Media 2;Tecnica;Zoom de foto\nCris Podestá;76;80;115\n");
$partialPlan = player_roster_csv_plan($partial, $stored, false);
$check(count($partialPlan) === 1 && (int) $partialPlan[0]['id'] === 7, 'Only change the selected player');
$check(!isset($partialPlan[0]['values']['active'], $partialPlan[0]['values']['positions'], $partialPlan[0]['values']['photo_path']), 'Do not change omitted columns');
foreach (['technique', 'photo_zoom'] as $column) $pdo->exec("ALTER TABLE players ADD COLUMN {$column} REAL");
$pdo->beginTransaction();
player_roster_csv_apply($pdo, $partialPlan);
$pdo->commit();
$updated = $pdo->query('SELECT * FROM players WHERE id = 7')->fetch(PDO::FETCH_ASSOC);
$check(player_rating_gen(player_effective_stat($updated, 'technique')) === 80 && (int) $updated['photo_zoom'] === 115, 'Save attributes and photo settings');
$check(player_roster_csv_columns($updated)[4] === 76, 'Update a secondary media without requiring the position column');

try {
    player_roster_csv_read("Jugador;Tecnica;Zoom de foto\nCris Podestá;150;35\nAle Cuervo;texto;100\n");
    throw new RuntimeException('Accepted invalid fields');
} catch (PlayerRosterCsvErrors $exception) {
    $check(count($exception->errors) === 3, 'Collect every invalid field across multiple rows');
    $check(strpos($exception->errors[0], 'Fila 2 · Tecnica') === 0 && strpos($exception->errors[1], 'Fila 2 · Zoom de foto') === 0
        && strpos($exception->errors[2], 'Fila 3 · Tecnica') === 0, 'Validation identifies the exact row and header');
}
try {
    player_roster_csv_plan(player_roster_csv_read("Jugador;Regularidad\nJugador nuevo;78\n"), $players, false);
    throw new RuntimeException('Accepted a new player without the required columns');
} catch (PlayerRosterCsvErrors $exception) {
    $check(count($exception->errors) === 2, 'Require position and GEN for new profiles');
}

foreach ([
    "A;DEF;80;MED;",
    "A;DEF;100;;",
    "A;DEF;80;DEF;77",
    "A;DEF;80;;\n a ;MED;75;;",
] as $invalid) {
    try {
        player_roster_csv_read(implode(';', PLAYER_ROSTER_CSV_HEADER) . "\n" . $invalid);
        throw new RuntimeException('Accepted invalid CSV: ' . $invalid);
    } catch (InvalidArgumentException) {
        // A rejected upload cannot reach confirmation.
    }
}
echo "OK player CSV export, positional GEN, validation and replacement plan\n";
