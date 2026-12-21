<?php

namespace GlpiPlugin\Assetmgrstatus;

use GLPIKey;
use RuntimeException;
use Session;
use Throwable;

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access directly to this file");
}

/**
 * Transferências feitas na página das escolas.
 *  - ure:  espera aprovação; aprovada, cria o card no Tralla (aguardando liberação) e envia o relatório.
 *  - tech: assistência técnica. Só registra e deixa Em manutenção até a escola confirmar a volta.
 * A máquina continua na entidade da escola, travada na página enquanto estiver fora.
 */
class RemoteMove
{
    public const MOVES = 'glpi_plugin_assetmgrstatus_remote_moves';
    public const ITEMS = 'glpi_plugin_assetmgrstatus_remote_move_items';
    public const KINDS = ['ure' => 'URE', 'tech' => 'Assistência Técnica'];
    public const MAX_ITEMS = 50;

    /** @var null|callable Trocas usadas nos testes. */
    public static $cardMaker = null;
    public static $cardOpen  = null;
    public static $mailer    = null;
    public static $cardReady = null;
    public static $readyMailer = null;

    public static function get(int $id): ?array
    {
        global $DB;
        $row = $DB->request(['FROM' => self::MOVES, 'WHERE' => ['id' => $id], 'LIMIT' => 1])->current();
        return is_array($row) ? $row : null;
    }

    public static function items(int $moveId): array
    {
        global $DB;
        return array_values(iterator_to_array($DB->request(['FROM' => self::ITEMS, 'WHERE' => ['moves_id' => $moveId], 'ORDER' => ['id ASC']]), false));
    }

    /** @return array<string, array{kind: string, status: string}> Máquinas esperando aprovação ou fora da escola. */
    public static function openItems(): array
    {
        global $DB;
        $open  = [];
        $kinds = [];
        foreach ($DB->request(['FROM' => self::ITEMS, 'WHERE' => ['status' => ['waiting', 'out']]]) as $item) {
            $moveId = (int) $item['moves_id'];
            $kinds[$moveId] ??= (string) (self::get($moveId)['kind'] ?? '');
            $open[$item['itemtype'] . '#' . $item['items_id']] = ['kind' => $kinds[$moveId], 'status' => (string) $item['status'],
                'ready' => !empty($item['ready_at']), 'id' => (int) $item['id'], 'moves_id' => $moveId];
        }
        return $open;
    }

    /** Texto mostrado na página para a máquina travada. */
    public static function where(array $open): string
    {
        return $open['status'] === 'waiting' ? 'Aguardando a URE aprovar' : ($open['kind'] === 'tech' ? 'Na assistência técnica' : ($open['ready'] ? 'Pronta para retirar na URE' : 'Na URE'));
    }

    /** Nome completo em maiúsculas, ou '' quando não dá para aceitar. */
    public static function cleanName($value): string
    {
        $name = mb_strtoupper((string) preg_replace('/\s+/u', ' ', RemoteStatus::text($value, 120)));
        if (!preg_match("/^[\p{L}'.\- ]+$/u", $name)) {
            return '';
        }
        $words = array_filter(explode(' ', $name), static fn (string $w): bool => mb_strlen($w) >= 2);
        return count($words) >= 2 ? $name : '';
    }

    /** CPF ou RG (padrão de SP) só com os caracteres, depois de conferir o dígito. '' quando é inválido. */
    public static function cleanDocument(string $type, $value): string
    {
        $raw = strtoupper((string) preg_replace('/[^0-9Xx]/', '', is_scalar($value) ? (string) $value : ''));
        if ($type === 'CPF') {
            if (!preg_match('/^[0-9]{11}$/D', $raw) || preg_match('/^(.)\1{10}$/D', $raw)) {
                return '';
            }
            for ($length = 9; $length <= 10; $length++) {
                $sum = 0;
                for ($i = 0; $i < $length; $i++) {
                    $sum += (int) $raw[$i] * ($length + 1 - $i);
                }
                if (($sum * 10 % 11) % 10 !== (int) $raw[$length]) {
                    return '';
                }
            }
            return $raw;
        }
        if ($type !== 'RG' || !preg_match('/^[0-9]{8}[0-9X]$/D', $raw) || preg_match('/^(.)\1{7}/D', $raw)) {
            return '';
        }
        $sum = 0;
        for ($i = 0; $i < 8; $i++) {
            $sum += (int) $raw[$i] * ($i + 2);
        }
        $digit = (11 - $sum % 11) % 11;
        return ($digit === 10 ? 'X' : (string) $digit) === $raw[8] ? $raw : '';
    }

    public static function formatDocument(string $type, string $raw): string
    {
        return $type === 'CPF' ? (string) preg_replace('/^(.{3})(.{3})(.{3})(.{2})$/', '$1.$2.$3-$4', $raw)
            : (string) preg_replace('/^(.{2})(.{3})(.{3})(.)$/', '$1.$2.$3-$4', $raw);
    }

    /** Documento da pessoa. Fora do GLPI (e-mail) e nas listas, só os 3 primeiros números aparecem. */
    public static function document(array $move, bool $full = false): string
    {
        $encrypted = (string) ($move['document_encrypted'] ?? '');
        $raw = $encrypted === '' ? '' : (string) (new GLPIKey())->decrypt($encrypted);
        if ($raw === '') {
            return '';
        }
        if (!$full) {
            $raw = substr($raw, 0, 3) . str_repeat('*', strlen($raw) - 3);
        }
        return $move['document_type'] . ' ' . self::formatDocument((string) $move['document_type'], $raw);
    }

