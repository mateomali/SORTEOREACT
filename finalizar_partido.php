<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/lib/repository.php';
require_once __DIR__ . '/lib/awards.php';
require_once __DIR__ . '/lib/schema.php';
require_once __DIR__ . '/lib/match_goals.php';
require_once __DIR__ . '/lib/draw_pots.php';
require_once __DIR__ . '/lib/draw_separations.php';
require_once __DIR__ . '/lib/round_robin_standings.php';
require_once __DIR__ . '/lib/admin_config.php';

$isRoundRobinAjaxRequest = $_SERVER['REQUEST_METHOD'] === 'POST'
    && (string) ($_POST['ajax'] ?? '') === '1'
    && in_array((string) ($_POST['action'] ?? ''), ['save_round_robin_scores', 'calculate_round_robin_winner', 'finalize_round_robin_date'], true);

function finish_json_response(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

// New dates use the live fixture for score operations; legacy dates keep their editor.
require_once __DIR__ . '/lib/live_match_repository.php';
$directResultMode = (string) ($_POST['direct_result'] ?? $_GET['direct_result'] ?? '') === '1';
if (is_admin() || is_directivo()) {
    ensure_control_schema();
    ensure_draw_pots_schema();
    ensure_live_match_schema();
    $liveMatchId = (int) ($_POST['match_id'] ?? $_GET['match_id'] ?? 0);
    $liveMatch = $liveMatchId > 0 ? repo_match_by_id($liveMatchId) : null;
    $usesLiveFixture = $liveMatch && in_array((int) $liveMatch['num_teams'], [2, 3, 4], true) && ((int) $liveMatch['num_teams'] === 2 || !empty($liveMatch['dynamic_fixture']) || $liveMatch['status'] === 'finalizado');
    $scoreActions = ['save_result', 'save_score', 'save_round_robin_scores', 'calculate_round_robin_winner', 'finalize_round_robin_date'];
    $isScorePost = $_SERVER['REQUEST_METHOD'] === 'POST' && in_array((string) ($_POST['action'] ?? ''), $scoreActions, true);
    $isDirectScorePost = $directResultMode && ($_POST['action'] ?? '') === 'save_score';
    if ($usesLiveFixture && !$isDirectScorePost && ($isScorePost || ($_SERVER['REQUEST_METHOD'] === 'GET' && !$directResultMode && !isset($_GET['edit_formations']) && !isset($_GET['edit_details'])))) {
        if ((string) ($_POST['ajax'] ?? '') === '1') finish_json_response(['ok' => false, 'message' => 'Esta fecha usa Partidos en vivo. Abrí el marcador para registrar los resultados.'], 422);
        redirect('partidos_en_vivo.php?match_id=' . $liveMatchId);
    }
}

if (!is_admin()) {
    if ($isRoundRobinAjaxRequest) {
        finish_json_response(['ok' => false, 'message' => 'La sesion admin vencio. Vuelve a ingresar y reintenta.'], 401);
    }
    require_admin();
}

try {
    $pdo = db();
    ensure_control_schema();
    ensure_match_awards_schema();
    ensure_round_robin_results_schema();
    ensure_round_robin_settings_schema();
} catch (Throwable $e) {
    if ($isRoundRobinAjaxRequest) {
        finish_json_response(['ok' => false, 'message' => 'No se pudo preparar la base de datos: ' . $e->getMessage()], 500);
    }
    throw $e;
}

// Publication is a prerequisite, including direct POST requests.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array((string) ($_POST['action'] ?? ''), ['save_result', 'save_score', 'finalize_round_robin_date'], true)) {
    $publicationMatch = repo_match_by_id((int) ($_POST['match_id'] ?? 0));
    if ($publicationMatch && !repo_match_teams_are_public($publicationMatch)) {
        $message = 'Primero publica la fecha para poder finalizarla.';
        if ((string) ($_POST['ajax'] ?? '') === '1') finish_json_response(['ok' => false, 'message' => $message], 422);
        flash('error', $message);
        redirect('encuentros.php');
    }
}

$matchId = isset($_GET['match_id']) ? (int) $_GET['match_id'] : 0;
$detailFormError = '';
$forceEditDetails = false;
$postedTeamGoalsData = [];
$postedGoalsData = [];
$postedRatingData = [];
$postedAwardData = [];

function valuations_locked_after_deadline(array $match): bool
{
    if ((string) ($match['status'] ?? '') !== 'finalizado') {
        return false;
    }

    $finalizedAt = trim((string) ($match['finalized_at'] ?? ''));
    if ($finalizedAt === '') {
        $finalizedAt = trim((string) ($match['updated_at'] ?? $match['match_date'] ?? ''));
    }
    $finalizedTimestamp = strtotime($finalizedAt);
    if ($finalizedTimestamp === false) {
        return false;
    }

    return time() >= ($finalizedTimestamp + (7 * 24 * 60 * 60));
}

function build_match_share_summary(array $match, array $matchTeams, array $teamLabels, array $groupedTeams, array $awardDefinitions, array $savedAwards): string
{
    $title = (string) ($match['title'] ?: ('Fecha #' . $match['id']));
    $date = date('d/m/Y H:i', strtotime((string) $match['match_date']));
    $teamGoals = [];
    foreach ($matchTeams as $team) {
        $teamGoals[(int) $team['team_number']] = (int) ($team['goals'] ?? 0);
    }
    ksort($teamGoals);

    $scoreParts = [];
    foreach ($teamGoals as $teamNumber => $goals) {
        $scoreParts[] = ($teamLabels[$teamNumber] ?? ('Equipo ' . $teamNumber)) . ' ' . $goals;
    }

    $awardsByPlayer = [];
    foreach (award_flatten_rows($savedAwards) as $awardRow) {
        $code = (string) $awardRow['award_code'];
        $playerId = (int) ($awardRow['player_id'] ?? 0);
        if ($playerId <= 0 || !isset($awardDefinitions[$code])) {
            continue;
        }
        $awardsByPlayer[$playerId][] = [
            'icon' => (string) $awardDefinitions[$code]['icon'],
            'label' => (string) $awardDefinitions[$code]['label'] . ((int) ($awardRow['recipient_count'] ?? 1) > 1 ? ' (' . award_position_label((int) $awardRow['award_position']) . ')' : ''),
            'name' => (string) ($awardRow['name'] ?? ''),
        ];
    }

    $lines = [
        APP_NAME . ' - ' . $title,
        $date,
        '',
        'Resultado',
        implode(' - ', $scoreParts),
        '',
    ];

    foreach ($groupedTeams as $teamNumber => $positionLines) {
        $lines[] = (string) ($teamLabels[(int) $teamNumber] ?? ('Equipo ' . (int) $teamNumber));
        foreach (array_keys($positionLines) as $line) {
            foreach ($positionLines[$line] as $player) {
                $playerParts = ['- ' . (string) $player['name'] . (!empty($player['is_substitute']) ? ' (suplente)' : '')];
                $goals = (int) ($player['goals'] ?? 0);
                if ($goals > 0) {
                    $playerParts[] = $goals . ' ' . ($goals === 1 ? 'gol' : 'goles');
                }
                if ($player['rating'] !== null && $player['rating'] !== '') {
                    $playerParts[] = number_format((float) $player['rating'], 1) . ' pts';
                }
                foreach ($awardsByPlayer[(int) $player['id']] ?? [] as $award) {
                    $playerParts[] = $award['icon'] . ' ' . $award['label'];
                }
                $lines[] = implode(' | ', $playerParts);
            }
        }
        $lines[] = '';
    }

    if ($savedAwards) {
        $lines[] = 'Premios';
        foreach (award_flatten_rows($savedAwards) as $awardRow) {
            $code = (string) $awardRow['award_code'];
            if (!isset($awardDefinitions[$code])) {
                continue;
            }
            $lines[] = (string) $awardDefinitions[$code]['icon'] . ' ' . (string) $awardDefinitions[$code]['label'] . ': ' . (string) $awardRow['name'] . ((int) ($awardRow['recipient_count'] ?? 1) > 1 ? ' (' . award_position_label((int) $awardRow['award_position']) . ')' : '');
        }
    }

    return trim(implode("\n", $lines));
}

function finish_shirt_options(): array
{
    return ['ROSA', 'AZUL', 'NARANJA', 'NEGRO', 'VERDE', 'CAMISADO', 'DESCAMISADO'];
}

function finish_default_team_shirt(int $teamNumber): string
{
    $defaults = [1 => 'ROSA', 2 => 'AZUL', 3 => 'NARANJA', 4 => 'NEGRO', 5 => 'VERDE'];
    return $defaults[$teamNumber] ?? 'CAMISADO';
}

function finish_normalize_shirt(mixed $value, int $teamNumber): string
{
    $shirt = strtoupper(trim((string) $value));
    return in_array($shirt, finish_shirt_options(), true) ? $shirt : finish_default_team_shirt($teamNumber);
}

function finish_player_position(array $player): string
{
    $position = strtoupper(trim((string) ($player['assigned_position'] ?? '')));
    if (in_array($position, allowed_positions(), true)) {
        return $position;
    }
    return player_primary_position($player);
}

function finish_formation_name_from_counts(array $counts): string
{
    return implode('-', [
        (int) ($counts['DEF'] ?? 0) + (int) ($counts['LAT'] ?? 0),
        (int) ($counts['MED'] ?? 0),
        (int) ($counts['DEL'] ?? 0),
    ]);
}

