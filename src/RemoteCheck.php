<?php

namespace GlpiPlugin\Assetmgrstatus;

use Throwable;

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access directly to this file");
}

/** Inventário do mês: a URE escolhe a escola e confirma, uma por uma, as máquinas que estão lá. E os números do painel da URE. */
class RemoteCheck
{
    public const TABLE = 'glpi_plugin_assetmgrstatus_remote_checks';
    public const LATE_DAYS = 30;
    private const NAMES = ['', 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];

    public static function month(): string
    {
        return date('Y-m');
    }

    public static function validMonth($value): bool
    {
        return is_string($value) && preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])$/D', $value) === 1;
    }

    public static function monthName(string $month): string
    {
        return self::validMonth($month) ? self::NAMES[(int) substr($month, 5)] . ' de ' . substr($month, 0, 4) : $month;
    }

    /** @return array<string, array<string, mixed>> "itemtype#id" => confirmação do mês. */
    public static function rows(string $month): array
    {
        global $DB;
        $rows = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['month' => $month]]) as $row) {
            $rows[$row['itemtype'] . '#' . $row['items_id']] = $row;
        }
        return $rows;
    }

    /** Confirmações feitas pela URE na página. Sem acesso válido não entra. Repetida não faz nada; máquina de outra escola ou fora é ignorada. */
    public static function ingest(array $batch): int
    {
        global $DB;
        $month = $batch['month'] ?? null;
        // Aceita o mês anterior: a confirmação do último dia pode chegar depois da virada.
        if (!self::validMonth($month) || !in_array($month, [self::month(), date('Y-m', strtotime('first day of last month'))], true)) {
            return 0;
        }
        if (!RemoteStatus::validAdmin($batch)) {
            RemoteStatus::log('login', 'Inventário do mês: confirmação descartada, o acesso da URE não vale mais');
            return 0;
        }
        $entityId = (int) ($batch['entity'] ?? -1);
        $login    = $DB->request(['FROM' => RemoteStatus::LOGINS, 'WHERE' => ['entities_id' => $entityId], 'LIMIT' => 1])->current();
        if (!is_array($login) || (int) $login['is_active'] !== 1) {
            return 0;
        }
        $done  = self::rows($month);
        $count = 0;
        foreach (array_slice((array) ($batch['ids'] ?? []), 0, 100) as $id) {
            $machine = RemoteStatus::machine(is_scalar($id) ? (int) $id : 0);
            if ($machine === null || $machine['entities_id'] !== $entityId || $machine['locked'] || isset($done[$machine['itemtype'] . '#' . $machine['id']])) {
                continue;
            }
            try {
                $DB->insert(self::TABLE, ['month' => $month, 'entities_id' => $entityId, 'itemtype' => $machine['itemtype'], 'items_id' => $machine['id'],
                    'requester' => RemoteStatus::text($batch['by'] ?? '', 255), 'date_creation' => date('Y-m-d H:i:s')]);
                $done[$machine['itemtype'] . '#' . $machine['id']] = true;
                $count++;
            } catch (Throwable $e) {
                // Chave única: outra sincronização já gravou. Qualquer outro erro precisa aparecer.
                if (!isset(self::rows($month)[$machine['itemtype'] . '#' . $machine['id']])) {
                    throw $e;
                }
            }
        }
        return $count;
    }

    /**
     * Situação por escola. Máquina fora da escola ou não localizada não entra na conta do inventário.
     * @return array<int, array<string, mixed>> Entidade => números e máquinas não confirmadas.
     */
    public static function summary(array $machines, string $month): array
    {
        $rows   = self::rows($month);
        $result = [];
        foreach (RemoteStatus::logins() as $entityId => $login) {
            if ((int) $login['id'] > 0 && (int) $login['is_active'] === 1) {
                $result[$entityId] = ['name' => (string) $login['entity_name'], 'total' => 0, 'expected' => 0, 'checked' => 0, 'status' => [], 'missing' => []];
            }
        }
        foreach ($machines as $m) {
            $s = &$result[$m['entities_id']];
            if ($s === null) {
                unset($result[$m['entities_id']], $s);
                continue;
            }
            $s['total']++;
            $s['status'][$m['status']] = ($s['status'][$m['status']] ?? 0) + 1;
            $ok = isset($rows[$m['itemtype'] . '#' . $m['id']]);
            // Não localizada já foi respondida: não fica cobrando a escola.
            if ($ok || (!$m['locked'] && $m['status'] !== 'Não localizado')) {
                $s['expected']++;
                if ($ok) {
                    $s['checked']++;
                } else {
                    $s['missing'][] = $m;
                }
            }
            unset($s);
        }
        return $result;
    }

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
        foreach (self::summary($machines, self::month()) as $id => $s) {
            unset($s['missing']);
            $s['id'] = $id;
            $s['status'] = $s['status'] === [] ? new \stdClass() : $s['status'];
            $schools[] = $s;
        }
        $problems = [];
        foreach (self::problems() as $name => $n) {
            $problems[] = ['name' => (string) $name, 'count' => $n];
        }
        return ['month' => self::monthName(self::month()), 'schools' => $schools, 'away' => self::away(), 'late' => self::LATE_DAYS, 'problems' => $problems];
    }
}