    /** Guarda a transferência pedida pela escola. A da assistência já vale; a da URE espera aprovação. */
    public static function ingest(array $m): bool
    {
        global $DB;
        $uuid = is_string($m['uuid'] ?? null) ? $m['uuid'] : '';
        if (!preg_match('/^[a-f0-9]{32}$/D', $uuid) || RemoteStatus::exists(self::MOVES, $uuid)) {
            return false;
        }
        $entityId = (int) ($m['entity'] ?? -1);
        $kind     = is_string($m['kind'] ?? null) && isset(self::KINDS[$m['kind']]) ? $m['kind'] : '';
        $login    = $DB->request(['FROM' => RemoteStatus::LOGINS, 'WHERE' => ['entities_id' => $entityId], 'LIMIT' => 1])->current();
        $at       = strtotime(RemoteStatus::text($m['at'] ?? '', 40));
        $note     = '';
        $userId   = isset($m['user']) && RemoteStatus::validAdmin($m) ? (int) $m['user'] : 0;
        if (isset($m['user']) && $userId === 0) {
            $note = 'O acesso da URE não vale mais.';
        } elseif (!is_array($login) || (int) $login['is_active'] !== 1) {
            $note = 'O login desta escola está desativado.';
        } elseif ($kind === '') {
            $note = 'Destino inválido.';
        }
        $accepted = [];
        $skipped  = [];
        foreach ($note === '' ? array_slice((array) ($m['items'] ?? []), 0, self::MAX_ITEMS) : [] as $row) {
            $id      = is_array($row) ? (int) ($row['id'] ?? 0) : 0;
            $machine = RemoteStatus::machine($id);
            $problem = RemoteStatus::problem($machine, $entityId, RemoteStatus::text($row['base'] ?? '', 24));
            if (isset($accepted[$id])) {
                continue;
            }
            if ($problem === null && $machine['status'] === RemoteStatus::LOCKED_STATUS) {
                $problem = ['invalid', 'está Inservível: só a URE pode mudar.'];
            }
            if ($problem !== null) {
                $skipped[] = ($machine !== null && $machine['entities_id'] === $entityId ? $machine['name'] : 'Máquina') . ': ' . $problem[1];
                continue;
            }
            $accepted[$id] = $machine;
        }
        $person   = self::cleanName($m['person'] ?? '');
        $docType  = in_array($m['doc_type'] ?? '', ['CPF', 'RG'], true) ? $m['doc_type'] : '';
        $document = self::cleanDocument($docType, $m['doc'] ?? '');
        if ($note === '' && $accepted === []) {
            $note = 'Nenhuma máquina pôde ser transferida. ' . implode(' ', $skipped);
        } elseif ($note === '' && $person === '') {
            $note = 'Informe o nome completo da pessoa responsável.';
        } elseif ($note === '' && $document === '') {
            $note = 'CPF ou RG inválido.';
        } elseif ($skipped !== []) {
            $note = 'Ficaram de fora: ' . implode(' ', $skipped);
        }
        $valid = $accepted !== [] && $person !== '' && $document !== '';
        $state = !$valid ? 'invalid' : ($kind === 'tech' ? 'applied' : 'pending');
        $categories = $valid ? RemoteStatus::categories(array_keys($accepted)) : [];
        $DB->beginTransaction();
        try {
            $DB->insert(self::MOVES, [
                'uuid' => $uuid, 'entities_id' => max(0, $entityId), 'kind' => $kind, 'reason' => '',
                'person' => $valid ? $person : '', 'document_type' => $valid ? $docType : '',
                'document_encrypted' => $valid ? (new GLPIKey())->encrypt($document) : null,
                'requester' => RemoteStatus::text($m['by'] ?? '', 255), 'via' => RemoteStatus::text($m['via'] ?? '', 255),
                'state' => $state, 'note' => mb_substr($note, 0, 500), 'users_id' => 0,
                'date_request' => date('Y-m-d H:i:s', $at !== false && $at <= time() + 300 ? $at : time()),
                'date_creation' => date('Y-m-d H:i:s'),
            ]);
            $moveId = (int) $DB->insertId();
            foreach ($valid ? $accepted : [] as $id => $machine) {
                $status = 'waiting';
                if ($kind === 'tech') {
                    $status = self::toMaintenance($machine, [], 'Enviado pela ' . ($userId > 0 ? 'URE' : 'escola') . ' à assistência técnica. Transferência #' . $moveId
                        . ', responsável ' . $person . ', por ' . RemoteStatus::text($m['by'] ?? '', 120) . ' · ' . RemoteStatus::text($m['via'] ?? '', 120) . '.', $userId) ? 'out' : 'dropped';
                }
                $DB->insert(self::ITEMS, [
                    'moves_id' => $moveId, 'itemtype' => $machine['itemtype'], 'items_id' => $id, 'item_name' => mb_substr($machine['name'], 0, 255),
                    'serial' => mb_substr($machine['serial'], 0, 255), 'category' => mb_substr($categories[$id] ?? $machine['type'], 0, 255),
                    'base' => $machine['base'], 'status' => $status, 'states_id_before' => (int) $machine['states_id'],
                ]);
            }
            $DB->commit();
        } catch (Throwable $e) {
            $DB->rollBack();
            if (RemoteStatus::exists(self::MOVES, $uuid)) {
                return false;
            }
            throw $e;
        }
        return true;
    }

    private static function toMaintenance(array $machine, array $problems, string $reason, int $userId): bool
    {
        $record = $machine['record'];
        return MaintenanceRecord::saveRecord(
            (string) $machine['itemtype'],
            (int) $machine['id'],
            MaintenanceRecord::STATUS_MANUTENCAO,
            ($problems !== [] ? 'Problemas informados: ' . implode('; ', $problems) . ".\n\n" : '') . $reason,
            $problems !== [] ? RemoteStatus::components($problems, $machine['type']) : (is_array($kept = json_decode((string) ($record['components'] ?? ''), true)) ? $kept : []),
            [],
            (int) ($record['users_id_tech'] ?? 0),
            $record['expected_return_date'] ?? null,
            0,
            $userId
        );
    }