function finish_save_match_formations(int $matchId, array $participants, array $teams, array $teamColorData, array $teamAssignments, array $positionAssignments, array $substituteAssignments = [], ?array $separatedPairs = null): void
{
    $teamNumbers = array_map(static fn(array $team): int => (int) $team['team_number'], $teams);
    $teamNumberSet = array_flip($teamNumbers);
    $allowedPositions = allowed_positions();
    $formationRows = [];

    foreach ($participants as $player) {
        if ($player['team_number'] === null) {
            continue;
        }
        $playerId = (int) $player['id'];
        $teamNumber = (int) ($teamAssignments[$playerId] ?? $player['team_number']);
        if (!isset($teamNumberSet[$teamNumber])) {
            throw new RuntimeException('Hay una asignacion de equipo invalida.');
        }
        $position = strtoupper(trim((string) ($positionAssignments[$playerId] ?? finish_player_position($player))));
        if (!in_array($position, $allowedPositions, true)) {
            throw new RuntimeException('Hay una posicion invalida en la formacion.');
        }
        $ratingPlayer = $player;
        $availabilityFactor = max(1, min(100, (int) ($player['availability_percent'] ?? 100))) / 100;
        if ($availabilityFactor < 1) {
            foreach (['skill', 'technique', 'pass_vision', 'rhythm', 'stamina', 'defense_physical', 'attack', 'teamwork', 'mentality', 'regularity', 'goalkeeper_skill'] as $field) {
                if (array_key_exists($field, $ratingPlayer)) $ratingPlayer[$field] = normalize_player_stat((float) $ratingPlayer[$field] * $availabilityFactor, 1.0);
            }
        }
        $formationRows[] = [
            'id' => $playerId,
            'team_number' => $teamNumber,
            'position' => $position,
            'is_substitute' => (int) ($substituteAssignments[$playerId] ?? $player['is_substitute'] ?? 0) === 1 ? 1 : 0,
            'skill' => player_position_rating($ratingPlayer, $position),
        ];
    }

    if (!$formationRows) {
        throw new RuntimeException('No hay jugadores asignados para guardar la formacion.');
    }

    $substituteLimit = draw_team_substitute_limit();
    $savedBenchCounts = repo_match_substitute_counts($matchId);
    foreach ($teamNumbers as $teamNumber) {
        $starters = array_filter($formationRows, static fn(array $row): bool => (int) $row['team_number'] === $teamNumber && empty($row['is_substitute']));
        if (!$starters || count(array_filter($starters, static fn(array $row): bool => $row['position'] === 'ARQ')) !== 1) {
            throw new RuntimeException('Cada cancha necesita jugadores y exactamente un arquero.');
        }
        $counts = array_count_values(array_column($starters, 'position'));
        if (($counts['DEF'] ?? 0) + ($counts['LAT'] ?? 0) < 2 || ($counts['MED'] ?? 0) < 1 || ($counts['DEL'] ?? 0) < 1) {
            throw new RuntimeException('Cada equipo necesita al menos 2 en defensa, 1 en medio y 1 en ataque.');
        }
        $substitutes = count(array_filter($formationRows, static fn(array $row): bool => $row['team_number'] === $teamNumber && !empty($row['is_substitute'])));
        if ($substitutes > max($substituteLimit, $savedBenchCounts[$teamNumber] ?? 0)) {
            throw new RuntimeException(sprintf('El máximo es de %d suplentes por equipo.', $substituteLimit));
        }
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $lineOrder = [];
        $lineupOrder = [];
        $updateAssignment = $pdo->prepare(
            'UPDATE match_players
             SET team_number = :team_number, assigned_position = :assigned_position, is_goalkeeper = :is_goalkeeper,
                 is_substitute = :is_substitute, lineup_order = :lineup_order, formation_line_order = :formation_line_order
             WHERE match_id = :mid AND player_id = :pid'
        );
        foreach ($formationRows as $row) {
            $teamNumber = (int) $row['team_number'];
            $position = (string) $row['position'];
            $lineOrder[$teamNumber] = $lineOrder[$teamNumber] ?? array_fill_keys(player_formation_lines(), 0);
            $lineupOrder[$teamNumber] = ($lineupOrder[$teamNumber] ?? 0) + 1;
            $lineOrder[$teamNumber][$position]++;
            $updateAssignment->execute([
                'mid' => $matchId,
                'pid' => (int) $row['id'],
                'team_number' => $teamNumber,
                'assigned_position' => $position,
                'is_substitute' => (int) $row['is_substitute'],
                'is_goalkeeper' => empty($row['is_substitute']) && $position === 'ARQ' ? 1 : 0,
                'lineup_order' => $lineupOrder[$teamNumber],
                'formation_line_order' => $lineOrder[$teamNumber][$position],
            ]);
        }

        $updateTeamFormation = $pdo->prepare(
            'UPDATE match_teams
             SET color_name = :color_name, total_skill = :total_skill, formation_name = :formation_name, formation_data = :formation_data, updated_at = NOW()
             WHERE match_id = :mid AND team_number = :team_number'
        );
        foreach ($teamNumbers as $teamNumber) {
            $teamRows = array_values(array_filter($formationRows, static fn(array $row): bool => (int) $row['team_number'] === (int) $teamNumber));
            $counts = array_fill_keys(player_formation_lines(), 0);
            $totalSkill = 0.0;
            foreach ($teamRows as $row) {
                if (!empty($row['is_substitute'])) continue;
                $counts[(string) $row['position']]++;
                $totalSkill += (float) $row['skill'];
            }
            $updateTeamFormation->execute([
                'mid' => $matchId,
                'team_number' => $teamNumber,
                'color_name' => finish_normalize_shirt($teamColorData[$teamNumber] ?? '', $teamNumber),
                'total_skill' => $totalSkill,
                'formation_name' => finish_formation_name_from_counts($counts),
                'formation_data' => json_encode(array_map(static fn(array $row): array => [
                    'id' => (int) $row['id'],
                    'position' => (string) $row['position'],
                ], $teamRows), JSON_UNESCAPED_UNICODE),
            ]);
        }

        if ($separatedPairs !== null) {
            $stmt = $pdo->prepare('SELECT draw_audit_snapshot FROM matches WHERE id = ? FOR UPDATE');
            $stmt->execute([$matchId]);
            $audit = json_decode((string) ($stmt->fetchColumn() ?: '{}'), true);
            if (!is_array($audit)) $audit = [];
            if (!is_array($audit['criteria'] ?? null)) $audit['criteria'] = [];
            $audit['criteria']['separated_pairs'] = $separatedPairs;
    db()->prepare("UPDATE matches SET draw_preparation_json = JSON_SET(COALESCE(draw_preparation_json, '{}'), '$.separated_pairs', JSON_EXTRACT(?, '$')) WHERE id = ?")->execute([json_encode($separatedPairs), $matchId]);
            $pdo->prepare('UPDATE matches SET draw_audit_snapshot = ? WHERE id = ?')->execute([json_encode($audit, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $matchId]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function finish_save_team_goals(int $matchId, array $teams, array $teamGoalsData): void
{
    $saveTeamGoals = db()->prepare(
        'UPDATE match_teams
         SET goals = :goals, updated_at = NOW()
         WHERE match_id = :mid AND team_number = :team_number'
    );
    $verifyTeamGoals = db()->prepare(
        'SELECT goals
         FROM match_teams
         WHERE match_id = :mid AND team_number = :team_number
         LIMIT 1'
    );

    foreach ($teams as $team) {
        $teamNumber = (int) ($team['team_number'] ?? 0);
        if ($teamNumber <= 0) {
            throw new RuntimeException('Hay un equipo invalido en la fecha.');
        }
        if (!array_key_exists($teamNumber, $teamGoalsData) && !array_key_exists((string) $teamNumber, $teamGoalsData)) {
            throw new RuntimeException('Falta el resultado del equipo ' . $teamNumber . '.');
        }

        $goals = max(0, (int) ($teamGoalsData[$teamNumber] ?? $teamGoalsData[(string) $teamNumber] ?? 0));
        $saveTeamGoals->execute([
            'mid' => $matchId,
            'team_number' => $teamNumber,
            'goals' => $goals,
        ]);

        $verifyTeamGoals->execute([
            'mid' => $matchId,
            'team_number' => $teamNumber,
        ]);
        $savedGoals = $verifyTeamGoals->fetchColumn();
        if ($savedGoals === false || (int) $savedGoals !== $goals) {
            throw new RuntimeException('No se pudo guardar el resultado del equipo ' . $teamNumber . '.');
        }
    }
}

function ensure_round_robin_results_schema(): void
{
    $pdo = db();
    if (schema_table_exists($pdo, 'match_round_robin_results')) {
        return;
    }
    $pdo->exec(
        "CREATE TABLE match_round_robin_results (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            match_id INT UNSIGNED NOT NULL,
            home_team_number TINYINT UNSIGNED NOT NULL,
            away_team_number TINYINT UNSIGNED NOT NULL,
            leg TINYINT UNSIGNED NOT NULL,
            home_goals SMALLINT UNSIGNED NULL,
            away_goals SMALLINT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_round_robin_fixture (match_id, home_team_number, away_team_number, leg),
            INDEX idx_round_robin_match (match_id),
            CONSTRAINT fk_round_robin_match
              FOREIGN KEY (match_id) REFERENCES matches(id)
              ON DELETE CASCADE ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

function ensure_round_robin_settings_schema(): void
{
    $pdo = db();
    if (!schema_column_exists($pdo, 'matches', 'round_robin_legs')) {
        $pdo->exec('ALTER TABLE matches ADD COLUMN round_robin_legs TINYINT UNSIGNED NOT NULL DEFAULT 2 AFTER result_notes');
    }
}

function repo_round_robin_results(int $matchId): array
{
    $stmt = db()->prepare(
        'SELECT *
         FROM match_round_robin_results
         WHERE match_id = :mid
         ORDER BY leg ASC, home_team_number ASC, away_team_number ASC'
    );
    $stmt->execute(['mid' => $matchId]);
    $rows = [];
    foreach ($stmt->fetchAll() as $row) {
        $rows[round_robin_result_key((int) $row['home_team_number'], (int) $row['away_team_number'], (int) $row['leg'])] = $row;
    }
    return $rows;
}

function finish_team_color_from_label(string $label): string
{
    if (preg_match('/\(([^)]+)\)\s*$/i', $label, $matches) !== 1) {
        return '';
    }

    $color = mb_strtoupper(trim($matches[1]), 'UTF-8');
    $knownColors = ['ROSA', 'AZUL', 'VERDE', 'NEGRO', 'NARANJA', 'CAMISADO', 'DESCAMISADO'];
    return in_array($color, $knownColors, true) ? $color : '';
}

function finish_team_heart_color(string $color): string
{
    return match ($color) {
        'ROSA' => '#ec4899',
        'AZUL' => '#2563eb',
        'VERDE' => '#16a34a',
        'NEGRO' => '#111827',
        'NARANJA' => '#f97316',
        'CAMISADO' => '#f8fafc',
        'DESCAMISADO' => '#d6d3d1',
        default => '#047857',
    };
}

function finish_render_team_label(string $label): string
{
    $color = finish_team_color_from_label($label);
    if ($color === '') {
        return h($label);
    }

    $name = trim((string) preg_replace('/\s*\([^)]+\)\s*$/', '', $label));
    if ($name === '') {
        $name = 'Equipo';
    }
    $heartColor = finish_team_heart_color($color);
    return '<span class="team-label-with-heart" title="' . h($label) . '">' .
        '<span>' . h($name) . '</span>' .
        '<svg class="team-heart-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="' . h($heartColor) . '" style="--team-heart-fill: ' . h($heartColor) . '">' .
        '<path fill="' . h($heartColor) . '" style="fill: var(--team-heart-fill, ' . h($heartColor) . ')" d="M8.2 3.5 12 5.1l3.8-1.6 4.2 3.1-2.2 3.5-1.6-.8V20H7.8V9.3l-1.6.8L4 6.6l4.2-3.1Z" />' .
        '</svg>' .
        '</span>';
}

function parse_round_robin_post_scores(array $fixtures, array $scoreData, bool $requireComplete): array
{
    $scores = [];
    foreach ($fixtures as $fixture) {
        $home = (int) $fixture['home'];
        $away = (int) $fixture['away'];
        $leg = (int) $fixture['leg'];
        $key = round_robin_result_key($home, $away, $leg);
        $homeRaw = $scoreData[$key]['home'] ?? '';
        $awayRaw = $scoreData[$key]['away'] ?? '';
        $homeBlank = trim((string) $homeRaw) === '';
        $awayBlank = trim((string) $awayRaw) === '';

        if ($homeBlank || $awayBlank) {
            if ($requireComplete) {
                throw new RuntimeException('Completa todos los cruces antes de calcular el ganador definitivo.');
            }
            if ($homeBlank !== $awayBlank) {
                throw new RuntimeException('Cada cruce parcial debe tener goles para local y visitante.');
            }
            $scores[$key] = ['home' => null, 'away' => null];
            continue;
        }

        $scores[$key] = [
            'home' => max(0, (int) $homeRaw),
            'away' => max(0, (int) $awayRaw),
        ];
    }
    return $scores;
}

function save_round_robin_results(int $matchId, array $fixtures, array $scores): void
{
    $stmt = db()->prepare(
        'INSERT INTO match_round_robin_results (match_id, home_team_number, away_team_number, leg, home_goals, away_goals)
         VALUES (:mid, :home_team, :away_team, :leg, :home_goals, :away_goals)
         ON DUPLICATE KEY UPDATE
           home_goals = VALUES(home_goals),
           away_goals = VALUES(away_goals),
           updated_at = CURRENT_TIMESTAMP'
    );

    foreach ($fixtures as $fixture) {
        $home = (int) $fixture['home'];
        $away = (int) $fixture['away'];
        $leg = (int) $fixture['leg'];
        $score = $scores[round_robin_result_key($home, $away, $leg)] ?? ['home' => null, 'away' => null];
        $stmt->execute([
            'mid' => $matchId,
            'home_team' => $home,
            'away_team' => $away,
            'leg' => $leg,
            'home_goals' => $score['home'],
            'away_goals' => $score['away'],
        ]);
    }
}

function render_round_robin_standings_table(array $roundRobinTable, array $teamLabels): string
{
    ob_start();
    ?>
    <div class="table-wrap mt-3" data-round-robin-standings-wrap>
      <table class="finish-table round-robin-standings">
        <thead>
          <tr>
            <th>Equipo</th>
            <th>Pts</th>
            <th>PJ</th>
            <th>G</th>
            <th>E</th>
            <th>P</th>
            <th>GF</th>
            <th>GC</th>
            <th>DG</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($roundRobinTable as $standing): ?>
            <?php $standingTeam = (int) $standing['team_number']; ?>
            <tr>
              <td data-label="Equipo" class="round-robin-standing-team"><strong><?= finish_render_team_label($teamLabels[$standingTeam] ?? ('Equipo ' . $standingTeam)) ?></strong></td>
              <td data-label="Pts"><?= h((string) $standing['points']) ?></td>
              <td data-label="PJ"><?= h((string) $standing['played']) ?></td>
              <td data-label="G"><?= h((string) $standing['won']) ?></td>
              <td data-label="E"><?= h((string) $standing['drawn']) ?></td>
              <td data-label="P"><?= h((string) $standing['lost']) ?></td>
              <td data-label="GF"><?= h((string) $standing['gf']) ?></td>
              <td data-label="GC"><?= h((string) $standing['ga']) ?></td>
              <td data-label="DG"><?= h((string) $standing['gd']) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php
    return (string) ob_get_clean();
}

function render_round_robin_winner_panel(array $winner, array $teamLabels): string
{
    $teamNumber = (int) ($winner['team_number'] ?? 0);
    $label = $teamLabels[$teamNumber] ?? ('Equipo ' . $teamNumber);
    $points = (int) ($winner['points'] ?? 0);
    ob_start();
    ?>
    <div class="round-robin-winner-panel" role="status" data-round-robin-winner-panel>
      <span>GANADOR</span>
      <strong><?= finish_render_team_label($label) ?></strong>
      <small><?= h((string) $points) ?> <?= $points === 1 ? 'punto' : 'puntos' ?></small>
    </div>
    <?php
    return (string) ob_get_clean();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_formations') {
    $matchId = (int) ($_POST['match_id'] ?? 0);
    $match = $matchId > 0 ? repo_match_by_id($matchId) : null;
    if (!$match) {
        flash('error', 'Fecha invalida.');
        redirect('finalizar_partido.php');
    }
    if (!in_array((string) $match['status'], ['sorteado', 'finalizado'], true)) {
        flash('error', 'Solo se pueden editar formaciones de una fecha con equipos ya formados.');
        redirect('finalizar_partido.php?match_id=' . $matchId);
    }

    $participants = repo_match_participants($matchId);
    $teams = repo_match_teams($matchId);
    $assignedCount = 0;
    foreach ($participants as $player) {
        if ($player['team_number'] !== null) {
            $assignedCount++;
        }
    }
    if (!$participants || $assignedCount !== count($participants) || count($teams) !== (int) $match['num_teams']) {
        flash('error', 'La fecha no tiene todos los jugadores asignados a equipos.');
        redirect('finalizar_partido.php?match_id=' . $matchId);
    }

    $teamColorData = is_array($_POST['team_color'] ?? null) ? $_POST['team_color'] : [];
    $teamAssignments = is_array($_POST['player_team'] ?? null) ? $_POST['player_team'] : [];
    $positionAssignments = is_array($_POST['player_position'] ?? null) ? $_POST['player_position'] : [];

    try {
        $drawPots = json_decode((string) ($match['draw_pots_json'] ?? 'null'), true);
        $separatedPairs = isset($_POST['separated_pairs'])
            ? draw_separations_validate(json_decode((string) $_POST['separated_pairs'], true, 512, JSON_THROW_ON_ERROR))
            : draw_separations_from_match($match);
        draw_separations_assert_registered($separatedPairs);
        $teamByPlayer = [];
        foreach ($participants as $player) $teamByPlayer[(int) $player['id']] = (int) ($teamAssignments[$player['id']] ?? $player['team_number'] ?? 0);
        draw_separations_assert($separatedPairs, $teamByPlayer);
        if (is_array($drawPots) && !draw_pots_pairs_separated($participants, $teamAssignments, $drawPots)) {
            throw new RuntimeException('Los dos jugadores de un pote deben quedar en equipos distintos.');
        }
        finish_save_match_formations($matchId, $participants, $teams, $teamColorData, $teamAssignments, $positionAssignments, is_array($_POST['player_substitute'] ?? null) ? $_POST['player_substitute'] : [], $separatedPairs);
        if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => true]);
            exit;
        }
        flash('success', 'Formaciones y camisetas guardadas.');
    } catch (Throwable $e) {
        if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
            http_response_code(422);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
            exit;
        }
        flash('error', 'No se pudieron guardar las formaciones: ' . $e->getMessage());
    }
    redirect('finalizar_partido.php?match_id=' . $matchId . '&edit_formations=1&formation_saved=1#formaciones');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_result') {
    $matchId = (int) ($_POST['match_id'] ?? 0);
    $teamGoalsData = $_POST['team_goals'] ?? [];
    $goalsData = $_POST['goals'] ?? [];
    $ratingData = $_POST['rating'] ?? [];
    $awardData = $_POST['awards'] ?? [];
    $postedTeamGoalsData = is_array($teamGoalsData) ? $teamGoalsData : [];
    $postedGoalsData = is_array($goalsData) ? $goalsData : [];
    $postedRatingData = is_array($ratingData) ? $ratingData : [];
    $postedAwardData = is_array($awardData) ? $awardData : [];

    $match = $matchId > 0 ? repo_match_by_id($matchId) : null;
    if (!$match) {
        flash('error', 'Fecha invalida.');
        redirect('finalizar_partido.php');
    }
    if (!in_array((string) $match['status'], ['sorteado', 'finalizado'], true)) {
        flash('error', 'Solo se puede finalizar una fecha con equipos ya sorteados o capitanes completos.');
        redirect('finalizar_partido.php?match_id=' . $matchId . '&edit_details=1#valoraciones');
    }
    if (valuations_locked_after_deadline($match)) {
        flash('error', 'Las valoraciones ya no se pueden editar porque pasaron mas de 7 dias desde la finalizacion de la fecha.');
        redirect('finalizar_partido.php?match_id=' . $matchId);
    }

    $resultValuationMode = match_valuation_mode($match);
    $resultIncludesRatings = match_valuation_includes_ratings($resultValuationMode);
    $resultIncludesAwards = match_valuation_includes_awards($resultValuationMode);

    $participants = repo_match_participants($matchId);
    // Valuations reuse the scorers saved with the score; there is one goals editor.
    if (!array_key_exists('goals', $_POST)) {
        $goalsData = [];
        foreach ($participants as $player) {
            $goalsData[(int) $player['id']] = (int) ($player['goals'] ?? 0);
        }
        $postedGoalsData = $goalsData;
    }
    $assignedCount = 0;
    $teamsSeen = [];
    foreach ($participants as $p) {
        if ($p['team_number'] !== null) {
            $assignedCount++;
            $teamsSeen[(int) $p['team_number']] = true;
        }
    }
    if (!$participants || $assignedCount !== count($participants) || count($teamsSeen) !== (int) $match['num_teams']) {
        flash('error', 'La fecha no tiene todos los jugadores asignados a equipos.');
        redirect('finalizar_partido.php?match_id=' . $matchId);
    }

    $teams = repo_match_teams($matchId);
    if (count($teams) !== (int) $match['num_teams']) {
        flash('error', 'Faltan datos de equipos. Vuelve a generar el sorteo o completa capitanes.');
        redirect('finalizar_partido.php?match_id=' . $matchId);
    }
    foreach ($teams as $team) {
        $teamNumber = (int) $team['team_number'];
        if (!isset($teamGoalsData[$teamNumber]) || trim((string) $teamGoalsData[$teamNumber]) === '') {
            flash('error', 'Primero carga el resultado de la fecha.');
            redirect('finalizar_partido.php?match_id=' . $matchId);
        }
    }

    $expectedTeamGoals = [];
    foreach ($teams as $team) {
        $teamNumber = (int) $team['team_number'];
        $expectedTeamGoals[$teamNumber] = max(0, (int) ($teamGoalsData[$teamNumber] ?? 0));
    }

    $playerGoalsByTeam = [];
    foreach ($participants as $player) {
        if ($player['team_number'] === null) {
            continue;
        }
        $teamNumber = (int) $player['team_number'];
        $pid = (int) $player['id'];
        $playerGoalsByTeam[$teamNumber] = ($playerGoalsByTeam[$teamNumber] ?? 0) + max(0, (int) ($goalsData[$pid] ?? 0));
    }

    foreach ($expectedTeamGoals as $teamNumber => $expectedGoals) {
        $loadedGoals = (int) ($playerGoalsByTeam[$teamNumber] ?? 0);
        if ($loadedGoals !== $expectedGoals) {
            $matchTeams = repo_match_teams($matchId);
            $teamLabels = repo_match_team_labels($match, $matchTeams);
            $teamLabel = $teamLabels[$teamNumber] ?? ('Equipo ' . $teamNumber);
            $diff = $expectedGoals - $loadedGoals;
            $detail = $diff > 0
                ? 'faltan ' . $diff . ' gol' . ($diff === 1 ? '' : 'es')
                : 'sobran ' . abs($diff) . ' gol' . (abs($diff) === 1 ? '' : 'es');
            $detailFormError = "{$teamLabel}: el resultado indica {$expectedGoals} goles y los jugadores suman {$loadedGoals}; {$detail}. Corrige los goles por jugador antes de guardar.";
            $forceEditDetails = true;
            break;
        }
    }

    if ($detailFormError === '') {
        try {
            match_validate_scorers($participants, $postedTeamGoalsData, $postedGoalsData);
        } catch (RuntimeException $e) {
            $detailFormError = $e->getMessage();
            $forceEditDetails = true;
        }
    }

    if ($detailFormError === '') {
        $pdo->beginTransaction();
        try {
            finish_save_team_goals($matchId, $teams, is_array($teamGoalsData) ? $teamGoalsData : []);

            $upd = $resultIncludesRatings
                ? $pdo->prepare(
                    'UPDATE match_players
                     SET goals = :goals, rating = :rating
                     WHERE match_id = :mid AND player_id = :pid'
                )
                : $pdo->prepare(
                    'UPDATE match_players
                     SET goals = :goals
                     WHERE match_id = :mid AND player_id = :pid'
                );

            $allowedAwardPlayerIds = [];
            foreach ($participants as $player) {
                $pid = (int) $player['id'];
                if ($player['team_number'] === null) {
                    continue;
                }
                $allowedAwardPlayerIds[] = $pid;
                $goals = max(0, (int) ($goalsData[$pid] ?? 0));
                $params = [
                    'mid' => $matchId,
                    'pid' => $pid,
                    'goals' => $goals,
                ];
                if ($resultIncludesRatings) {
                    $ratingRaw = $ratingData[$pid] ?? '';
                    $rating = null;
                    if ($ratingRaw !== '' && $ratingRaw !== null) {
                        $rating = max(1.0, min(10.0, round(((float) $ratingRaw) * 2) / 2));
                    }
                    $params['rating'] = $rating;
                }
                $upd->execute($params);
            }

            $teamAssignments = is_array($_POST['player_team'] ?? null) ? $_POST['player_team'] : [];
            $positionAssignments = is_array($_POST['player_position'] ?? null) ? $_POST['player_position'] : [];
            $drawPots = json_decode((string) ($match['draw_pots_json'] ?? 'null'), true);
            if (is_array($drawPots) && !draw_pots_pairs_separated($participants, $teamAssignments, $drawPots)) {
                throw new RuntimeException('Los dos jugadores de un pote deben quedar en equipos distintos.');
            }
            $allowedPositions = player_formation_lines();
            $participantIds = array_map(static fn(array $player): int => (int) $player['id'], $participants);
            $participantIdSet = array_flip($participantIds);
            $teamNumbers = array_map(static fn(array $team): int => (int) $team['team_number'], repo_match_teams($matchId));
            $teamNumberSet = array_flip($teamNumbers);

            if ($teamAssignments || $positionAssignments) {
                $formationRows = [];
                foreach ($participants as $player) {
                    $pid = (int) $player['id'];
                    if (!isset($participantIdSet[$pid]) || $player['team_number'] === null) {
                        continue;
                    }
                    $teamNumber = (int) ($teamAssignments[$pid] ?? $player['team_number']);
                    if (!isset($teamNumberSet[$teamNumber])) {
                        throw new RuntimeException('Hay una asignacion de equipo invalida.');
                    }
                    $position = strtoupper(trim((string) ($positionAssignments[$pid] ?? ($player['assigned_position'] ?: 'MED'))));
                    if (!in_array($position, $allowedPositions, true)) {
                        $position = 'MED';
                    }
                    $formationRows[] = [
                        'id' => $pid,
                        'team_number' => $teamNumber,
                        'position' => $position,
                        'is_substitute' => (int) ($player['is_substitute'] ?? 0),
                        'skill' => (float) ($player['skill'] ?? 0),
                    ];
                }

                $lineOrder = [];
                $lineupOrder = [];
                $updateAssignment = $pdo->prepare(
                    'UPDATE match_players
                     SET team_number = :team_number, assigned_position = :assigned_position, is_goalkeeper = :is_goalkeeper,
                         lineup_order = :lineup_order, formation_line_order = :formation_line_order
                     WHERE match_id = :mid AND player_id = :pid'
                );
                foreach ($formationRows as $index => $row) {
                    $teamNumber = (int) $row['team_number'];
                    $position = (string) $row['position'];
                    $lineOrder[$teamNumber] = $lineOrder[$teamNumber] ?? array_fill_keys(player_formation_lines(), 0);
                    $lineupOrder[$teamNumber] = ($lineupOrder[$teamNumber] ?? 0) + 1;
                    $lineOrder[$teamNumber][$position]++;
                    $updateAssignment->execute([
                        'mid' => $matchId,
                        'pid' => (int) $row['id'],
                        'team_number' => $teamNumber,
                        'assigned_position' => $position,
                        'is_goalkeeper' => empty($row['is_substitute']) && $position === 'ARQ' ? 1 : 0,
                        'lineup_order' => $lineupOrder[$teamNumber],
                        'formation_line_order' => $lineOrder[$teamNumber][$position],
                    ]);
                }

                $updateTeamFormation = $pdo->prepare(
                    'UPDATE match_teams
                     SET total_skill = :total_skill, formation_name = :formation_name, formation_data = :formation_data
                     WHERE match_id = :mid AND team_number = :team_number'
                );
                foreach ($teamNumbers as $teamNumber) {
                    $teamRows = array_values(array_filter($formationRows, static fn(array $row): bool => (int) $row['team_number'] === (int) $teamNumber));
                    $counts = array_fill_keys(player_formation_lines(), 0);
                    $totalSkill = 0.0;
                    foreach ($teamRows as $row) {
                        if (!empty($row['is_substitute'])) continue;
                        $counts[(string) $row['position']]++;
                        $totalSkill += (float) $row['skill'];
                    }
                    $updateTeamFormation->execute([
                        'mid' => $matchId,
                        'team_number' => $teamNumber,
                        'total_skill' => $totalSkill,
                        'formation_name' => finish_formation_name_from_counts($counts),
                        'formation_data' => json_encode(array_map(static fn(array $row): array => [
                            'id' => (int) $row['id'],
                            'position' => (string) $row['position'],
                        ], $teamRows), JSON_UNESCAPED_UNICODE),
                    ]);
                }
            }

            $parsedAwards = [];
            if ($resultIncludesAwards) {
                $parsedAwards = award_parse_form($awardData);
                repo_save_match_awards($matchId, $parsedAwards, $allowedAwardPlayerIds);
            }

            $stmt = $pdo->prepare('UPDATE matches SET status = :status, finalized_at = NOW(), result_saved_at = COALESCE(result_saved_at, NOW()), teams_published_at = COALESCE(teams_published_at, NOW()) WHERE id = :id');
            $stmt->execute(['status' => 'finalizado', 'id' => $matchId]);

            $pdo->commit();
            flash('success', 'Datos de la fecha guardados. Fecha finalizada.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            flash('error', 'No se pudo guardar: ' . $e->getMessage());
        }
        redirect('finalizar_partido.php?match_id=' . $matchId);
    }
}

// Optional awards share the goals transaction; omitted awards preserve existing selections.
function finish_save_optional_awards(array $match, array $participants): void
{
    if (!match_valuation_includes_awards(match_valuation_mode($match)) || !isset($_POST['awards'])) return;
    if (valuations_locked_after_deadline($match)) throw new RuntimeException('Los premios de esta fecha estan bloqueados.');
    $input = $_POST['awards'];
    if (!is_array($input)) throw new RuntimeException('Premios invalidos.');
    $parsed = award_parse_form($input);
    $allowed = array_map(static fn(array $player): int => (int) $player['id'], array_filter($participants, static fn(array $player): bool => $player['team_number'] !== null));
    repo_save_match_awards((int) $match['id'], $parsed, $allowed);
}

function finish_save_optional_ratings(array $match, array $participants): void
{
    if (!match_valuation_includes_ratings(match_valuation_mode($match)) || !isset($_POST['rating'])) return;
    if (valuations_locked_after_deadline($match)) throw new RuntimeException('Los puntajes de esta fecha están bloqueados.');
    if (!is_array($_POST['rating'])) throw new RuntimeException('Puntajes inválidos.');
    $stmt = db()->prepare('UPDATE match_players SET rating = ? WHERE match_id = ? AND player_id = ?');
    foreach ($participants as $player) {
        if ($player['team_number'] === null || !array_key_exists($player['id'], $_POST['rating'])) continue;
        $raw = $_POST['rating'][$player['id']];
        if (!is_scalar($raw)) throw new RuntimeException('Puntaje inválido.');
        $rating = trim((string) $raw) === '' ? null : filter_var($raw, FILTER_VALIDATE_FLOAT);
        if ($rating !== null && ($rating === false || $rating < 1 || $rating > 10 || abs($rating * 2 - round($rating * 2)) > 0.0001)) throw new RuntimeException('Los puntajes deben estar entre 1 y 10, en pasos de 0,5.');
        $stmt->execute([$rating, (int) $match['id'], (int) $player['id']]);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_live_awards') {
    $awardMatch = repo_match_by_id((int) ($_POST['match_id'] ?? 0));
    try {
        if (!$awardMatch || !in_array((int) $awardMatch['num_teams'], [2, 3, 4], true)) throw new RuntimeException('Fecha inválida.');
        finish_save_optional_awards($awardMatch, repo_match_participants((int) $awardMatch['id']));
        flash('success', 'Premios guardados. Un jugador puede recibir varios premios distintos.');
    } catch (Throwable $error) { flash('error', $error->getMessage()); }
    redirect('finalizar_partido.php?match_id=' . (int) ($_POST['match_id'] ?? 0) . '&edit_details=1#valoraciones');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_score') {
    $matchId = (int) ($_POST['match_id'] ?? 0);
    $teamGoalsData = $_POST['team_goals'] ?? [];
    $returnToFormations = (string) ($_POST['return_to_formations'] ?? '') === '1';
    $scoreReturnUrl = 'finalizar_partido.php?match_id=' . $matchId . ($returnToFormations ? '&edit_formations=1&show_score=1#resultado' : '');
    $scoreSuccessUrl = 'finalizar_partido.php?match_id=' . $matchId . ($returnToFormations ? '&edit_formations=1' : '');
    if ($directResultMode) {
        $scoreReturnUrl = 'finalizar_partido.php?match_id=' . $matchId . '&direct_result=1';
        $scoreSuccessUrl = $scoreReturnUrl;
    }

    $match = $matchId > 0 ? repo_match_by_id($matchId) : null;
    if (!$match) {
        flash('error', 'Fecha invalida.');
        redirect('finalizar_partido.php');
    }
    if (!in_array((string) $match['status'], ['sorteado', 'finalizado'], true)) {
        flash('error', 'Solo se puede cargar resultado de una fecha con equipos ya formados.');
        redirect($scoreReturnUrl);
    }

    $teams = repo_match_teams($matchId);
    if (!$teams) {
        flash('error', 'Faltan datos de equipos. Vuelve a generar el sorteo o completa capitanes.');
        redirect($scoreReturnUrl);
    }
    foreach ($teams as $team) {
        $teamNumber = (int) $team['team_number'];
        if (!isset($teamGoalsData[$teamNumber]) || trim((string) $teamGoalsData[$teamNumber]) === '') {
            flash('error', 'Carga el resultado de la fecha.');
            redirect($scoreReturnUrl);
        }
    }

    $pdo->beginTransaction();
    try {
        if ($directResultMode) {
            if (!hash_equals((string) ($_SESSION['live_csrf'] ?? ''), (string) ($_POST['live_csrf'] ?? '')) || empty($_SESSION['live_csrf'])) throw new RuntimeException('La sesión cambió. Recargá el formulario.');
            $lock = $pdo->prepare('SELECT * FROM matches WHERE id = ? FOR UPDATE');
            $lock->execute([$matchId]);
            $match = $lock->fetch();
            if (!$match || !in_array((int) $match['num_teams'], [2, 3, 4], true) || !in_array($match['status'], ['sorteado', 'finalizado'], true) || !repo_match_teams_are_public($match)) throw new RuntimeException('La fecha debe estar publicada y tener sus equipos completos.');
            $teams = repo_match_teams($matchId);
            if (count($teams) !== (int) $match['num_teams']) throw new RuntimeException('Faltan equipos.');
            $directSession = live_load_session($match);
            if (filter_var($_POST['live_revision'] ?? null, FILTER_VALIDATE_INT) !== $directSession['revision']) throw new RuntimeException('Otra pantalla actualizó la fecha. Recargá y revisá los resultados antes de guardar.');
            foreach ($teams as $team) {
                $value = filter_var($teamGoalsData[(int) $team['team_number']] ?? null, FILTER_VALIDATE_INT);
                if ($value === false || $value < 0 || $value > 24000) throw new RuntimeException('Los totales deben ser enteros entre 0 y 24000.');
            }
        }
        $scorerGoals = match_validate_scorers(repo_match_participants($matchId), is_array($teamGoalsData) ? $teamGoalsData : [], is_array($_POST['goals'] ?? null) ? $_POST['goals'] : []);
        finish_save_team_goals($matchId, $teams, is_array($teamGoalsData) ? $teamGoalsData : []);
        $saveScorer = $pdo->prepare('UPDATE match_players SET goals = :goals WHERE match_id = :mid AND player_id = :pid');
        foreach ($scorerGoals as $pid => $goals) $saveScorer->execute(['goals' => $goals, 'mid' => $matchId, 'pid' => $pid]);
        finish_save_optional_awards($match, repo_match_participants($matchId));
        if ($directResultMode) {
            finish_save_optional_ratings($match, repo_match_participants($matchId));
            $directState = $directSession['state'];
            $directState['closed'] = true;
            foreach ($directState['games'] as &$recordedGame) {
                if ($recordedGame['status'] !== 'finished') {
                    $recordedGame['elapsed'] = live_elapsed($recordedGame);
                    $recordedGame['running_since'] = null;
                    $recordedGame['status'] = 'finished';
                    $recordedGame['finish_reason'] = 'date_closed';
                }
            }
            unset($recordedGame);
            $directState['summary'] = ['team_goals' => array_map('intval', $teamGoalsData), 'player_goals' => $scorerGoals];
            live_store_session($matchId, $directState, $directSession['revision'] + 1);
            live_sync_totals($matchId, $directState, array_map('intval', array_column($teams, 'team_number')), repo_match_participants($matchId));
        }
        $stmt = $pdo->prepare('UPDATE matches SET status = :status, finalized_at = COALESCE(finalized_at, NOW()), result_saved_at = NOW(), teams_published_at = COALESCE(teams_published_at, NOW()) WHERE id = :id');
        $stmt->execute(['status' => 'finalizado', 'id' => $matchId]);
        $pdo->commit();
        flash('success', 'Fecha finalizada. Los premios pueden completarse desde Directivo > Mis valoraciones.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash('error', 'No se pudo guardar el resultado: ' . $e->getMessage());
    }
    redirect($scoreSuccessUrl);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array((string) ($_POST['action'] ?? ''), ['save_round_robin_scores', 'calculate_round_robin_winner', 'finalize_round_robin_date'], true)) {
    $matchId = (int) ($_POST['match_id'] ?? 0);
    $scoreData = $_POST['round_robin'] ?? [];
    $scoreData = is_array($scoreData) ? $scoreData : [];
    $roundRobinAction = (string) ($_POST['action'] ?? '');
    $shouldCalculate = $roundRobinAction === 'calculate_round_robin_winner';
    $shouldFinalizeRoundRobin = $roundRobinAction === 'finalize_round_robin_date';
    $roundRobinLegs = normalize_round_robin_legs($_POST['round_robin_legs'] ?? 1);
    $isAjax = (string) ($_POST['ajax'] ?? '') === '1';
    $returnToFormations = (string) ($_POST['return_to_formations'] ?? '') === '1';
    $roundRobinReturnUrl = 'finalizar_partido.php?match_id=' . $matchId . ($returnToFormations ? '&edit_formations=1&show_score=1#resultado' : '');
    $roundRobinSuccessUrl = 'finalizar_partido.php?match_id=' . $matchId . ($returnToFormations ? '&edit_formations=1' : '');

    $match = $matchId > 0 ? repo_match_by_id($matchId) : null;
    if (!$match) {
        if ($isAjax) {
            finish_json_response(['ok' => false, 'message' => 'Fecha invalida.'], 404);
        }
        flash('error', 'Fecha invalida.');
        redirect('finalizar_partido.php');
    }
    if ((int) ($match['num_teams'] ?? 0) <= 2) {
        if ($isAjax) {
            finish_json_response(['ok' => false, 'message' => 'La modalidad todos contra todos solo aplica a fechas con mas de 2 equipos.'], 422);
        }
        flash('error', 'La modalidad todos contra todos solo aplica a fechas con mas de 2 equipos.');
        redirect($roundRobinReturnUrl);
    }
    if (!in_array((string) $match['status'], ['sorteado', 'finalizado'], true)) {
        if ($isAjax) {
            finish_json_response(['ok' => false, 'message' => 'Solo se puede cargar resultado de una fecha con equipos ya formados.'], 422);
        }
        flash('error', 'Solo se puede cargar resultado de una fecha con equipos ya formados.');
        redirect($roundRobinReturnUrl);
    }

    $teams = repo_match_teams($matchId);
    if (count($teams) !== (int) $match['num_teams']) {
        if ($isAjax) {
            finish_json_response(['ok' => false, 'message' => 'Faltan datos de equipos. Vuelve a generar el sorteo o completa capitanes.'], 422);
        }
        flash('error', 'Faltan datos de equipos. Vuelve a generar el sorteo o completa capitanes.');
        redirect($roundRobinReturnUrl);
    }

    $fixtures = round_robin_fixtures($teams, $roundRobinLegs);
    try {
        $scores = parse_round_robin_post_scores($fixtures, $scoreData, false);
        $playedCount = count(array_filter($scores, static fn(array $score): bool => $score['home'] !== null && $score['away'] !== null));
        $roundRobinComplete = $playedCount === count($fixtures);
        $table = calculate_round_robin_table($teams, $fixtures, $scores);
        if ($shouldFinalizeRoundRobin && $playedCount === 0) {
            throw new RuntimeException('Carga al menos un resultado antes de finalizar la fecha.');
        }
        $pdo->beginTransaction();
        $saveLegs = $pdo->prepare('UPDATE matches SET round_robin_legs = :legs WHERE id = :id');
        $saveLegs->execute(['legs' => $roundRobinLegs, 'id' => $matchId]);
        if ($roundRobinLegs === 1) {
            $clearSecondLeg = $pdo->prepare('DELETE FROM match_round_robin_results WHERE match_id = :mid AND leg = 2');
            $clearSecondLeg->execute(['mid' => $matchId]);
        }
        save_round_robin_results($matchId, $fixtures, $scores);

        if ($shouldFinalizeRoundRobin) {
            $roundRobinTeamGoals = [];
            foreach ($table as $teamNumber => $row) {
                $roundRobinTeamGoals[(int) $teamNumber] = (int) $row['gf'];
            }
            $scorerGoals = match_validate_scorers(repo_match_participants($matchId), $roundRobinTeamGoals, is_array($_POST['goals'] ?? null) ? $_POST['goals'] : []);
            $saveScorer = $pdo->prepare('UPDATE match_players SET goals = :goals WHERE match_id = :mid AND player_id = :pid');
            foreach ($scorerGoals as $pid => $goals) $saveScorer->execute(['goals' => $goals, 'mid' => $matchId, 'pid' => $pid]);
            finish_save_team_goals($matchId, $teams, $roundRobinTeamGoals);
            finish_save_optional_awards($match, repo_match_participants($matchId));
            $stmt = $pdo->prepare('UPDATE matches SET status = :status, finalized_at = COALESCE(finalized_at, NOW()), result_saved_at = NOW(), teams_published_at = COALESCE(teams_published_at, NOW()) WHERE id = :id');
            $stmt->execute(['status' => 'finalizado', 'id' => $matchId]);
        }

        $pdo->commit();
        if ($isAjax) {
            $teamLabels = repo_match_team_labels($match, $teams);
            $winner = array_values($table)[0] ?? null;
            $winnerLabel = $winner ? ($teamLabels[(int) $winner['team_number']] ?? ('Equipo ' . (int) $winner['team_number'])) : '';
            $winnerPoints = $winner ? (int) ($winner['points'] ?? 0) : 0;
            $message = $shouldCalculate && $winnerLabel !== ''
                ? $winnerLabel . ' gano con ' . $winnerPoints . ' ' . ($winnerPoints === 1 ? 'punto' : 'puntos') . '.'
                : 'Resultados parciales guardados.';
            finish_json_response([
                'ok' => true,
                'message' => $message,
                'played_count' => $playedCount,
                'complete' => $roundRobinComplete,
                'standings_html' => $playedCount > 0 ? render_round_robin_standings_table($table, $teamLabels) : '',
                'winner_html' => $shouldCalculate && $winner ? render_round_robin_winner_panel($winner, $teamLabels) : '',
            ]);
        }
        if ($shouldCalculate) {
            $winner = array_values($table)[0] ?? null;
            $teamLabels = repo_match_team_labels($match, $teams);
            $winnerLabel = $winner ? ($teamLabels[(int) $winner['team_number']] ?? ('Equipo ' . (int) $winner['team_number'])) : 'ganador';
            flash('success', 'Ganador actual: ' . $winnerLabel . '.');
            redirect($roundRobinReturnUrl);
        }
        if ($shouldFinalizeRoundRobin) {
            flash('success', 'Fecha finalizada. Los premios pueden completarse desde Directivo > Mis valoraciones.');
            redirect($roundRobinSuccessUrl);
        }
        flash('success', 'Resultados parciales guardados.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($isAjax) {
            finish_json_response(['ok' => false, 'message' => 'No se pudo guardar el fixture: ' . $e->getMessage()], 422);
        }
        flash('error', 'No se pudo guardar el fixture: ' . $e->getMessage());
    }
    redirect($roundRobinReturnUrl);
}

$selectedMatch = $matchId > 0 ? repo_match_by_id($matchId) : null;
$directResultMode = $directResultMode && $selectedMatch && in_array((int) $selectedMatch['num_teams'], [2, 3, 4], true);
if ($directResultMode) {
    $_SESSION['live_csrf'] ??= bin2hex(random_bytes(32));
    $directSessionForForm = live_load_session($selectedMatch);
}
$selectedValuationMode = $selectedMatch ? match_valuation_mode($selectedMatch) : 'both';
$valuationsIncludeRatings = match_valuation_includes_ratings($selectedValuationMode);
$valuationsIncludeAwards = match_valuation_includes_awards($selectedValuationMode);
$valuationsScopeText = match_valuation_scope_text($selectedValuationMode);
$participants = $selectedMatch ? repo_match_participants((int) $selectedMatch['id']) : [];
if ($directResultMode && !isset($directSessionForForm['state']['summary']) && $directSessionForForm['state']['games']) {
    $recordedPlayerGoals = $directSessionForForm['state']['pending_scorers'] ?? [];
    $recordedTeamGoals = [];
    foreach ($directSessionForForm['state']['games'] as $recordedGame) {
        foreach (live_score($recordedGame) as $team => $count) $recordedTeamGoals[$team] = ($recordedTeamGoals[$team] ?? 0) + $count;
        foreach ($recordedGame['goals'] as $goal) {
            if ($goal['player'] !== null && !$goal['own']) $recordedPlayerGoals[$goal['player']] = ($recordedPlayerGoals[$goal['player']] ?? 0) + 1;
        }
    }
    foreach ($participants as &$player) $player['goals'] = $recordedPlayerGoals[$player['id']] ?? 0;
    unset($player);
}
$groupedTeams = $selectedMatch ? repo_grouped_team_players((int) $selectedMatch['id']) : [];
$awardDefinitions = award_definitions();
$awardDescriptions = award_descriptions();
$savedAwards = $selectedMatch ? repo_match_awards((int) $selectedMatch['id']) : [];
$valuationsLocked = $selectedMatch ? valuations_locked_after_deadline($selectedMatch) : false;
$editDetails = !$valuationsLocked;
$editFormations = isset($_GET['edit_formations']) && $_GET['edit_formations'] === '1';
$showScorePanel = !$editFormations || (isset($_GET['show_score']) && $_GET['show_score'] === '1');
$formationOnlyView = $editFormations && !$showScorePanel;
$backUrl = 'editar_partidos.php';
$referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
if ($referer !== '') {
    $refererParts = parse_url($referer);
    $currentHost = (string) ($_SERVER['HTTP_HOST'] ?? '');
    $refererHost = (string) ($refererParts['host'] ?? '');
    $refererPath = (string) ($refererParts['path'] ?? '');
    if ($refererHost === $currentHost && !str_ends_with($refererPath, '/finalizar_partido.php')) {
        $backUrl = $referer;
    }
}

$title = 'Finalizar fecha | ' . APP_NAME;
$activePage = 'finalizar_partido.php';
$bodyClass = $editFormations ? 'page-finalizar-partido page-sorteo-legacy sorteo-page' : 'page-finalizar-partido';
require __DIR__ . '/includes/header.php';
?>
<link rel="stylesheet" href="assets/finalizar-fecha.css?v=<?= h((string) filemtime(__DIR__ . '/assets/finalizar-fecha.css')) ?>">

<?php if (!$formationOnlyView): ?>
  <section class="page-head finish-page-header">
    <div>
      <h1><?= $directResultMode ? ($selectedMatch['status'] === 'finalizado' ? 'Corregir fecha' : 'Resultados y premios') : 'Finalizar fecha' ?></h1>
      <p class="small-muted">Carga los goles para finalizar. Los premios son opcionales y pueden cargarse luego desde Directivo.</p>
    </div>
    <a class="btn btn-muted" href="<?= h($backUrl) ?>">Volver</a>
  </section>
<?php endif; ?>

<?php if ($selectedMatch): ?>
  <section class="<?= $formationOnlyView ? 'mb-3.5' : 'card mb-3.5 finish-date-shell' ?>">
    <?php if (!$formationOnlyView): ?>
      <header class="finish-date-header"><h2><?= h((string) ($selectedMatch['title'] ?: ('Fecha #' . $selectedMatch['id']))) ?></h2>
      <div class="finish-date-meta"><span>Estado <strong><?= h((string) $selectedMatch['status']) ?></strong></span><span>Valoraciones <strong><?= h(match_valuation_mode_label($selectedValuationMode)) ?></strong></span></div></header>
    <?php endif; ?>
    <?php if (!$groupedTeams): ?>
      <p>No hay equipos sorteados todavia para esta fecha.</p>
    <?php else: ?>
      <?php
        $matchTeams = repo_match_teams((int) $selectedMatch['id']);
        $teamLabels = repo_match_team_labels($selectedMatch, $matchTeams);
        $isRoundRobinMatch = (int) ($selectedMatch['num_teams'] ?? 0) > 2;
        $roundRobinLegs = normalize_round_robin_legs($selectedMatch['round_robin_legs'] ?? 2);
        $roundRobinFixtures = $isRoundRobinMatch ? round_robin_fixtures($matchTeams, $roundRobinLegs) : [];
        $roundRobinDisplayFixtures = $isRoundRobinMatch ? round_robin_fixtures($matchTeams, 2) : [];
        $roundRobinResults = $isRoundRobinMatch ? repo_round_robin_results((int) $selectedMatch['id']) : [];
        $roundRobinScores = [];
        foreach ($roundRobinDisplayFixtures as $fixture) {
            $fixtureKey = round_robin_result_key((int) $fixture['home'], (int) $fixture['away'], (int) $fixture['leg']);
            $resultRow = $roundRobinResults[$fixtureKey] ?? null;
            $roundRobinScores[$fixtureKey] = [
                'home' => $resultRow && $resultRow['home_goals'] !== null ? (int) $resultRow['home_goals'] : null,
                'away' => $resultRow && $resultRow['away_goals'] !== null ? (int) $resultRow['away_goals'] : null,
            ];
        }
        $roundRobinPlayedCount = count(array_filter($roundRobinFixtures, static function (array $fixture) use ($roundRobinScores): bool {
            $key = round_robin_result_key((int) $fixture['home'], (int) $fixture['away'], (int) $fixture['leg']);
            $score = $roundRobinScores[$key] ?? null;
            return is_array($score) && $score['home'] !== null && $score['away'] !== null;
        }));
        $roundRobinHasScores = $roundRobinPlayedCount > 0;
        $roundRobinComplete = $isRoundRobinMatch && $roundRobinPlayedCount === count($roundRobinFixtures);
        $roundRobinTable = $isRoundRobinMatch ? calculate_round_robin_table($matchTeams, $roundRobinFixtures, $roundRobinScores) : [];
        $scoreSaved = repo_match_has_saved_result($selectedMatch, $matchTeams);
        $goalsComplete = false;
        if ($scoreSaved) {
            $storedTeamGoals = [];
            $storedPlayerGoals = [];
            foreach ($matchTeams as $team) $storedTeamGoals[(int) $team['team_number']] = (int) ($team['goals'] ?? 0);
            foreach ($participants as $player) $storedPlayerGoals[(int) $player['id']] = (int) ($player['goals'] ?? 0);
            try {
                match_validate_scorers($participants, $storedTeamGoals, $storedPlayerGoals);
                $goalsComplete = true;
            } catch (RuntimeException $e) {
                // A legacy score without all scorers still needs the goals editor.
            }
        }
        if (!$editFormations) {
            $showScorePanel = true;
            $editDetails = $goalsComplete && !$valuationsLocked;
        }
        $canEditFormations = count($matchTeams) > 0 && in_array((string) ($selectedMatch['status'] ?? ''), ['sorteado', 'finalizado'], true);
        $hasSavedRatings = count(array_filter($participants, static fn(array $player): bool => $player['rating'] !== null && $player['rating'] !== '')) > 0;
        $hasSavedAwards = count($savedAwards) > 0;
        $canShareMatchSummary = $scoreSaved;
        $shareSummary = $canShareMatchSummary
            ? build_match_share_summary($selectedMatch, $matchTeams, $teamLabels, $groupedTeams, $awardDefinitions, $savedAwards)
            : '';
      ?>
      <?php if ($showScorePanel): ?>
      <section class="finish-score-shell" id="resultado">
        <?php if (!empty($usesLiveFixture) && !$directResultMode): ?>
          <section class="card finish-live-link"><div><h3>Goles y fixture</h3><p>Los resultados y goleadores de esta fecha se gestionan por partido.</p></div><a class="btn btn-primary" href="partidos_en_vivo.php?match_id=<?= (int) $selectedMatch['id'] ?>">Abrir partidos en vivo</a></section>
        <?php elseif ($isRoundRobinMatch && !$directResultMode): ?>
          <section class="card finish-round-robin-fixture" data-round-robin-fixture-details>
            <h3>Goles</h3>
          <form method="post" action="finalizar_partido.php?match_id=<?= (int) $selectedMatch['id'] ?><?= $editFormations ? '&edit_formations=1&show_score=1#resultado' : '' ?>" id="finish-score-form" data-round-robin-form>
            <input type="hidden" name="match_id" value="<?= (int) $selectedMatch['id'] ?>">
            <?php if ($editFormations): ?>
              <input type="hidden" name="return_to_formations" value="1">
            <?php endif; ?>
            <div class="finish-score-head">
              <div>
                <p class="small-muted">Carga ida y vuelta. El sistema calcula puntos, diferencia de gol y goles totales por equipo.</p>
              </div>
            </div>
            <label class="round-robin-mode-toggle">
              <input type="checkbox" name="round_robin_legs" value="2" data-round-robin-legs-toggle <?= $roundRobinLegs === 2 ? 'checked' : '' ?>>
              <span>Jugar ida y vuelta</span>
            </label>
            <div class="table-wrap">
              <table class="finish-table round-robin-table">
                <thead>
                  <tr>
                    <th>Cruce</th>
                    <th>Local</th>
                    <th>Resultado</th>
                    <th>Visitante</th>
                    <th>Guardar</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($roundRobinDisplayFixtures as $fixture): ?>
                    <?php
                      $homeTeam = (int) $fixture['home'];
                      $awayTeam = (int) $fixture['away'];
                      $leg = (int) $fixture['leg'];
                      $fixtureKey = round_robin_result_key($homeTeam, $awayTeam, $leg);
                      $fixtureScore = $roundRobinScores[$fixtureKey] ?? ['home' => null, 'away' => null];
                      $fixtureSaved = $fixtureScore['home'] !== null && $fixtureScore['away'] !== null;
                    ?>
                    <tr class="<?= $fixtureSaved ? 'is-round-robin-saved' : '' ?>" data-round-robin-row data-round-robin-leg="<?= (int) $leg ?>" data-round-robin-home="<?= $homeTeam ?>" data-round-robin-away="<?= $awayTeam ?>">
                      <td data-label="Cruce"><strong><?= $leg === 1 ? 'Ida' : 'Vuelta' ?></strong></td>
                      <td data-label="Local" class="round-robin-team-cell" data-team-number="<?= $homeTeam ?>"><?= finish_render_team_label($teamLabels[$homeTeam] ?? ('Equipo ' . $homeTeam)) ?></td>
                      <td data-label="Resultado">
                        <div class="round-robin-score-inputs">
                          <input class="finish-number-input" type="number" min="0" step="1" name="round_robin[<?= h($fixtureKey) ?>][home]" value="<?= $fixtureScore['home'] === null ? '' : h((string) $fixtureScore['home']) ?>" aria-label="Goles local">
                          <span>-</span>
                          <input class="finish-number-input" type="number" min="0" step="1" name="round_robin[<?= h($fixtureKey) ?>][away]" value="<?= $fixtureScore['away'] === null ? '' : h((string) $fixtureScore['away']) ?>" aria-label="Goles visitante">
                        </div>
                      </td>
                      <td data-label="Visitante" class="round-robin-team-cell" data-team-number="<?= $awayTeam ?>"><?= finish_render_team_label($teamLabels[$awayTeam] ?? ('Equipo ' . $awayTeam)) ?></td>
                      <td data-label="Guardar" class="round-robin-save-cell">
                        <button class="btn <?= $fixtureSaved ? 'btn-primary is-saved' : 'btn-muted' ?> round-robin-row-save" type="submit" name="action" value="save_round_robin_scores"><?= $fixtureSaved ? 'Guardado' : 'Guardar' ?></button>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
            <div data-round-robin-standings-target>
              <?php if ($roundRobinHasScores): ?>
                <?= render_round_robin_standings_table($roundRobinTable, $teamLabels) ?>
              <?php endif; ?>
            </div>
            <div data-round-robin-winner-target></div>
            <?php match_render_scorers($participants, $teamLabels, true); ?>
            <div class="btn-row finish-score-actions">
              <button class="btn btn-primary" type="submit" name="action" value="calculate_round_robin_winner">Calcular ganador</button>
              <?php if ($scoreSaved && !$valuationsLocked): ?>
                <a class="btn btn-muted finish-edit-btn" href="#valoraciones">Ir a premios</a>
              <?php endif; ?>
            </div>
          </form>
          </section>
        <?php else: ?>
          <section class="card finish-score-panel" id="resultado-goleadores">
          <form method="post" action="finalizar_partido.php?match_id=<?= (int) $selectedMatch['id'] ?><?= $editFormations ? '&edit_formations=1&show_score=1#resultado' : '' ?>" id="finish-score-form" data-no-partial>
            <input type="hidden" name="action" value="save_score">
            <input type="hidden" name="match_id" value="<?= (int) $selectedMatch['id'] ?>">
            <?php if ($directResultMode): ?>
              <input type="hidden" name="direct_result" value="1">
              <input type="hidden" name="live_csrf" value="<?= h($_SESSION['live_csrf']) ?>">
              <input type="hidden" name="live_revision" value="<?= (int) $directSessionForForm['revision'] ?>">
              <p class="flash flash-info">Resultados y premios: cargá los goles totales de la fecha por equipo y jugador. No hace falta completar cada partido. Los premios y puntajes respetan la configuración de la fecha. El detalle ya registrado se conserva; la tabla refleja solamente esos partidos.</p>
            <?php endif; ?>
            <?php if ($editFormations): ?>
              <input type="hidden" name="return_to_formations" value="1">
            <?php endif; ?>
            <div class="finish-score-head">
              <div>
                <h3>Goles</h3>
                <p class="small-muted">Carga el resultado y asigna los goles a los jugadores para finalizar.</p>
              </div>
            </div>
            <?php
              $scoreGoalsByTeam = [];
              foreach ($matchTeams as $team) $scoreGoalsByTeam[(int) $team['team_number']] = (int) ($recordedTeamGoals[(int) $team['team_number']] ?? $team['goals'] ?? 0);
              match_render_scorers($participants, $teamLabels, true, $scoreGoalsByTeam);
            ?>
          </form>
          </section>
        <?php endif; ?>
      </section>
      <?php endif; ?>

      <?php if ($scoreSaved && $valuationsLocked): ?>
        <p class="flash flash-info">Las valoraciones quedaron bloqueadas porque pasaron mas de 7 dias desde la finalizacion de la fecha.</p>
      <?php endif; ?>

      <?php if ($canEditFormations && $editFormations): ?>
        <?php
          $shirtOptions = finish_shirt_options();
          $teamPlayerRows = [];
          foreach ($matchTeams as $team) {
              $teamPlayerRows[(int) $team['team_number']] = [];
          }
          foreach ($groupedTeams as $teamNumber => $lines) {
              foreach (array_keys($lines) as $line) {
                  foreach ($lines[$line] as $player) {
                      $teamPlayerRows[(int) $teamNumber][] = $player;
                  }
              }
          }
          $formationEditorPlayers = array_map(static fn(array $p): array => [
              'id' => (int) $p['id'],
              'nombre' => (string) $p['name'],
              'posicion' => (string) ($p['positions'] ?? ''),
              'ritmo' => ((string) ($p['pace'] ?? '') === 'lento') ? 'lento' : 'rapido',
              'photo_path' => player_photo_path($p),
              'has_custom_photo' => player_has_custom_photo($p),
              'photo_position_x' => player_photo_position_x($p),
              'photo_position_y' => player_photo_position_y($p),
              'photo_zoom' => player_photo_zoom($p),
              'availability_percent' => max(1, min(100, (int) ($p['availability_percent'] ?? 100))),
              'puntuacion' => player_overall_rating($p),
              'position_gen' => json_decode((string) ($p['position_gen'] ?? ''), true),
              'tecnica' => player_effective_stat($p, 'technique'),
              'pase_vision' => player_effective_stat($p, 'pass_vision'),
              'ritmo_stat' => player_effective_stat($p, 'rhythm'),
              'resistencia' => player_effective_stat($p, 'stamina'),
              'solidez' => player_effective_stat($p, 'defense_physical'),
              'ataque' => player_effective_stat($p, 'attack'),
              'compromiso' => player_effective_stat($p, 'teamwork'),
              'mentalidad' => player_effective_stat($p, 'mentality'),
              'regularidad' => player_effective_stat($p, 'regularity'),
              'habilidad_arquero' => player_effective_stat($p, 'goalkeeper_skill'),
              'selected' => true,
              'is_substitute' => (int) ($p['is_substitute'] ?? 0),
              'assigned_position' => finish_player_position($p),
              'rendimiento_historico_ajuste' => (float) ($p['rendimiento_historico_ajuste'] ?? 0),
          ], $participants);
          $formationPlayersById = [];
          foreach ($formationEditorPlayers as $playerPayload) {
              $formationPlayersById[(int) $playerPayload['id']] = $playerPayload;
          }
          $formationInitialTeams = [];
          $formationTeamColors = [];
          foreach ($matchTeams as $team) {
              $teamNumber = (int) $team['team_number'];
              $formationTeamColors[] = finish_normalize_shirt($team['color_name'] ?? '', $teamNumber);
              $formationInitialTeams[] = array_values(array_filter(array_map(static function (array $player) use ($formationPlayersById): ?array {
                  $playerId = (int) $player['id'];
                  if (!isset($formationPlayersById[$playerId])) {
                      return null;
                  }
                  return array_merge($formationPlayersById[$playerId], [
                      'assigned_position' => finish_player_position($player),
                  ]);
              }, $teamPlayerRows[$teamNumber] ?? [])));
          }
          $drawBalanceWeights = player_draw_balance_weights();
          $formationEditorPayload = [
              'mode' => 'formation_editor',
              'positionRatingMode' => (string) ($selectedMatch['position_rating_mode'] ?? 'legacy'),
              'positionRatingDiscount' => (int) ($selectedMatch['position_rating_discount'] ?? 1) === 1,
              'separatedPairs' => draw_separations_from_match($selectedMatch),
              'potsCsrf' => draw_pots_csrf(),
              'savedGoalkeeperIds' => json_decode((string) ($selectedMatch['draw_preparation_json'] ?? '{}'), true)['goalkeeper_ids'] ?? null,
              'generatedPots' => json_decode((string) ($selectedMatch['draw_pots_json'] ?? 'null'), true),
              'matchId' => (int) $selectedMatch['id'],
              'match' => [
                  'id' => (int) $selectedMatch['id'],
                  'title' => (string) ($selectedMatch['title'] ?: ('Fecha #' . $selectedMatch['id'])),
                  'matchDate' => date('d/m/Y H:i', strtotime((string) $selectedMatch['match_date'])),
                  'numTeams' => (int) ($selectedMatch['num_teams'] ?? count($matchTeams)),
              ],
              'loadError' => '',
              'players' => $formationEditorPlayers,
              'initialTeams' => $formationInitialTeams,
              'teamColors' => $formationTeamColors,
              'pairHistory' => [],
              'drawBalanceWeights' => [
                  'general' => $drawBalanceWeights['general'],
                  'ataque' => $drawBalanceWeights['attack'],
                  'solidez' => $drawBalanceWeights['defense_physical'],
                  'ritmo' => $drawBalanceWeights['rhythm'],
                  'resistencia' => $drawBalanceWeights['stamina'],
                  'pase_vision' => $drawBalanceWeights['pass_vision'],
                  'tecnica' => $drawBalanceWeights['technique'],
                  'compromiso' => $drawBalanceWeights['teamwork'],
                  'mentalidad' => $drawBalanceWeights['mentality'],
                  'regularidad' => $drawBalanceWeights['regularity'],
                  'arquero' => $drawBalanceWeights['goalkeeper_skill'],
              ],
              'allowRedraw' => false,
              'redrawLimit' => 0,
              'redrawCount' => 0,
              'hasSavedDraw' => true,
              'savedDrawSignature' => '',
              'maxFieldPlayersPerLine' => 5,
              'maxTeamSubstitutes' => draw_team_substitute_limit(),
              'numTeams' => (int) ($selectedMatch['num_teams'] ?? count($matchTeams)),
              'links' => [
                  'back' => $backUrl,
                  'finish' => '',
                  'score' => 'finalizar_partido.php?match_id=' . (int) $selectedMatch['id'] . '&edit_formations=1&show_score=1#resultado',
              ],
          ];
          $formationEditorPayloadJson = json_encode(
              $formationEditorPayload,
              JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
          );
        ?>
        <section id="formaciones">
          <div
            data-react-root
            data-react-island="sorteo_legacy_page"
            data-payload="<?= h($formationEditorPayloadJson !== false ? $formationEditorPayloadJson : '{}') ?>"
          ></div>
        </section>
        <form method="post" id="formaciones-legacy" class="card finish-formation-editor" data-no-partial hidden inert aria-hidden="true">
          <input type="hidden" name="action" value="save_formations">
          <input type="hidden" name="match_id" value="<?= (int) $selectedMatch['id'] ?>">
          <script type="application/json" data-finish-team-analysis-config><?= json_encode([
            'numTeams' => (int) ($selectedMatch['num_teams'] ?? count($matchTeams)),
            'playersPerTeam' => (int) ($selectedMatch['players_per_team'] ?? 1),
            'maxDiff' => (float) ($selectedMatch['max_diff'] ?? 0.7),
            'players' => array_map(static fn(array $p): array => [
                'id' => (int) $p['id'],
                'name' => (string) $p['name'],
                'positions' => (string) ($p['positions'] ?? ''),
                'pace' => (string) ($p['pace'] ?? ''),
                'skill' => (float) ($p['skill'] ?? 0),
                'technique' => player_effective_stat($p, 'technique'),
                'pass_vision' => player_effective_stat($p, 'pass_vision'),
                'rhythm' => player_effective_stat($p, 'rhythm'),
                'stamina' => player_effective_stat($p, 'stamina'),
                'defense_physical' => player_effective_stat($p, 'defense_physical'),
                'attack' => player_effective_stat($p, 'attack'),
                'teamwork' => player_effective_stat($p, 'teamwork'),
                'mentality' => player_effective_stat($p, 'mentality'),
                'regularity' => player_effective_stat($p, 'regularity'),
                'goalkeeper_skill' => player_effective_stat($p, 'goalkeeper_skill'),
                'photo_path' => player_photo_path($p),
                'photo_custom' => player_has_custom_photo($p),
                'photo_position_x' => player_photo_position_x($p),
                'photo_position_y' => player_photo_position_y($p),
                'photo_zoom' => player_photo_zoom($p),
            ], $participants),
          ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
          <div class="finish-formation-head">
            <div>
              <h3>Formaciones y camisetas</h3>
              <p class="small-muted">Ajusta como quedo parado cada equipo y que camiseta uso en este partido.</p>
            </div>
            <div class="finish-formation-head-actions">
              <button class="btn btn-muted" type="button" data-finish-analyze-teams>Analizar equipos</button>
              <button class="btn btn-primary" type="submit" name="action" value="save_formations" data-confirm="Guardar formaciones y camisetas de esta fecha?">Guardar formaciones</button>
            </div>
          </div>
          <div class="finish-formation-grid">
            <?php foreach ($matchTeams as $team): ?>
              <?php
                $teamNumber = (int) $team['team_number'];
                $currentShirt = finish_normalize_shirt($team['color_name'] ?? '', $teamNumber);
                $teamRows = $teamPlayerRows[$teamNumber] ?? [];
              ?>
              <article class="finish-formation-team" data-finish-formation-team="<?= $teamNumber ?>">
                <header>
                  <div>
                    <small>Equipo <?= $teamNumber ?></small>
                    <h4><?= finish_render_team_label($teamLabels[$teamNumber] ?? ('Equipo ' . $teamNumber)) ?></h4>
                  </div>
                  <label class="finish-formation-shirt">
                    <span>Camiseta</span>
                    <select name="team_color[<?= $teamNumber ?>]" aria-label="Camiseta del equipo <?= $teamNumber ?>">
                      <?php foreach ($shirtOptions as $shirt): ?>
                        <option value="<?= h($shirt) ?>" <?= selected_attr($currentShirt === $shirt) ?>><?= h($shirt) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </label>
                </header>
                <div class="table-wrap finish-formation-table-wrap">
                  <table class="finish-table finish-formation-table">
                    <thead>
                      <tr>
                        <th>Jugador</th>
                        <th>Equipo</th>
                        <th>Linea</th>
                      </tr>
                    </thead>
                    <tbody>
                      <?php foreach ($teamRows as $player): ?>
                        <?php
                          $playerId = (int) $player['id'];
                          $currentTeam = (int) ($player['team_number'] ?? $teamNumber);
                          $currentPosition = finish_player_position($player);
                        ?>
                        <tr data-finish-formation-row data-player-id="<?= $playerId ?>">
                          <td data-label="Jugador">
                            <strong><?= h((string) $player['name']) ?></strong>
                            <small><?= h((string) ($player['positions'] ?? '')) ?></small>
                          </td>
                          <td data-label="Equipo">
                            <select name="player_team[<?= $playerId ?>]" aria-label="Equipo de <?= h((string) $player['name']) ?>">
                              <?php foreach ($matchTeams as $targetTeam): ?>
                                <?php $targetTeamNumber = (int) $targetTeam['team_number']; ?>
                                <option value="<?= $targetTeamNumber ?>" <?= selected_attr($currentTeam === $targetTeamNumber) ?>><?= h($teamLabels[$targetTeamNumber] ?? ('Equipo ' . $targetTeamNumber)) ?></option>
                              <?php endforeach; ?>
                            </select>
                          </td>
                          <td data-label="Linea">
                            <input type="hidden" name="player_substitute[<?= $playerId ?>]" value="<?= (int) ($player['is_substitute'] ?? 0) ?>">
                            <select name="player_position[<?= $playerId ?>]" aria-label="Linea de <?= h((string) $player['name']) ?>">
                              <?php foreach (allowed_positions() as $position): ?>
                                <option value="<?= h($position) ?>" <?= selected_attr($currentPosition === $position) ?>><?= h($position) ?></option>
                              <?php endforeach; ?>
                            </select>
                          </td>
                        </tr>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              </article>
            <?php endforeach; ?>
          </div>
          <div class="finish-formation-pitch-preview" data-finish-formation-pitch></div>
          <div class="manual-analysis-panel finish-team-analysis-panel" data-finish-team-analysis hidden></div>
          <div class="btn-row finish-formation-actions">
            <button class="btn btn-muted" type="button" data-finish-analyze-teams>Analizar equipos</button>
            <button class="btn btn-primary" type="submit" name="action" value="save_formations" data-confirm="Guardar formaciones y camisetas de esta fecha?">Guardar formaciones</button>
          </div>
        </form>
      <?php endif; ?>

      <?php if (!$formationOnlyView): ?>
      <details class="card finish-valuations finish-valuations-disclosure" id="valoraciones" <?= $detailFormError !== '' || $directResultMode ? 'open' : '' ?>>
        <summary><h3><?= $directResultMode && $valuationsIncludeRatings && $valuationsIncludeAwards ? 'Premios y puntajes' : ($valuationsIncludeAwards ? 'Premios' : 'Puntajes') ?></h3><span class="finish-valuations-toggle" aria-hidden="true"></span></summary>
        <div class="finish-valuations-content">
        <datalist id="matchAwardPlayers">
          <?php foreach ($participants as $player): ?>
            <?php if ($player['team_number'] === null) continue; ?>
            <option value="<?= h((string) $player['name'] . ' (#' . (int) $player['id'] . ')') ?>"></option>
          <?php endforeach; ?>
        </datalist>
        <datalist id="allAwardPlayers">
          <?php foreach (repo_all_players(false) as $awardPlayer): ?>
            <option value="<?= h($awardPlayer['name'] . ' (#' . (int) $awardPlayer['id'] . ')') ?>"></option>
          <?php endforeach; ?>
        </datalist>
        <datalist id="matchAwardGoalkeepers">
          <?php foreach ($participants as $player): ?>
            <?php if ($player['team_number'] === null || !in_array('ARQ', parse_positions_csv((string) $player['positions']), true)) continue; ?>
            <option value="<?= h((string) $player['name'] . ' (#' . (int) $player['id'] . ')') ?>"></option>
          <?php endforeach; ?>
        </datalist>

        <?php if ($directResultMode && $valuationsIncludeRatings && !$valuationsLocked): ?>
          <section class="finish-ratings">
            <h4>Puntajes de la fecha</h4>
            <p class="small-muted">Opcionales, del 1 al 10 en pasos de 0,5. También pueden completarse desde Directivo &gt; Mis valoraciones.</p>
            <div class="grid cols-2">
              <?php foreach ($participants as $player): ?>
                <?php if ($player['team_number'] === null) continue; ?>
                <label class="finish-scorer-row flex items-center justify-between gap-2 mt-2">
                  <span><?= h($player['name']) ?></span>
                  <input class="finish-number-input" style="width:72px" form="finish-score-form" type="number" min="1" max="10" step="0.5" name="rating[<?= (int) $player['id'] ?>]" value="<?= h((string) ($player['rating'] ?? '')) ?>" aria-label="Puntaje de <?= h($player['name']) ?>">
                </label>
              <?php endforeach; ?>
            </div>
          </section>
        <?php endif; ?>
        <?php if ($valuationsIncludeAwards && !$valuationsLocked): ?>
            <section class="finish-awards finish-awards-panel">
          <p class="small-muted">Opcional. Puedes cargarlos ahora o luego desde Directivo &gt; Mis valoraciones.</p>
          <div class="award-grid">
            <?php foreach ($awardDefinitions as $code => $award): ?>
              <?php
                $awardMax = award_max_recipients($code);
                $awardVisible = 1;
                $awardInputs = [];
                for ($position = 1; $position <= $awardMax; $position++) {
                    $saved = $savedAwards[$code]['podium'][$position - 1] ?? null;
                    $posted = $postedAwardData[$code] ?? [];
                    $posted = is_array($posted) ? array_values($posted) : [$posted];
                    $awardInputs[$position] = $detailFormError !== '' ? (string) ($posted[$position - 1] ?? '') : ($saved ? $saved['name'] . ' (#' . (int) $saved['player_id'] . ')' : '');
                    if ($awardInputs[$position] !== '') $awardVisible = $position;
                }
              ?>
              <div class="award-field" data-award-positions>
                <strong><span class="award-icon"><?= h($award['icon']) ?></span> <?= h($award['label']) ?></strong>
                <?php for ($awardPosition = 1; $awardPosition <= award_max_recipients($code); $awardPosition++): ?>
                  <?php
                    $savedValue = $awardInputs[$awardPosition];
                    $fieldId = 'award-' . $code . ($awardPosition === 1 ? '' : '-' . $awardPosition);
                  ?>
                  <div data-award-position <?= $awardPosition > $awardVisible ? 'hidden' : '' ?>>
                  <label for="<?= h($fieldId) ?>"><?= award_max_recipients($code) > 1 ? $awardPosition . '.&#186; puesto' : 'Jugador' ?></label>
                  <div class="award-player-picker" data-award-picker>
                    <div class="award-player-control">
                      <input id="<?= h($fieldId) ?>" type="text" data-award-list="<?= $code === 'goodfellas' ? 'allAwardPlayers' : ($code === 'keeper' ? 'matchAwardGoalkeepers' : 'matchAwardPlayers') ?>" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="<?= h($fieldId) ?>-options" autocomplete="off" form="finish-score-form" name="awards[<?= h($code) ?>][<?= $awardPosition - 1 ?>]" value="<?= h($savedValue) ?>" placeholder="Buscar jugador">
                      <button type="button" data-award-picker-toggle aria-label="Ver jugadores para <?= h($award['label']) ?>, puesto <?= $awardPosition ?>" aria-controls="<?= h($fieldId) ?>-options" aria-expanded="false">▾</button>
                    </div>
                    <div id="<?= h($fieldId) ?>-options" class="award-player-options" role="listbox" aria-label="Jugadores para <?= h($award['label']) ?>, puesto <?= $awardPosition ?>" hidden></div>
                  </div>
                  </div>
                <?php endfor; ?>
                <?php if ($awardMax > 1): ?>
                  <button type="button" class="btn btn-muted" data-add-award-position <?= $awardVisible >= $awardMax ? 'hidden' : '' ?> aria-label="Agregar puesto a <?= h($award['label']) ?>">Agregar puesto</button>
                <?php endif; ?>
              </div>
            <?php endforeach; ?>
          </div>
            </section>
        <?php else: ?>
          <p class="small-muted"><?= $valuationsLocked ? 'Los premios de esta fecha estan bloqueados.' : 'Esta fecha esta configurada solo para puntajes. Las valoraciones se cargan desde Directivo.' ?></p>
        <?php endif; ?>
        </div>
      </details>
      <?php if (!empty($usesLiveFixture) && !$directResultMode): ?>
      <form id="finish-score-form" method="post"><input type="hidden" name="action" value="save_live_awards"><input type="hidden" name="match_id" value="<?= (int) $selectedMatch['id'] ?>"></form>
      <?php endif; ?>
      <div class="btn-row finish-valuations-actions">
        <button class="btn btn-primary" type="submit" form="finish-score-form" name="action" value="<?= $directResultMode ? 'save_score' : (!empty($usesLiveFixture) ? 'save_live_awards' : ($isRoundRobinMatch ? 'finalize_round_robin_date' : 'save_score')) ?>" data-confirm="Guardar los datos de la fecha?" <?= !repo_match_teams_are_public($selectedMatch) ? 'disabled title="Primero publica la fecha"' : '' ?>><?= $directResultMode ? ($selectedMatch['status'] === 'finalizado' ? 'Guardar goles y premios' : 'Finalizar fecha con goles y premios') : (!empty($usesLiveFixture) ? 'Guardar premios' : 'Finalizar fecha') ?></button>
      </div>
      <?php endif; ?>
    <?php endif; ?>
  </section>
<?php endif; ?>

<script src="assets/finalizar-partido.js?v=<?= h((string) md5_file(__DIR__ . '/assets/finalizar-partido.js')) ?>"></script>

<?php require __DIR__ . '/includes/footer.php'; ?>
