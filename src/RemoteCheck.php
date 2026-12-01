<?php

namespace GlpiPlugin\Assetmgrstatus;

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access directly to this file");
}

/** Números do painel da URE. */
class RemoteCheck
{
    public const LATE_DAYS = 30;

    /** Máquinas na assistência técnica, da mais antiga para a mais nova. */
    public static function away(): array
    {
        global $DB;
        $schools = RemoteStatus::names('glpi_entities');
        $list    = [];
        foreach ($DB->request(['FROM' => RemoteMove::MOVES, 'WHERE' => ['kind' => 'tech', 'state' => 'applied']]) as $move) {
            foreach (RemoteMove::items((int) $move['id']) as $item) {
                if ((string) $item['status'] === 'out') {
                    $list[] = ['school' => $schools[(int) $move['entities_id']] ?? '', 'name' => (string) $item['item_name'], 'category' => (string) $item['category'],
                        'move' => (int) $move['id'], 'since' => substr((string) $move['date_request'], 0, 10)];
                }
            }
        }
        usort($list, static fn (array $a, array $b): int => strcmp($a['since'], $b['since']) ?: $a['move'] <=> $b['move']);
        return $list;
    }

    public static function days(string $since): int
    {
        return (int) max(0, floor((strtotime(date('Y-m-d')) - strtotime($since)) / 86400));
    }

    /** @return array<string, int> Problemas informados nos últimos 90 dias, do mais comum para o menos. */
    public static function problems(): array
    {
        global $DB;
        $count = [];
        $since = date('Y-m-d H:i:s', time() - 90 * 86400);
        foreach ($DB->request(['FROM' => RemoteStatus::REQUESTS, 'WHERE' => ['state' => 'applied', 'date_creation' => ['>', $since]]]) as $r) {
            if (preg_match('/^Problemas informados: ([^\n]*)\.$/u', strtok((string) $r['reason'], "\n") ?: '', $found)) {
                foreach (explode('; ', $found[1]) as $name) {
                    $count[$name] = ($count[$name] ?? 0) + 1;
                }
            }
        }
        arsort($count);
        return array_slice($count, 0, 10, true);
    }

    /** Painel da tela da URE. */
    public static function stats(array $machines): array
    {
        $schools = [];
        foreach (RemoteStatus::logins() as $id => $login) {
            if ((int) $login['id'] > 0 && (int) $login['is_active'] === 1) {
                $schools[$id] = ['id' => $id, 'name' => (string) $login['entity_name'], 'total' => 0, 'status' => []];
            }
        }
        foreach ($machines as $m) {
            if (isset($schools[$m['entities_id']])) {
                $schools[$m['entities_id']]['total']++;
                $schools[$m['entities_id']]['status'][$m['status']] = ($schools[$m['entities_id']]['status'][$m['status']] ?? 0) + 1;
            }
        }
        foreach ($schools as &$s) {
            $s['status'] = $s['status'] === [] ? new \stdClass() : $s['status'];
        }
        unset($s);
        $problems = [];
        foreach (self::problems() as $name => $n) {
            $problems[] = ['name' => (string) $name, 'count' => $n];
        }
        return ['schools' => array_values($schools), 'away' => self::away(), 'late' => self::LATE_DAYS, 'problems' => $problems];
    }
}