    /** Aprova ou recusa a transferência para a URE. Aprovar cria o card no Tralla. */
    public static function decide(int $id, bool $approve, string $note = '', int $userId = 0): string
    {
        global $DB;
        if (!($userId > 0 ? RemoteStatus::userCanManage($userId) : RemoteStatus::canManage())) {
            throw new RuntimeException('Sem permissão para decidir transferências das escolas.');
        }
        $move = self::get($id);
        if ($move === null || (string) $move['kind'] !== 'ure') {
            throw new RuntimeException('Transferência não encontrada.');
        }
        $author = $userId > 0 ? $userId : (int) Session::getLoginUserID();
        $note   = RemoteStatus::text($note, 300);
        $state  = $approve ? 'applied' : 'rejected';
        $DB->beginTransaction();
        try {
            $DB->update(self::MOVES, ['state' => $state, 'users_id' => $author, 'date_decision' => date('Y-m-d H:i:s')]
                + ($note !== '' ? ['note' => $note] : []), ['id' => $id, 'state' => 'pending']);
            if (RemoteStatus::affectedRows() !== 1) {
                throw new RuntimeException('Esta transferência já foi decidida.');
            }
            if (!$approve) {
                $DB->update(self::ITEMS, ['status' => 'dropped'], ['moves_id' => $id, 'status' => 'waiting']);
                $DB->commit();
                return $state;
            }
            $problems = array_values(array_filter(explode('; ', (string) $move['reason'])));
            $assets   = [];
            $skipped  = [];
            foreach (self::items($id) as $item) {
                $machine = RemoteStatus::machine((int) $item['items_id']);
                $problem = RemoteStatus::problem($machine, (int) $move['entities_id'], (string) $item['base'], $id);
                $ok = $problem === null && self::toMaintenance($machine, array_values(array_intersect($problems, RemoteStatus::problemsFor($machine['type']))),
                    'Transferido pela escola para a URE. Transferência #' . $id . ((string) $move['person'] !== '' ? ', responsável ' . $move['person'] : '') . ', por ' . $move['requester'] . ' · ' . $move['via'] . '.', $author);
                $DB->update(self::ITEMS, ['status' => $ok ? 'out' : 'dropped'], ['id' => (int) $item['id']]);
                if ($ok) {
                    $assets[] = ['itemtype' => (string) $item['itemtype'], 'id' => (int) $item['items_id'], 'name' => (string) $item['item_name'],
                        'serial' => (string) $item['serial'], 'category' => (string) $item['category']];
                } else {
                    $skipped[] = $item['item_name'] . ': ' . ($problem[1] ?? 'o plugin não aceitou a mudança.');
                }
            }
            if ($assets === []) {
                $state = 'conflict';
                $DB->update(self::MOVES, ['state' => $state, 'note' => mb_substr(implode(' ', $skipped), 0, 500)], ['id' => $id]);
                $DB->commit();
                return $state;
            }
            $cardId = self::makeCard($move, $assets, $author);
            $notes  = implode(' ', array_filter([$note, $skipped !== [] ? 'Ficaram de fora: ' . implode(' ', $skipped) : '']));
            $DB->update(self::MOVES, ['tralla_cards_id' => $cardId] + ($notes !== '' ? ['note' => mb_substr($notes, 0, 500)] : []), ['id' => $id]);
            $DB->commit();
        } catch (Throwable $e) {
            $DB->rollBack();
            throw $e;
        }
        // O card já existe: e-mail que falhar não desfaz a aprovação, a tarefa automática tenta de novo.
        self::sendReport($id);
        return $state;
    }

    /** Assistência: dá para desfazer enquanto há máquina fora. URE: só a recusa (aprovada já virou card no Tralla). */
    public static function canUndo(array $move): bool
    {
        $recent = strtotime((string) ($move['date_decision'] ?? '') ?: (string) $move['date_creation']) > time() - 48 * 3600;
        return $recent && ((string) $move['kind'] === 'tech' ? (string) $move['state'] === 'applied'
            : (string) $move['kind'] === 'ure' && (string) $move['state'] === 'rejected');
    }

    /**
     * Assistência técnica: as máquinas ainda fora voltam ao status de antes. URE recusada: volta a
     * esperar aprovação. Vale tudo ou nada.
     */
    public static function undo(int $id, int $userId = 0): string
    {
        global $DB;
        if (!($userId > 0 ? RemoteStatus::userCanManage($userId) : RemoteStatus::canManage())) {
            throw new RuntimeException('Sem permissão para desfazer transferências das escolas.');
        }
        $author = $userId > 0 ? $userId : (int) Session::getLoginUserID();
        $move   = self::get($id);
        if ($move === null || !self::canUndo($move)) {
            throw new RuntimeException('Esta transferência não pode ser desfeita.');
        }
        $tech  = (string) $move['kind'] === 'tech';
        $state = $tech ? 'undone' : 'pending';
        $DB->beginTransaction();
        try {
            $DB->update(self::MOVES, ['state' => $state, 'users_id' => $tech ? $author : 0, 'date_decision' => $tech ? date('Y-m-d H:i:s') : null, 'note' => ''],
                ['id' => $id, 'state' => (string) $move['state']]);
            if (RemoteStatus::affectedRows() !== 1) {
                throw new RuntimeException('Esta transferência já foi desfeita.');
            }
            $count = 0;
            foreach (self::items($id) as $item) {
                $machine = RemoteStatus::machine((int) $item['items_id']);
                if ($tech && (string) $item['status'] === 'out') {
                    $problem = $machine === null || $machine['entities_id'] !== (int) $move['entities_id'] ? 'não está mais nesta escola.'
                        : RemoteStatus::undoChange((string) $item['itemtype'], (int) $item['items_id'], 'Transferência #' . $id . ',',
                            (int) ($item['states_id_before'] ?? 0), $author);
                    $next = 'dropped';
                } elseif (!$tech && (string) $item['status'] === 'dropped') {
                    $problem = RemoteStatus::problem($machine, (int) $move['entities_id'], (string) $item['base'])[1] ?? null;
                    $next = 'waiting';
                } else {
                    continue;
                }
                if ($problem !== null) {
                    throw new RuntimeException('Não desfeito: ' . $item['item_name'] . ': ' . $problem);
                }
                $DB->update(self::ITEMS, ['status' => $next], ['id' => (int) $item['id']]);
                $count++;
            }
            if ($count === 0) {
                throw new RuntimeException('Não desfeito: todas as máquinas já voltaram.');
            }
            $DB->commit();
        } catch (Throwable $e) {
            $DB->rollBack();
            throw $e;
        }
        return $state;
    }

