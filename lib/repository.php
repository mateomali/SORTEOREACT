<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';

function repo_all_players(bool $onlyActive = false): array
{
    $sql = 'SELECT * FROM players';
    if ($onlyActive) {
        $sql .= ' WHERE active = 1';
    }
    $sql .= ' ORDER BY name ASC';
    return db()->query($sql)->fetchAll();
}

function repo_player_by_id(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM players WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function repo_matches(string $where = '1=1'): array
{
    $sql = "SELECT m.*,
              (SELECT COUNT(*) FROM match_players mp WHERE mp.match_id = m.id) AS participants_count
            FROM matches m
            WHERE {$where}
            ORDER BY m.match_date DESC, m.id DESC";
    return db()->query($sql)->fetchAll();
}

function repo_match_by_id(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM matches WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function repo_match_teams_are_public(array $match): bool
{
    return (string) ($match['status'] ?? '') === 'finalizado'
        || trim((string) ($match['teams_published_at'] ?? '')) !== '';
}

function repo_match_teams_visible_to_current_user(array $match): bool
{
    return repo_match_visible_to_current_user($match);
}

function repo_match_visible_to_current_user(array $match): bool
{
    return is_admin() || is_directivo() || repo_match_teams_are_public($match);
}

function repo_match_participants(int $matchId): array
{
    $stmt = db()->prepare(
        'SELECT p.*, m.position_rating_discount, m.position_rating_mode, mp.team_number, mp.assigned_position, mp.is_goalkeeper, mp.is_substitute, mp.lineup_order, mp.formation_line_order, mp.availability_percent, mp.goals, mp.rating
         FROM match_players mp
         INNER JOIN players p ON p.id = mp.player_id
         INNER JOIN matches m ON m.id = mp.match_id
         WHERE mp.match_id = :mid
         ORDER BY p.name ASC'
    );
    $stmt->execute(['mid' => $matchId]);
    return repo_match_rating_context($stmt->fetchAll(), $matchId);
}

function repo_match_substitute_counts(int $matchId): array
{
    $stmt = db()->prepare('SELECT team_number, COUNT(*) FROM match_players WHERE match_id = ? AND team_number IS NOT NULL AND is_substitute = 1 GROUP BY team_number');
    $stmt->execute([$matchId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
}

function repo_match_participants_basic(int $matchId): array
{
    $stmt = db()->prepare(
        'SELECT p.id, p.name, p.positions, p.pace, p.skill, p.preserve_stored_skill, p.photo_path, p.photo_position_x, p.photo_position_y, p.photo_zoom,
                m.position_rating_discount, m.position_rating_mode, mp.availability_percent,
                p.technique, p.pass_vision, p.rhythm, p.stamina, p.defense_physical, p.attack, p.teamwork, p.mentality, p.regularity, p.goalkeeper_skill
         FROM match_players mp
         INNER JOIN players p ON p.id = mp.player_id
         INNER JOIN matches m ON m.id = mp.match_id
         WHERE mp.match_id = :mid
         ORDER BY p.name ASC'
    );
    $stmt->execute(['mid' => $matchId]);
    return repo_match_rating_context($stmt->fetchAll(), $matchId);
}

function repo_match_rating_context(array $players, int $matchId): array
{
    if (!$players || !in_array((string) ($players[0]['position_rating_mode'] ?? 'legacy'), ['skill', 'general', 'penalty'], true)) return $players;
    static $adjustments = [];
    $adjustments[$matchId] ??= repo_player_result_adjustments(array_column($players, 'id'), $matchId);
    return array_map(static function (array $player) use ($adjustments, $matchId): array {
        $player['rendimiento_historico_ajuste'] = (float) ($adjustments[$matchId][(int) $player['id']]['adjustment'] ?? 0);
        return $player;
    }, $players);
}

function repo_save_match_participants(int $matchId, array $playerIds): void
{
    $pdo = db();
    $playerIds = array_values(array_unique(array_map('intval', $playerIds)));

    $pdo->beginTransaction();
    try {
        if ($playerIds) {
            $in = implode(',', array_fill(0, count($playerIds), '?'));
            $sqlDelete = "DELETE FROM match_players WHERE match_id = ? AND player_id NOT IN ($in)";
            $params = array_merge([$matchId], $playerIds);
            $stmtDelete = $pdo->prepare($sqlDelete);
            $stmtDelete->execute($params);
        } else {
            $stmtDeleteAll = $pdo->prepare('DELETE FROM match_players WHERE match_id = ?');
            $stmtDeleteAll->execute([$matchId]);
        }

        $insert = $pdo->prepare(
            'INSERT INTO match_players (match_id, player_id)
             VALUES (:match_id, :player_id)
             ON DUPLICATE KEY UPDATE match_id = VALUES(match_id)'
        );
        foreach ($playerIds as $pid) {
            $insert->execute(['match_id' => $matchId, 'player_id' => $pid]);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function repo_match_teams(int $matchId): array
{
    $stmt = db()->prepare(
        'SELECT * FROM match_teams
         WHERE match_id = :mid
         ORDER BY team_number ASC'
    );
    $stmt->execute(['mid' => $matchId]);
    return $stmt->fetchAll();
}

function repo_match_has_saved_result(array $match, array $matchTeams): bool
{
    if (trim((string) ($match['result_saved_at'] ?? '')) !== '') {
        return true;
    }

    if ((string) ($match['status'] ?? '') !== 'finalizado') {
        return false;
    }

    foreach ($matchTeams as $team) {
        if ((int) ($team['goals'] ?? 0) > 0) {
            return true;
        }
    }

    return false;
}

function repo_match_team_labels(array $match, array $matchTeams): array
{
    $labels = [];
    $captainIds = [];
    foreach ($matchTeams as $team) {
        if (!empty($team['captain_player_id'])) {
            $captainIds[(int) $team['captain_player_id']] = true;
        }
    }

    $captainNames = [];
    if ($captainIds) {
        $ids = array_keys($captainIds);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = db()->prepare("SELECT id, name FROM players WHERE id IN ($in)");
        $stmt->execute($ids);
        foreach ($stmt->fetchAll() as $row) {
            $captainNames[(int) $row['id']] = (string) $row['name'];
        }
    }

    foreach ($matchTeams as $team) {
        $teamNumber = (int) $team['team_number'];
        $teamName = trim((string) ($team['team_name'] ?? ''));
        $genericTeamName = $teamName === '' || preg_match('/^equipo\s+\d+$/i', $teamName) === 1;
        if (!empty($team['captain_player_id'])) {
            $captainName = $captainNames[(int) $team['captain_player_id']] ?? ('Capitan ' . $teamNumber);
            $defaultColors = [1 => 'ROSA', 2 => 'AZUL', 3 => 'NARANJA', 4 => 'NEGRO', 5 => 'VERDE'];
            $color = trim((string) ($team['color_name'] ?? '')) ?: ($defaultColors[$teamNumber] ?? '');
            $labels[$teamNumber] = $color !== '' ? ($captainName . ' (' . $color . ')') : $captainName;
            continue;
        }

        $color = trim((string) ($team['color_name'] ?? ''));
        if ($color !== '') {
            $baseLabel = $genericTeamName ? 'Equipo' : $teamName;
            $labels[$teamNumber] = $baseLabel . ' (' . $color . ')';
            continue;
        }

        if (!$genericTeamName) {
            $labels[$teamNumber] = $teamName;
            continue;
        }

        if (($match['draw_mode'] ?? '') !== 'captains') {
            $defaultColors = [1 => 'ROSA', 2 => 'AZUL', 3 => 'NARANJA', 4 => 'NEGRO', 5 => 'VERDE'];
            if (isset($defaultColors[$teamNumber])) {
                $labels[$teamNumber] = 'Equipo (' . $defaultColors[$teamNumber] . ')';
                continue;
            }
        }

        $labels[$teamNumber] = 'Equipo ' . $teamNumber;
    }

    return $labels;
}

function repo_grouped_team_players(int $matchId): array
{
    $players = repo_match_participants($matchId);
    $grouped = [];
    foreach ($players as $p) {
        $team = $p['team_number'] !== null ? (int) $p['team_number'] : 0;
        if ($team < 1) {
            continue;
        }
        if (!isset($grouped[$team])) {
            $grouped[$team] = array_fill_keys(player_formation_lines(), []);
        }
        if (!empty($p['is_substitute'])) {
            $grouped[$team]['SUP'][] = $p;
            continue;
        }
        $line = $p['assigned_position'] ?: 'MED';
        if (!isset($grouped[$team][$line])) {
            $line = 'MED';
        }
        $grouped[$team][$line][] = $p;
    }
    foreach ($grouped as &$lines) {
        foreach ($lines as &$linePlayers) {
            usort($linePlayers, static function (array $a, array $b): int {
                $formationOrderA = $a['formation_line_order'] !== null ? (int) $a['formation_line_order'] : 999;
                $formationOrderB = $b['formation_line_order'] !== null ? (int) $b['formation_line_order'] : 999;
                $lineupOrderA = $a['lineup_order'] !== null ? (int) $a['lineup_order'] : 999;
                $lineupOrderB = $b['lineup_order'] !== null ? (int) $b['lineup_order'] : 999;
                return ($formationOrderA <=> $formationOrderB)
                    ?: ($lineupOrderA <=> $lineupOrderB)
                    ?: strcasecmp((string) $a['name'], (string) $b['name']);
            });
        }
        unset($linePlayers);
    }
    unset($lines);
    ksort($grouped);
    return $grouped;
}

function repo_team_totals(int $matchId): array
{
    $stmt = db()->prepare(
        'SELECT mp.team_number, p.*
         FROM match_players mp
         INNER JOIN players p ON p.id = mp.player_id
         WHERE mp.match_id = :mid AND mp.team_number IS NOT NULL AND mp.is_substitute = 0
         ORDER BY mp.team_number ASC, p.name ASC'
    );
    $stmt->execute(['mid' => $matchId]);
    $totals = [];
    foreach ($stmt->fetchAll() as $row) {
        $team = (int) $row['team_number'];
        if (!isset($totals[$team])) {
            $totals[$team] = [
                'players' => 0,
                'total_skill' => 0.0,
                'slow_count' => 0,
            ];
        }
        $totals[$team]['players']++;
        $totals[$team]['total_skill'] += player_overall_rating($row);
        if (player_is_low_rhythm($row)) {
            $totals[$team]['slow_count']++;
        }
    }
    return $totals;
}

function repo_player_result_adjustments(array $playerIds, int $excludeMatchId = 0): array
{
    $playerIds = array_values(array_unique(array_filter(array_map('intval', $playerIds), static fn(int $id): bool => $id > 0)));
    if (!$playerIds) {
        return [];
    }

    $pdo = db();
    $playersJsonColumn = null;
    if (schema_column_exists($pdo, 'match_teams', 'formation_data')) {
        $playersJsonColumn = 'formation_data';
    } elseif (schema_column_exists($pdo, 'match_teams', 'players_json')) {
        $playersJsonColumn = 'players_json';
    }
    if ($playersJsonColumn === null) {
        return [];
    }

    $tracked = array_fill_keys($playerIds, true);
    $rows = $pdo->query(
        "SELECT mt.match_id, mt.team_number, mt.total_skill, mt.$playersJsonColumn AS players_json, mt.goals
         FROM match_teams mt
         INNER JOIN matches m ON m.id = mt.match_id
         WHERE m.status = 'finalizado'
           AND mt.$playersJsonColumn IS NOT NULL
           AND mt.$playersJsonColumn <> ''
         ORDER BY m.match_date DESC, mt.match_id DESC, mt.team_number ASC"
    )->fetchAll();

    $byMatch = [];
    foreach ($rows as $row) {
        $matchId = (int) ($row['match_id'] ?? 0);
        if ($matchId <= 0 || ($excludeMatchId > 0 && $matchId === $excludeMatchId)) {
            continue;
        }
        $byMatch[$matchId][] = $row;
    }

    $samples = [];
    foreach ($byMatch as $teams) {
        if (count($teams) !== 2) {
            continue;
        }
        $totalGoals = array_sum(array_map(static fn(array $team): int => (int) ($team['goals'] ?? 0), $teams));
        if ($totalGoals <= 0) {
            continue;
        }

        [$teamA, $teamB] = array_values($teams);
        $skillA = (float) ($teamA['total_skill'] ?? 0);
        $skillB = (float) ($teamB['total_skill'] ?? 0);
        $goalsA = (int) ($teamA['goals'] ?? 0);
        $goalsB = (int) ($teamB['goals'] ?? 0);
        $expectedA = max(-3.0, min(3.0, ($skillA - $skillB) * 0.35));
        $expectedB = -$expectedA;
        $actualA = max(-6.0, min(6.0, $goalsA - $goalsB));
        $actualB = -$actualA;

        foreach ([[$teamA, $actualA - $expectedA], [$teamB, $actualB - $expectedB]] as [$team, $surprise]) {
            $players = json_decode((string) ($team['players_json'] ?? ''), true);
            if (!is_array($players)) {
                continue;
            }
            $boundedSurprise = max(-4.0, min(4.0, (float) $surprise));
            foreach ($players as $player) {
                $playerId = (int) ($player['id'] ?? 0);
                if ($playerId <= 0 || !isset($tracked[$playerId])) {
                    continue;
                }
                if (!isset($samples[$playerId])) {
                    $samples[$playerId] = ['sum' => 0.0, 'matches' => 0];
                }
                $samples[$playerId]['sum'] += $boundedSurprise;
                $samples[$playerId]['matches']++;
            }
        }
    }

    $adjustments = [];
    foreach ($samples as $playerId => $sample) {
        $matches = (int) ($sample['matches'] ?? 0);
        if ($matches < 3) {
            continue;
        }
        $averageSurprise = (float) $sample['sum'] / max(1, $matches);
        $confidence = min(1.0, $matches / 10.0);
        $adjustment = max(-0.25, min(0.25, $averageSurprise * 0.08 * $confidence));
        if (abs($adjustment) < 0.03) {
            continue;
        }
        $adjustments[$playerId] = [
            'adjustment' => round($adjustment, 2),
            'matches' => $matches,
            'average_surprise' => round($averageSurprise, 2),
        ];
    }

    return $adjustments;
}