    /** O retorno foi desfeito: a máquina continua na assistência. */
    public static function reopenItem(int $itemId): void
    {
        global $DB;
        $item = $DB->request(['FROM' => self::ITEMS, 'WHERE' => ['id' => $itemId], 'LIMIT' => 1])->current();
        if (is_array($item)) {
            $DB->update(self::ITEMS, ['status' => 'out', 'status_back' => '', 'date_back' => null], ['id' => $itemId]);
            $DB->update(self::MOVES, ['state' => 'applied'], ['id' => (int) $item['moves_id'], 'state' => 'done']);
        }
    }

    private static function makeCard(array $move, array $assets, int $author): int
    {
        $text = 'Transferência #' . $move['id'] . ' pela página das escolas, pedida por ' . $move['requester'] . ' (' . $move['via'] . ').'
            . ((string) $move['person'] !== '' ? ' Responsável: ' . $move['person'] . '.' : '') . ((string) $move['reason'] !== '' ? ' Problemas: ' . $move['reason'] . '.' : '');
        if (self::$cardMaker !== null) {
            return (self::$cardMaker)((int) $move['entities_id'], $assets, $text, $author);
        }
        if (!class_exists('PluginTrallaCard') || !method_exists('PluginTrallaCard', 'createFromSchool')) {
            throw new RuntimeException('O Tralla não está ativo ou atualizado: a transferência continua esperando.');
        }
        return \PluginTrallaCard::createFromSchool((int) (RemoteStatus::settings()['tralla_board'] ?? 1) ?: 1, (int) $move['entities_id'], $assets, $text, $author);
    }

    /** A escola confirma que a máquina voltou da assistência e diz como ela está. */
    public static function ingestReturn(array $change, array $machine, string $sheet, array $problems): ?string
    {
        global $DB;
        $open = self::openItems()[$machine['itemtype'] . '#' . $machine['id']] ?? null;
        if ($open === null || $open['kind'] !== 'tech' || $open['status'] !== 'out') {
            return 'A máquina não está na assistência técnica.';
        }
        $DB->update(self::ITEMS, ['status' => 'back', 'status_back' => $sheet, 'date_back' => date('Y-m-d H:i:s')], ['id' => $open['id'], 'status' => 'out']);
        if (RemoteStatus::affectedRows() !== 1) {
            return 'A volta desta máquina já foi confirmada.';
        }
        self::finishIfDone($open['moves_id']);
        return null;
    }

    private static function finishIfDone(int $moveId): void
    {
        global $DB;
        foreach (self::items($moveId) as $item) {
            if (in_array((string) $item['status'], ['waiting', 'out'], true)) {
                return;
            }
        }
        $DB->update(self::MOVES, ['state' => 'done'], ['id' => $moveId, 'state' => 'applied']);
    }

    /** Destrava o que o Tralla já concluiu e reenvia relatórios que falharam. */
    public static function maintain(): void
    {
        global $DB;
        foreach ($DB->request(['FROM' => self::MOVES, 'WHERE' => ['kind' => 'ure', 'state' => 'applied']]) as $move) {
            foreach (self::items((int) $move['id']) as $item) {
                if ((string) $item['status'] === 'out' && self::isCardOpen((string) $item['itemtype'], (int) $item['items_id']) === false) {
                    $DB->update(self::ITEMS, ['status' => 'back', 'date_back' => date('Y-m-d H:i:s')], ['id' => (int) $item['id']]);
                }
            }
            self::notifyReady($move);
            self::finishIfDone((int) $move['id']);
        }
        foreach ($DB->request(['FROM' => self::MOVES, 'WHERE' => ['kind' => 'ure', 'state' => ['applied', 'done'], 'report_sent_at' => null]]) as $move) {
            $decided = strtotime((string) $move['date_decision']);
            $tried   = strtotime((string) ($move['report_tried_at'] ?? ''));
            // Reenvio a cada 10 minutos, por até 7 dias.
            if ((int) $move['tralla_cards_id'] > 0 && $decided > time() - 7 * 86400 && ($tried === false || $tried < time() - 600)) {
                self::sendReport((int) $move['id']);
            }
        }
    }

    /** Card na Retirada: avisa a escola uma vez por máquina. Se o e-mail falhar, tenta de novo em 10 minutos. */
    private static function notifyReady(array $move): void
    {
        global $DB;
        $ready = [];
        foreach (self::items((int) $move['id']) as $item) {
            $tried = strtotime((string) ($item['ready_tried_at'] ?? ''));
            if ((string) $item['status'] === 'out' && empty($item['ready_at']) && ($tried === false || $tried < time() - 600)
                && self::isCardReady((string) $item['itemtype'], (int) $item['items_id'])) {
                $ready[] = $item;
            }
        }
        if ($ready === []) {
            return;
        }
        // Central de Avisos: desligado, pausado ou fora do horário, espera (a tarefa tenta de novo depois).
        $espera = assetmgrstatus_aviso_situacao('pronto');
        if ($espera !== '') {
            assetmgrstatus_aviso_log('pronto', ['escola #' . (int) $move['entities_id']], 'Transferência #' . $move['id'] . ': ' . count($ready) . ' máquina(s) pronta(s)', 'bloqueado', $espera);
            return;
        }
        $ids = array_map(static fn (array $i): int => (int) $i['id'], $ready);
        $now = date('Y-m-d H:i:s');
        try {
            $to = self::schoolEmails((int) $move['entities_id']);
            if ($to === []) {
                throw new RuntimeException('a escola não tem e-mail nos contatos do Tralla.');
            }
            if (self::$readyMailer !== null) {
                (self::$readyMailer)($to, $move, $ready);
            } else {
                self::mailReady($to, $move, $ready);
            }
            $DB->update(self::ITEMS, ['ready_at' => $now, 'ready_tried_at' => $now], ['id' => $ids]);
            assetmgrstatus_aviso_log('pronto', $to, 'Transferência #' . $move['id'] . ': ' . count($ready) . ' máquina(s) pronta(s) para retirar', 'enviado');
            RemoteStatus::log('sync', 'Transferência #' . $move['id'] . ': escola avisada que ' . count($ready) . ' máquina(s) estão prontas para retirar (' . implode(', ', $to) . ')');
        } catch (Throwable $e) {
            $first = empty($ready[0]['ready_tried_at']);
            if ($first) {
                assetmgrstatus_aviso_log('pronto', ['escola #' . (int) $move['entities_id']], 'Transferência #' . $move['id'], 'falhou', mb_substr($e->getMessage(), 0, 200));
            }
            $DB->update(self::ITEMS, ['ready_tried_at' => $now], ['id' => $ids]);
            if ($first) {
                RemoteStatus::log('error', 'Transferência #' . $move['id'] . ': aviso de retirada não enviado, ' . $e->getMessage());
            }
        }
    }

    private static function isCardReady(string $itemtype, int $itemsId): bool
    {
        if (self::$cardReady !== null) {
            return (bool) (self::$cardReady)($itemtype, $itemsId);
        }
        return class_exists('PluginTrallaAsset') && method_exists('PluginTrallaAsset', 'isReadyForWithdrawal')
            && \PluginTrallaAsset::isReadyForWithdrawal($itemtype, $itemsId);
    }

    /** null = o Tralla não está disponível para responder: a máquina continua travada. */
    private static function isCardOpen(string $itemtype, int $itemsId): ?bool
    {
        if (self::$cardOpen !== null) {
            return (self::$cardOpen)($itemtype, $itemsId);
        }
        return class_exists('PluginTrallaAsset') && method_exists('PluginTrallaAsset', 'hasOpenCard')
            ? \PluginTrallaAsset::hasOpenCard($itemtype, $itemsId) : null;
    }

    // ---- Relatório ----

    public static function data(int $id): ?array
    {
        $move = self::get($id);
        if ($move === null) {
            return null;
        }
        $schools = RemoteStatus::names('glpi_entities');
        $code    = '';
        if ((int) $move['tralla_cards_id'] > 0 && class_exists('PluginTrallaAsset') && method_exists('PluginTrallaAsset', 'cardCode')) {
            $code = (string) \PluginTrallaAsset::cardCode((int) $move['tralla_cards_id']);
        }
        $approver = '';
        if ((int) $move['users_id'] > 0 && function_exists('getUserName')) {
            $approver = (string) getUserName((int) $move['users_id']);
        }
        return [
            'move' => $move, 'school' => $schools[(int) $move['entities_id']] ?? '', 'code' => $code, 'approver' => $approver,
            'items' => array_values(array_filter(self::items($id), static fn (array $i): bool => !in_array((string) $i['status'], ['dropped', 'waiting'], true))),
        ];
    }

    /** @return string[] E-mails da escola e os fixos da configuração. */
    public static function recipients(int $entityId): array
    {
        $fixed = preg_split('/\s+/', (string) (RemoteStatus::settings()['report_emails'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return array_values(array_unique(array_merge(self::schoolEmails($entityId), array_filter($fixed, static fn (string $e): bool => filter_var($e, FILTER_VALIDATE_EMAIL) !== false))));
    }

    /** @return string[] Contatos da escola no Tralla ou, sem nenhum, os e-mails do login. */
    public static function schoolEmails(int $entityId): array
    {
        global $DB;
        $emails = [];
        if ($DB->tableExists('glpi_plugin_tralla_entity_contacts')) {
            foreach ($DB->request(['FROM' => 'glpi_plugin_tralla_entity_contacts', 'WHERE' => ['entities_id' => $entityId, 'type' => 'email']]) as $row) {
                $emails[] = mb_strtolower(trim((string) $row['value']));
            }
        }
        if ($emails === []) {
            $login  = $DB->request(['FROM' => RemoteStatus::LOGINS, 'WHERE' => ['entities_id' => $entityId], 'LIMIT' => 1])->current();
            $emails = preg_split('/\s+/', (string) ($login['emails'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        return array_values(array_unique(array_filter($emails, static fn (string $e): bool => filter_var($e, FILTER_VALIDATE_EMAIL) !== false)));
    }

    /** $manual: botão "Enviar relatório" — passa pela pausa e pelo horário da Central de Avisos, mas não por "desligado". */
    public static function sendReport(int $id, bool $manual = false): bool
    {
        global $DB;
        $now = date('Y-m-d H:i:s');
        $espera = assetmgrstatus_aviso_situacao('relatorio', $manual);
        if ($espera !== '') {
            assetmgrstatus_aviso_log('relatorio', [], 'Transferência #' . $id, 'bloqueado', $espera);
            if ($manual) {
                $DB->update(self::MOVES, ['report_error' => mb_substr($espera, 0, 500)], ['id' => $id]);
            }
            return false;   // sem marcar a tentativa: a tarefa automática manda quando puder
        }
        try {
            $data = self::data($id);
            $to   = $data === null ? [] : self::recipients((int) $data['move']['entities_id']);
            if ($to === []) {
                throw new RuntimeException('Nenhum e-mail para enviar: cadastre os contatos da escola e os e-mails do relatório.');
            }
            if (self::$mailer !== null) {
                (self::$mailer)($to, $data);
            } else {
                self::mail($to, $data);
            }
            $DB->update(self::MOVES, ['report_sent_at' => $now, 'report_tried_at' => $now, 'report_to' => mb_substr(implode(', ', $to), 0, 1000), 'report_error' => ''], ['id' => $id]);
            assetmgrstatus_aviso_log('relatorio', $to, 'Relatório da transferência #' . $id, 'enviado');
            return true;
        } catch (Throwable $e) {
            assetmgrstatus_aviso_log('relatorio', [], 'Relatório da transferência #' . $id, 'falhou', mb_substr($e->getMessage(), 0, 200));
            $DB->update(self::MOVES, ['report_tried_at' => $now, 'report_error' => mb_substr($e->getMessage(), 0, 500)], ['id' => $id]);
            return false;
        }
    }

    private static function h($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function date($value): string
    {
        return $value ? date('d/m/Y H:i', strtotime((string) $value)) : '—';
    }

    /** Mesmo visual do termo do Assignat-ure. */
    public static function pdf(array $data, bool $full = false): string
    {
        if (!class_exists('TCPDF')) {
            throw new RuntimeException('O servidor precisa do TCPDF para gerar o relatório.');
        }
        $move = $data['move'];
        $pdf  = new \TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->SetCreator('Inventário de Ativos');
        $pdf->SetTitle('Relatório de transferência #' . $move['id']);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(17, 17, 17);
        $pdf->SetAutoPageBreak(true, 18);
        $pdf->AddPage();
        $logo = dirname(__DIR__) . '/img/logo_ure.png';
        if (is_readable($logo)) {
            try {
                $pdf->Image('@' . file_get_contents($logo), 17, 17, 0, 18, 'PNG');
            } catch (Throwable $e) {
                // A logo é decorativa: sem ela o relatório sai do mesmo jeito.
            }
        }
        $pdf->SetTextColor(83, 96, 116);
        $pdf->SetFont('dejavusans', 'B', 8);
        $pdf->SetXY(60, 18);
        $pdf->Cell(133, 5, '[URE] INVENTÁRIO DE ATIVOS', 0, 1, 'R');
        $pdf->SetTextColor(17, 102, 178);
        $pdf->SetFont('dejavusans', 'B', 15);
        $pdf->SetX(60);
        $pdf->Cell(133, 8, 'Relatório de transferência', 0, 1, 'R');
        $pdf->SetTextColor(83, 96, 116);
        $pdf->SetFont('dejavusans', '', 8);
        $pdf->SetX(60);
        $pdf->Cell(133, 5, 'Transferência #' . $move['id'] . '  |  ' . self::date($move['date_decision']), 0, 1, 'R');
        $pdf->SetDrawColor(17, 111, 190);
        $pdf->SetLineWidth(.6);
        $pdf->Line(17, 39, 193, 39);
        $pdf->SetY(44);
        $pdf->SetTextColor(28, 51, 82);
        $pdf->SetFont('dejavusans', '', 9);
        $pdf->writeHTML('<table cellpadding="9" style="background-color:#f3f8fe;border-left:3px solid #1372bd"><tr><td>'
            . 'Este relatório registra a transferência dos equipamentos abaixo, da escola para a URE, para manutenção. '
            . 'Os equipamentos continuam no inventário da escola.</td></tr></table>', true, false, true, false, '');
        $facts = [
            ['ESCOLA', $data['school'] ?: '—', 'DESTINO', 'URE Jales'],
            ['RESPONSÁVEL PELA ENTREGA', $move['person'] ?: '—', 'DOCUMENTO', self::document($move, $full) ?: '—'],
            ['SOLICITADO POR', $move['requester'] . ' · ' . $move['via'], 'DATA DO PEDIDO', self::date($move['date_request'])],
            ['APROVADO POR', $data['approver'] ?: '—', 'DATA DA APROVAÇÃO', self::date($move['date_decision'])],
            ['CARD NO TRALLA', $data['code'] ?: '#' . $move['tralla_cards_id'], 'EQUIPAMENTOS', count($data['items'])],
        ];
        $html = '<table cellpadding="7" cellspacing="4" width="100%">';
        foreach ($facts as $f) {
            $html .= '<tr>';
            foreach ([[$f[0], $f[1]], [$f[2], $f[3]]] as [$label, $value]) {
                $html .= '<td width="50%" style="border:1px solid #d9e3f0"><span style="color:#61748f;font-size:8px"><b>' . self::h($label) . '</b></span><br><b>' . self::h($value) . '</b></td>';
            }
            $html .= '</tr>';
        }
        $html .= '</table>' . ((string) $move['reason'] !== '' ? '<p><b>Problemas informados:</b> ' . self::h($move['reason']) . '</p>' : '')
            . ((string) $move['note'] !== '' ? '<p><b>Observação:</b> ' . self::h($move['note']) . '</p>' : '');
        $pdf->writeHTML($html, true, false, true, false, '');
        $border = 'border-bottom:1px solid #dce5ef';
        $html = '<table cellpadding="6" width="100%" style="font-size:8.5px"><thead><tr style="background-color:#eaf3fc;color:#1b4c7e">'
            . '<th width="6%" style="' . $border . '"><b>#</b></th><th width="44%" style="' . $border . '"><b>EQUIPAMENTO</b></th>'
            . '<th width="25%" style="' . $border . '"><b>CATEGORIA</b></th><th width="25%" style="' . $border . '"><b>Nº DE SÉRIE</b></th></tr></thead><tbody>';
        foreach ($data['items'] as $n => $item) {
            $html .= '<tr nobr="true"><td width="6%" style="' . $border . '">' . ($n + 1) . '</td><td width="44%" style="' . $border . '"><b>' . self::h($item['item_name']) . '</b></td>'
                . '<td width="25%" style="' . $border . '">' . self::h($item['category']) . '</td><td width="25%" style="' . $border . '">' . self::h($item['serial'] ?: '—') . '</td></tr>';
        }
        $pdf->writeHTML($html . '</tbody></table>', true, false, true, false, '');
        return (string) $pdf->Output('', 'S');
    }

    private static function mail(array $to, array $data): void
    {
        global $CFG_GLPI;
        $from = trim((string) ($CFG_GLPI['from_email'] ?? '')) ?: trim((string) ($CFG_GLPI['admin_email'] ?? ''));
        if ($from === '') {
            throw new RuntimeException('Configure o e-mail remetente nas notificações do GLPI.');
        }
        $move = $data['move'];
        $fact = static fn (string $label, $value): string => '<tr><td style="color:#6b778c;padding:3px 12px 3px 0;vertical-align:top">' . self::h($label)
            . '</td><td style="padding:3px 0">' . self::h($value) . '</td></tr>';
        $list = '';
        foreach ($data['items'] as $item) {
            $list .= '<li>' . self::h($item['item_name']) . ' <span style="color:#6b778c">' . self::h(trim($item['category'] . ' · ' . $item['serial'], ' ·')) . '</span></li>';
        }
        $html = '<table width="100%" cellpadding="0" cellspacing="0" style="background:#ebeff2;font-family:Arial,sans-serif"><tr><td align="center" style="padding:24px 12px">'
            . '<table width="100%" cellpadding="0" cellspacing="0" style="background:#ffffff;border-radius:8px;color:#172b4d;font-size:14px;line-height:1.5;max-width:600px;text-align:left">'
            . '<tr><td style="border-bottom:4px solid #f18900;padding:20px 24px"><div style="color:#6b778c;font-size:11px;font-weight:bold">[URE] INVENTÁRIO DE ATIVOS</div>'
            . '<div style="font-size:20px;font-weight:bold">Transferência aprovada</div></td></tr><tr><td style="padding:20px 24px">'
            . '<p>A URE aprovou a transferência dos equipamentos abaixo para manutenção. O relatório completo está em anexo, em PDF.</p>'
            . '<table cellpadding="0" cellspacing="0" style="font-size:14px;margin:12px 0">'
            . $fact('Transferência:', '#' . $move['id']) . $fact('Escola:', $data['school']) . $fact('Solicitado por:', $move['requester'])
            . $fact('Aprovado por:', $data['approver']) . $fact('Data:', self::date($move['date_decision']))
            . ((string) $move['person'] !== '' ? $fact('Responsável pela entrega:', $move['person']) : '')
            . '</table><p style="margin:16px 0 4px"><strong>Equipamentos (' . count($data['items']) . ')</strong></p><ul style="margin:0;padding-left:20px">' . $list . '</ul>'
            . '</td></tr><tr><td style="background:#454d55;border-radius:0 0 8px 8px;color:#ffffff;font-size:12px;padding:12px 24px">Unidade Regional de Ensino de Jales</td></tr>'
            . '</table></td></tr></table>';
        $mailer = new \GLPIMailer();
        $email  = $mailer->getEmail();
        $email->from(new \Symfony\Component\Mime\Address($from, 'URE Inventário'));
        $email->to(...$to);
        $email->subject('[URE Jales] Transferência de equipamentos #' . $move['id'] . ' aprovada');
        $email->html($html);
        $email->text('Transferência #' . $move['id'] . ' aprovada. O relatório completo está no PDF em anexo.');
        $email->attach(self::pdf($data), 'transferencia-' . $move['id'] . '.pdf', 'application/pdf');
        if (!$mailer->send()) {
            throw new RuntimeException('O e-mail não foi enviado: ' . (string) $mailer->getError());
        }
    }

    private static function mailReady(array $to, array $move, array $items): void
    {
        global $CFG_GLPI;
        $from = trim((string) ($CFG_GLPI['from_email'] ?? '')) ?: trim((string) ($CFG_GLPI['admin_email'] ?? ''));
        if ($from === '') {
            throw new RuntimeException('configure o e-mail remetente nas notificações do GLPI.');
        }
        $list = '';
        foreach ($items as $item) {
            $list .= '<li>' . self::h($item['item_name']) . ' <span style="color:#6b778c">' . self::h(trim($item['category'] . ' · ' . $item['serial'], ' ·')) . '</span></li>';
        }
        $html = '<table width="100%" cellpadding="0" cellspacing="0" style="background:#ebeff2;font-family:Arial,sans-serif"><tr><td align="center" style="padding:24px 12px">'
            . '<table width="100%" cellpadding="0" cellspacing="0" style="background:#ffffff;border-radius:8px;color:#172b4d;font-size:14px;line-height:1.5;max-width:600px;text-align:left">'
            . '<tr><td style="border-bottom:4px solid #f18900;padding:20px 24px"><div style="color:#6b778c;font-size:11px;font-weight:bold">[URE] INVENTÁRIO DE ATIVOS</div>'
            . '<div style="font-size:20px;font-weight:bold">Equipamentos prontos para retirar</div></td></tr><tr><td style="padding:20px 24px">'
            . '<p>Os equipamentos abaixo, da transferência #' . (int) $move['id'] . ', já podem ser retirados na URE Jales.</p>'
            . '<ul style="margin:0;padding-left:20px">' . $list . '</ul></td></tr>'
            . '<tr><td style="background:#454d55;border-radius:0 0 8px 8px;color:#ffffff;font-size:12px;padding:12px 24px">Unidade Regional de Ensino de Jales</td></tr></table></td></tr></table>';
        $mailer = new \GLPIMailer();
        $email  = $mailer->getEmail();
        $email->from(new \Symfony\Component\Mime\Address($from, 'URE Inventário'));
        $email->to(...$to);
        $email->subject('[URE Jales] Equipamentos prontos para retirar - transferência #' . (int) $move['id']);
        $email->html($html);
        $email->text('Os equipamentos da transferência #' . (int) $move['id'] . ' já podem ser retirados na URE Jales: ' . implode(', ', array_column($items, 'item_name')) . '.');
        if (!$mailer->send()) {
            throw new RuntimeException('o e-mail não foi enviado: ' . (string) $mailer->getError());
        }
    }

    // ---- Termo de entrega no Assignat-ure ----

    public static function token(): string
    {
        $encrypted = (string) (RemoteStatus::settings()['assignature_token'] ?? '');
        if ($encrypted !== '') {
            return (string) (new GLPIKey())->decrypt($encrypted);
        }
        $token = bin2hex(random_bytes(32));
        RemoteStatus::store(['assignature_token' => (new GLPIKey())->encrypt($token)]);
        return $token;
    }

    /** Sem token criado (tela de configuração nunca aberta), ninguém entra. */
    public static function checkToken(string $given): bool
    {
        $encrypted = (string) (RemoteStatus::settings()['assignature_token'] ?? '');
        $token = $encrypted === '' ? '' : (string) (new GLPIKey())->decrypt($encrypted);
        return $token !== '' && $given !== '' && hash_equals($token, $given);
    }

    public static function pendingTerms(int $limit, int $offset): array
    {
        global $DB;
        $list = [];
        foreach ($DB->request(['FROM' => self::MOVES, 'WHERE' => ['kind' => 'ure', 'state' => 'applied', 'signed_at' => null],
            'ORDER' => ['id ASC'], 'START' => $offset, 'LIMIT' => $limit]) as $move) {
            $list[] = self::termData($move);
        }
        return $list;
    }

    public static function term(string $ref): ?array
    {
        $move = preg_match('/^transferencia:([0-9]{1,10})$/D', $ref, $m) ? self::get((int) $m[1]) : null;
        return $move !== null && (string) $move['kind'] === 'ure' && in_array((string) $move['state'], ['applied', 'done'], true) ? self::termData($move) : null;
    }

    private static function termData(array $move): array
    {
        $machines = [];
        foreach (self::items((int) $move['id']) as $item) {
            if (!in_array((string) $item['status'], ['dropped', 'waiting'], true)) {
                $machines[] = ['label' => (string) $item['item_name'], 'model_name' => (string) $item['category'], 'status_label' => 'Recebido',
                    'report' => (string) $item['serial'] !== '' ? 'Nº de série: ' . $item['serial'] : ''];
            }
        }
        return [
            'id' => 'transferencia:' . $move['id'], 'code' => 'T-' . $move['id'], 'status' => empty($move['signed_at']) ? 'pending' : 'done',
            'title' => RemoteStatus::names('glpi_entities')[(int) $move['entities_id']] ?? '',
            'description' => count($machines) . ' equipamento(s) da escola para a URE'
                . ((string) $move['person'] !== '' ? '. Responsável pela entrega: ' . $move['person'] : ''),
            'board' => ['name' => 'Transferências das escolas'], 'machines' => $machines,
        ];
    }

    /** Retorno do Assignat-ure. Repetido não muda nada. */
    public static function completeSignature(array $data): void
    {
        global $DB;
        $ref  = is_string($data['id'] ?? null) ? $data['id'] : '';
        $move = preg_match('/^transferencia:([0-9]{1,10})$/D', $ref, $m) ? self::get((int) $m[1]) : null;
        $sha  = is_string($data['signature_sha256'] ?? null) ? strtolower($data['signature_sha256']) : '';
        $name = RemoteStatus::text($data['signer_name'] ?? '', 255);
        if ($move === null || (string) $move['kind'] !== 'ure' || !in_array((string) $move['state'], ['applied', 'done'], true)) {
            throw new RuntimeException('Transferência não encontrada.');
        }
        if ($name === '' || !preg_match('/^[a-f0-9]{64}$/D', $sha)) {
            throw new RuntimeException('Assinatura inválida.');
        }
        if (!empty($move['signed_at'])) {
            if (!hash_equals((string) $move['signature_sha256'], $sha)) {
                throw new RuntimeException('Esta transferência já foi assinada.');
            }
            return;
        }
        $DB->update(self::MOVES, ['signed_at' => date('Y-m-d H:i:s'), 'signer_name' => $name, 'signature_sha256' => $sha], ['id' => (int) $move['id'], 'signed_at' => null]);
        if (RemoteStatus::affectedRows() === 1) {
            RemoteStatus::log('login', 'Transferência #' . $move['id'] . ': termo de entrega assinado por ' . $name);
        }
    }
}
