<?php

namespace GlpiPlugin\Assetmgrstatus;

use CommonGLPI;
use GLPIKey;
use RuntimeException;
use Session;
use Throwable;

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access directly to this file");
}

/**
 * Página das escolas (Google Apps Script, ver appscript/README.md).
 * O GLPI é interno: é sempre ele que chama o script. Envia as máquinas de cada escola, busca as
 * mudanças e aplica o status na hora, por MaintenanceRecord::saveRecord. Transferências: RemoteMove.
 */
class RemoteStatus extends CommonGLPI
{
    public const SETTINGS = 'glpi_plugin_assetmgrstatus_remote_settings';
    public const LOGINS   = 'glpi_plugin_assetmgrstatus_remote_logins';
    public const REQUESTS = 'glpi_plugin_assetmgrstatus_remote_requests';
    public const LOGS     = 'glpi_plugin_assetmgrstatus_remote_logs';

    public const ADMINS   = 'glpi_plugin_assetmgrstatus_remote_admins';

    public const ITERATIONS    = 20000;
    private const PUSH_SECONDS = 300;
    private const TIME_BUDGET  = 45;

    /** Tipos que a escola enxerga. */
    public const TYPES = ['Desktop', 'Notebook', 'Celular', 'Tablet', 'Televisao', 'PlataformadeRecarga'];

    /** Status das planilhas oficiais => status do plugin (padrão, editável na tela). */
    public const STATUS_MAP = [
        'Disponível'      => MaintenanceRecord::STATUS_ATIVO,
        'Chamado aberto'  => MaintenanceRecord::STATUS_GARANTIA,
        'Danificado'      => MaintenanceRecord::STATUS_INATIVO,
        'Inservível'      => MaintenanceRecord::STATUS_INSERVIVEL,
        'Em manutenção'   => MaintenanceRecord::STATUS_MANUTENCAO,
        'Aguardando peça' => MaintenanceRecord::STATUS_MANUTENCAO,
        'Não localizado'  => MaintenanceRecord::STATUS_INATIVO,
    ];

    /** O que a escola pode escolher; os demais status só mudam pela URE ou pelo Tralla. */
    public const SCHOOL_STATUSES = ['Disponível', 'Chamado aberto', 'Danificado', 'Não localizado'];
    /** Só a URE tira uma máquina daqui. */
    public const LOCKED_STATUS   = 'Inservível';
    private const HISTORY_ITEMS  = 8;
    public const NEED_PROBLEMS   = ['Chamado aberto', 'Danificado'];

    /**
     * Checklist igual para todos os tipos, para servir a seleções misturadas: problema => componente
     * afetado do plugin ('' quando não dá para saber qual é).
     */
    private const COMMON_PROBLEMS = [
        'Não liga' => '', 'Tela ou imagem' => 'screen', 'Bateria ou carregador' => 'battery', 'Teclado, mouse ou toque' => '',
        'Internet ou Wi-Fi' => 'wifi', 'Som ou câmera' => '', 'Sistema ou lentidão' => '', 'Quebrado ou peça faltando' => 'case',
        'Outro problema' => '',
    ];
    public const PROBLEMS = [
        'Notebook' => self::COMMON_PROBLEMS, 'Desktop' => self::COMMON_PROBLEMS, 'Tablet' => self::COMMON_PROBLEMS,
        'Celular' => self::COMMON_PROBLEMS, 'Televisao' => self::COMMON_PROBLEMS, 'PlataformadeRecarga' => self::COMMON_PROBLEMS,
    ];

    /** Dividem o status do plugin com outro: no GLPI usam o estado de mesmo nome, se existir. */
    private const OWN_STATE = ['Aguardando peça', 'Não localizado'];

    /** Estado do GLPI (sem acento) => status da planilha. Os demais são Disponível (igual ao Mafasa). */
    private const STATE_TO_SHEET = [
        'garantia' => 'Chamado aberto', 'chamado aberto' => 'Chamado aberto',
        'danificado' => 'Danificado', 'inativo' => 'Danificado', 'com defeito' => 'Danificado',
        'inservivel' => 'Inservível', 'descartado' => 'Inservível', 'baixado' => 'Inservível',
        'manutencao' => 'Em manutenção', 'em manutencao' => 'Em manutenção',
        'aguardando peca' => 'Aguardando peça',
        'nao localizado' => 'Não localizado', 'extraviado' => 'Não localizado',
    ];

    public const STATES = [
        'pending'  => 'Aguardando aprovação',
        'applied'  => 'Aplicado',
        'rejected' => 'Recusado',
        'conflict' => 'Conflito',
        'invalid'  => 'Não aceito',
        'done'     => 'Concluída',
        'undone'   => 'Desfeito',
    ];

    /** @var null|callable Troca a conexão nos testes. */
    public static $transport = null;

    public static function getTypeName($nb = 0): string
    {
        return 'Página das escolas';
    }

    public static function canManage(): bool
    {
        return (bool) Session::haveRight('plugin_assetmgrstatus_admin', READ)
            && (bool) Session::haveRight(MaintenanceRecord::RIGHT_VIEW, UPDATE);
    }

    // ---- Configuração ----

    public static function settings(): array
    {
        global $DB;
        $row = $DB->request(['FROM' => self::SETTINGS, 'LIMIT' => 1])->current();
        return is_array($row) ? $row : [];
    }

    public static function store(array $values): void
    {
        global $DB;
        $row = self::settings();
        if ($row !== []) {
            $DB->update(self::SETTINGS, $values, ['id' => (int) $row['id']]);
        } else {
            $DB->insert(self::SETTINGS, $values);
        }
    }

    private static function secret(): string
    {
        $encrypted = (string) (self::settings()['secret_encrypted'] ?? '');
        return $encrypted === '' ? '' : (string) (new GLPIKey())->decrypt($encrypted);
    }

    public static function configured(): bool
    {
        return (string) (self::settings()['url'] ?? '') !== '' && self::secret() !== '';
    }

    public static function validUrl(string $url): bool
    {
        return preg_match('~^https://script\.google\.com/(a/macros/[A-Za-z0-9.-]+/|macros/)s/[A-Za-z0-9_-]+/exec$~D', $url) === 1;
    }

    /** Segredo em branco mantém o atual; URL em branco desliga a integração. */
    public static function saveSettings(string $url, string $secret, string $clientId, array $map): void
    {
        $url      = trim($url);
        $secret   = trim($secret);
        $clientId = trim($clientId);
        if ($url !== '' && !self::validUrl($url)) {
            throw new RuntimeException('Use a URL do App da Web, que começa com https://script.google.com e termina em /exec.');
        }
        if ($clientId !== '' && !preg_match('~^[0-9]+-[a-z0-9]+\.apps\.googleusercontent\.com$~D', $clientId)) {
            throw new RuntimeException('O ID do cliente do Google termina em .apps.googleusercontent.com.');
        }
        $clean = [];
        $saved = self::statusMap();
        foreach (array_keys(self::STATUS_MAP) as $sheet) {
            $to = (string) ($map[$sheet] ?? $saved[$sheet]);
            if (!isset(MaintenanceRecord::getStatusOptions()[$to])) {
                throw new RuntimeException('Status inválido para ' . $sheet . '.');
            }
            $clean[$sheet] = $to;
        }
        $changed = $url !== (string) (self::settings()['url'] ?? '') || $secret !== '';
        $values  = ['url' => $url, 'client_id' => $clientId, 'status_map' => json_encode($clean, JSON_UNESCAPED_UNICODE)];
        if ($secret !== '') {
            $values['secret_encrypted'] = (new GLPIKey())->encrypt($secret);
        }
        self::store($values);
        if ($changed) {
            self::resetPush();
        }
        self::log('config', 'Configuração da página das escolas alterada');
    }

    public static function saveReportSettings(string $emails, int $board): void
    {
        global $DB;
        $list = self::parseEmails($emails);
        $row  = $DB->request(['FROM' => 'glpi_plugin_tralla_boards', 'WHERE' => ['id' => $board, 'type' => 'maintenance'], 'LIMIT' => 1])->current();
        if (!is_array($row)) {
            throw new RuntimeException('Escolha um quadro de manutenção do Tralla.');
        }
        self::store(['report_emails' => implode("\n", $list), 'tralla_board' => $board]);
        self::log('config', 'E-mails do relatório e quadro do Tralla alterados');
    }

    /** A próxima sincronização manda todas as escolas de novo. */
    private static function resetPush(): void
    {
        global $DB;
        $DB->update(self::LOGINS, ['pushed_sha' => ''], ['id' => ['>', 0]]);
        self::store(['admin_sha' => '']);
    }

    /** @return array<string, string> Status da planilha => status do plugin. */
    public static function statusMap(): array
    {
        $saved = json_decode((string) (self::settings()['status_map'] ?? ''), true);
        $map   = self::STATUS_MAP;
        foreach (is_array($saved) ? $saved : [] as $sheet => $to) {
            if (isset($map[$sheet], MaintenanceRecord::getStatusOptions()[$to])) {
                $map[$sheet] = $to;
            }
        }
        return $map;
    }

    // ---- Logins das escolas ----

    /** @return array<int, array<string, mixed>> Entidade => login (id 0 quando ainda não existe). */
    public static function logins(): array
    {
        global $DB;
        $rows = [];
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_entities', 'ORDER' => ['name ASC']]) as $entity) {
            $rows[(int) $entity['id']] = [
                'entity_name' => (string) $entity['name'], 'cie' => '', 'emails' => '', 'hash' => '',
                'is_active' => 0, 'date_push' => null, 'id' => 0,
            ];
        }
        foreach ($DB->request(['FROM' => self::LOGINS]) as $login) {
            $id = (int) $login['entities_id'];
            if (isset($rows[$id])) {
                $rows[$id] = $login + $rows[$id];
            }
        }
        return $rows;
    }

    /** CIE já conhecido pelo Mafasa, para não digitar escola por escola. */
    public static function suggestCie(string $entityName): string
    {
        return class_exists('\GlpiPlugin\Mafasa\InventorySheet')
            ? (string) \GlpiPlugin\Mafasa\InventorySheet::cieFor($entityName) : '';
    }

    /** @return string[] */
    public static function parseEmails(string $text): array
    {
        $emails = [];
        foreach (preg_split('/[\s,;]+/', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $email) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                throw new RuntimeException('E-mail inválido: ' . $email);
            }
            $emails[$email] = $email;
        }
        return array_values($emails);
    }

    public static function newPassword(): string
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
        $password = '';
        for ($i = 0; $i < 12; $i++) {
            $password .= ($i > 0 && $i % 4 === 0 ? '-' : '') . $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return $password;
    }

    /**
     * Salva o login da escola. $password: null mantém, '' gera uma nova.
     * @return string|null A senha definida. Só existe aqui: o banco guarda apenas hash e sal.
     */
    public static function saveLogin(int $entityId, string $cie, string $emails, bool $active, ?string $password = null): ?string
    {
        global $DB;
        $logins = self::logins();
        if (!isset($logins[$entityId])) {
            throw new RuntimeException('Escola não encontrada.');
        }
        $old  = $logins[$entityId];
        $name = (string) $old['entity_name'];
        $cie  = trim($cie);
        $list = self::parseEmails($emails);
        if (!preg_match('/^[0-9]{3,10}$/D', $cie) || ltrim($cie, '0') === '') {
            throw new RuntimeException($name . ': informe o CIE só com números.');
        }
        foreach ($logins as $id => $other) {
            if ($id === $entityId) {
                continue;
            }
            // 049700 e 49700 são o mesmo CIE.
            if (ltrim((string) $other['cie'], '0') === ltrim($cie, '0')) {
                throw new RuntimeException('O CIE ' . $cie . ' já é da escola ' . $other['entity_name'] . '.');
            }
            $same = array_intersect($list, self::parseEmails((string) $other['emails']));
            if ($same !== []) {
                throw new RuntimeException('O e-mail ' . reset($same) . ' já é da escola ' . $other['entity_name'] . '.');
            }
        }
        $values = ['cie' => $cie, 'emails' => implode("\n", $list), 'is_active' => $active ? 1 : 0, 'date_mod' => date('Y-m-d H:i:s')];
        if ($password !== null) {
            $password = $password === '' ? self::newPassword() : $password;
            if (mb_strlen($password) < 8 || mb_strlen($password) > 100) {
                throw new RuntimeException('A senha precisa ter de 8 a 100 caracteres.');
            }
            $values['salt'] = bin2hex(random_bytes(16));
            $values['hash'] = self::hash($password, $values['salt']);
        }
        // Mudou o acesso: derruba as sessões abertas dessa escola.
        if ($password !== null || $cie !== (string) $old['cie'] || (int) $old['is_active'] !== $values['is_active']
            || $values['emails'] !== (string) $old['emails']) {
            $values['version'] = bin2hex(random_bytes(8));
        }
        if ((int) $old['id'] > 0) {
            $DB->update(self::LOGINS, $values, ['entities_id' => $entityId]);
        } else {
            $DB->insert(self::LOGINS, $values + ['entities_id' => $entityId]);
        }
        self::log('login', $name . ': ' . ($password !== null ? 'senha definida' : 'login alterado') . ($active ? '' : ' (desativado)'));
        return $password;
    }

    /** Mesma senha para todas as escolas que já têm login. CIE, e-mails e ativo continuam iguais. */
    public static function setPasswordForAll(string $password): int
    {
        global $DB;
        if (mb_strlen($password) < 8 || mb_strlen($password) > 100) {
            throw new RuntimeException('A senha precisa ter de 8 a 100 caracteres.');
        }
        $count = 0;
        $DB->beginTransaction();
        try {
            foreach (self::logins() as $entityId => $login) {
                if ((int) $login['id'] > 0) {
                    self::saveLogin($entityId, (string) $login['cie'], (string) $login['emails'], (int) $login['is_active'] === 1, $password);
                    $count++;
                }
            }
            $DB->commit();
        } catch (Throwable $e) {
            $DB->rollBack();
            throw $e;
        }
        return $count;
    }

    public static function hash(string $password, string $salt): string
    {
        return hash_pbkdf2('sha256', $password, $salt, self::ITERATIONS, 64);
    }

    // ---- Acesso da URE na página ----

    /**
     * Permissões do usuário lidas agora do banco, sem sessão: ativo e com ADMIN e Editar no mesmo
     * perfil. É o que vale para decisões que chegam da página.
     */
    public static function userCanManage(int $userId): bool
    {
        global $DB;
        $user = $DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_users',
            'WHERE' => ['id' => $userId, 'is_active' => 1, 'is_deleted' => 0], 'LIMIT' => 1])->current();
        if ($userId <= 0 || !is_array($user)) {
            return false;
        }
        foreach ($DB->request(['SELECT' => ['profiles_id'], 'FROM' => 'glpi_profiles_users', 'WHERE' => ['users_id' => $userId]]) as $link) {
            $rights = [];
            foreach ($DB->request(['SELECT' => ['name', 'rights'], 'FROM' => 'glpi_profilerights', 'WHERE' => [
                'profiles_id' => (int) $link['profiles_id'], 'name' => ['plugin_assetmgrstatus_admin', MaintenanceRecord::RIGHT_VIEW],
            ]]) as $row) {
                $rights[(string) $row['name']] = (int) $row['rights'];
            }
            if ((($rights['plugin_assetmgrstatus_admin'] ?? 0) & READ) && (($rights[MaintenanceRecord::RIGHT_VIEW] ?? 0) & UPDATE)) {
                return true;
            }
        }
        return false;
    }

    public static function admin(int $userId): ?array
    {
        global $DB;
        $row = $DB->request(['FROM' => self::ADMINS, 'WHERE' => ['users_id' => $userId], 'LIMIT' => 1])->current();
        return is_array($row) ? $row : null;
    }

    /** Cada pessoa cria ou troca só o próprio acesso. */
    public static function saveOwnAdmin(string $login, string $name, string $password): void
    {
        global $DB;
        $userId = (int) Session::getLoginUserID();
        if ($userId <= 0 || !self::canManage()) {
            throw new RuntimeException('Sem permissão para aprovar pedidos das escolas.');
        }
        $password = trim($password);
        $login    = mb_strtolower(trim($login));
        if (mb_strlen($password) < 12 || mb_strlen($password) > 100) {
            throw new RuntimeException('A senha de administrador precisa ter de 12 a 100 caracteres: ela aprova mudanças pela internet.');
        }
        if ($login === '') {
            throw new RuntimeException('Seu usuário do GLPI não tem login.');
        }
        $salt   = bin2hex(random_bytes(16));
        $values = ['login' => $login, 'name' => self::text($name, 255), 'salt' => $salt, 'hash' => self::hash($password, $salt),
            'version' => bin2hex(random_bytes(8)), 'date_mod' => date('Y-m-d H:i:s')];
        if (self::admin($userId) !== null) {
            $DB->update(self::ADMINS, $values, ['users_id' => $userId]);
        } else {
            $DB->insert(self::ADMINS, $values + ['users_id' => $userId]);
        }
        self::log('login', 'Acesso de administrador na página: senha definida por ' . $login);
    }

    public static function removeAdmin(int $userId): void
    {
        global $DB;
        $DB->delete(self::ADMINS, ['users_id' => $userId]);
        self::log('login', 'Acesso de administrador na página removido (usuário #' . $userId . ')');
    }

    /** Decisão tomada na página. Permissão conferida aqui, nunca lá. Repetida não faz nada. */
    /** Pedido feito pela URE na página: o acesso ainda vale e a pessoa ainda tem permissão? */
    public static function validAdmin(array $data): bool
    {
        $admin = self::admin(is_int($data['user'] ?? null) ? $data['user'] : 0);
        return $admin !== null && is_string($data['version'] ?? null) && hash_equals((string) $admin['version'], $data['version']);
    }

    private static function ingestDecision(array $d): void
    {
        global $DB;
        foreach (['uuid', 'request'] as $key) {
            if (!is_string($d[$key] ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $d[$key])) {
                return;
            }
        }
        if (self::exists(self::LOGS, $d['uuid'])) {
            return;
        }
        $userId  = (int) ($d['user'] ?? 0);
        $admin   = self::admin($userId);
        $request = $DB->request(['FROM' => self::REQUESTS, 'WHERE' => ['uuid' => $d['request']], 'LIMIT' => 1])->current();
        $move    = is_array($request) ? null : $DB->request(['FROM' => RemoteMove::MOVES, 'WHERE' => ['uuid' => $d['request']], 'LIMIT' => 1])->current();
        $approve = ($d['approve'] ?? null) === true;
        $note    = self::text($d['note'] ?? '', 300);
        $who     = ($admin['login'] ?? ('usuário #' . $userId)) . ' pela página: ';
        if ($admin === null || (!is_array($request) && !is_array($move)) || (string) $admin['version'] !== ($d['version'] ?? null)) {
            self::log('login', $who . 'decisão descartada, acesso ou pedido não vale mais', $d['uuid']);
            return;
        }
        if (($d['undo'] ?? null) === true) {
            $table = is_array($move) ? RemoteMove::MOVES : self::REQUESTS;
            $row   = is_array($move) ? $move : $request;
            try {
                $result = self::STATES[is_array($move) ? RemoteMove::undo((int) $move['id'], $userId) : self::undo((int) $request['id'], $userId)];
            } catch (RuntimeException $e) {
                // Aparece no pedido, para quem clicou saber por que não deu.
                $result = $e->getMessage();
                $DB->update($table, ['note' => self::text($result, 500)], ['id' => (int) $row['id']]);
            }
            self::log('login', $who . 'desfazer ' . (is_array($move) ? 'transferência #' : 'pedido #') . $row['id'] . ': ' . $result, $d['uuid']);
            return;
        }
        if (!$approve && $note === '') {
            self::log('login', $who . 'recusa sem motivo descartada', $d['uuid']);
            return;
        }
        $result = '';
        try {
            $result = self::STATES[is_array($move) ? RemoteMove::decide((int) $move['id'], $approve, $note, $userId)
                : self::decide((int) $request['id'], $approve, $note, $userId)];
        } catch (RuntimeException $e) {
            $result = $e->getMessage();
        }
        self::log('login', $who . (is_array($move) ? 'transferência #' . $move['id'] : 'pedido #' . $request['id']) . ': ' . $result, $d['uuid']);
    }

    /** O que o administrador vê na página. Sem nenhum acesso criado, nada vai para o Google. */
    private static function adminSnapshot(array $machines): array
    {
        global $DB;
        $admins = [];
        foreach ($DB->request(['FROM' => self::ADMINS]) as $a) {
            if (self::userCanManage((int) $a['users_id'])) {
                $admins[] = ['id' => (int) $a['users_id'], 'login' => (string) $a['login'], 'name' => (string) $a['name'], 'salt' => (string) $a['salt'],
                    'hash' => (string) $a['hash'], 'version' => (string) $a['version'], 'iterations' => self::ITERATIONS];
            }
        }
        $requests = [];
        if ($admins !== []) {
            $schools = self::names('glpi_entities');
            $map     = self::statusMap();
            foreach ([['pending', 1000], [['applied', 'rejected', 'conflict', 'invalid', 'undone'], 60]] as [$state, $limit]) {
                foreach ($DB->request(['FROM' => self::REQUESTS, 'WHERE' => ['state' => $state], 'ORDER' => ['id DESC'], 'LIMIT' => $limit]) as $r) {
                    $requests[] = ['uuid' => (string) $r['uuid'], 'number' => (int) $r['id'], 'school' => $schools[(int) $r['entities_id']] ?? '',
                        'name' => (string) $r['item_name'], 'from' => (string) $r['status_from'], 'status' => (string) $r['status_to'],
                        'plugin' => MaintenanceRecord::getStatusLabel($map[$r['status_to']] ?? ''), 'reason' => (string) $r['reason'],
                        'by' => (string) $r['requester'], 'via' => (string) $r['via'], 'state' => (string) $r['state'], 'note' => (string) $r['note'],
                        'undo' => self::canUndo($r), 'at' => (string) $r['date_request']];
                }
            }
            $moves = [];
            foreach ([['pending', 500], [['applied', 'rejected', 'conflict', 'invalid', 'done', 'undone'], 40]] as [$state, $limit]) {
                foreach ($DB->request(['FROM' => RemoteMove::MOVES, 'WHERE' => ['state' => $state], 'ORDER' => ['id DESC'], 'LIMIT' => $limit]) as $m) {
                    $items = RemoteMove::items((int) $m['id']);
                    $moves[] = ['uuid' => (string) $m['uuid'], 'number' => (int) $m['id'], 'move' => true, 'undo' => RemoteMove::canUndo($m), 'kind' => (string) $m['kind'],
                        'school' => $schools[(int) $m['entities_id']] ?? '', 'name' => 'Transferir ' . count($items) . ' para ' . (RemoteMove::KINDS[$m['kind']] ?? '?'),
                        'items' => array_map(static fn (array $i): string => $i['item_name'] . ((string) $i['category'] !== '' ? ' (' . $i['category'] . ')' : ''), $items),
                        'reason' => (string) $m['reason'], 'person' => (string) $m['person'], 'by' => (string) $m['requester'], 'via' => (string) $m['via'], 'state' => (string) $m['state'],
                        'note' => trim($m['note'] . ($m['report_sent_at'] ? ' Relatório enviado por e-mail.' : ((string) $m['report_error'] !== '' ? ' Relatório não enviado: ' . $m['report_error'] : ''))
                            . ($m['signed_at'] ? ' Termo assinado por ' . $m['signer_name'] . '.' : '')),
                        'at' => (string) $m['date_request']];
                }
            }
            $requests = array_merge($moves, $requests);
        }
        return ['admins' => $admins, 'requests' => $requests, 'stats' => $admins === [] ? null : RemoteCheck::stats($machines)];
    }

    // ---- Tralla ----

    /** Tipo do inventário, ou null (ex.: Computadores nativos do GLPI, que o plugin não controla). */
    private static function assetRow(string $itemtype, int $itemsId): ?array
    {
        global $DB;
        foreach (array_keys(MaintenanceRecord::getAssetTypes()) as $type) {
            if (self::itemtype($type) === $itemtype) {
                $row = $DB->request(['SELECT' => ['id', 'states_id'], 'FROM' => 'glpi_assets_assets', 'WHERE' => ['id' => $itemsId, 'is_deleted' => 0], 'LIMIT' => 1])->current();
                if (!is_array($row)) {
                    return null;
                }
                $record = $DB->request(['FROM' => 'glpi_plugin_assetmgrstatus_records', 'WHERE' => ['itemtype' => $itemtype, 'items_id' => $itemsId], 'LIMIT' => 1])->current();
                return $row + ['record' => is_array($record) ? $record : null];
            }
        }
        return null;
    }

    /** Muda o status pelas regras do plugin a partir do Tralla. null = não é um ativo do inventário. */
    public static function applyFromTralla(string $itemtype, int $itemsId, string $status, string $reason, int $stateId = 0): ?bool
    {
        $asset = self::assetRow($itemtype, $itemsId);
        if ($asset === null || !isset(MaintenanceRecord::getStatusOptions()[$status])) {
            return null;
        }
        $record = $asset['record'];
        $state  = $stateId > 0 ? $stateId : (MaintenanceRecord::GLPI_STATE_MAP[$status] ?? 0);
        if (($record['am_status'] ?? '') === $status && (int) $asset['states_id'] === $state) {
            return true;
        }
        $components = json_decode((string) ($record['components'] ?? ''), true);
        return MaintenanceRecord::saveRecord($itemtype, $itemsId, $status, $reason, is_array($components) ? $components : [], [],
            (int) ($record['users_id_tech'] ?? 0),
            $status === MaintenanceRecord::STATUS_MANUTENCAO ? ($record['expected_return_date'] ?? null) : null, $stateId);
    }

    /** Status atual e pedido da escola esperando, para o card do Tralla. */
    public static function assetInfo(string $itemtype, int $itemsId): ?array
    {
        global $DB, $CFG_GLPI;
        $asset = self::assetRow($itemtype, $itemsId);
        if ($asset === null) {
            return null;
        }
        $state = $DB->request(['SELECT' => ['name'], 'FROM' => 'glpi_states', 'WHERE' => ['id' => (int) $asset['states_id']], 'LIMIT' => 1])->current();
        $r     = $DB->request(['FROM' => self::REQUESTS, 'WHERE' => ['itemtype' => $itemtype, 'items_id' => $itemsId, 'state' => 'pending'], 'LIMIT' => 1])->current();
        return [
            'state'  => is_array($state) ? (string) $state['name'] : '',
            'status' => MaintenanceRecord::getStatusLabel((string) ($asset['record']['am_status'] ?? MaintenanceRecord::STATUS_ESTOQUE)),
            'locked' => ($asset['record']['transfer_status'] ?? '') === 'transferido',
            'request' => is_array($r) ? ['id' => (int) $r['id'], 'status' => (string) $r['status_to'], 'reason' => (string) $r['reason'],
                'by' => (string) $r['requester'], 'at' => date('d/m/Y H:i', strtotime((string) $r['date_request'])),
                'url' => self::canManage() ? (string) ($CFG_GLPI['root_doc'] ?? '') . '/plugins/assetmgrstatus/front/remote.php' : ''] : null,
        ];
    }

    // ---- Máquinas ----

    public static function plain(string $value): string
    {
        $text = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $value)));
        return strtr($text, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i',
            'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ü' => 'u', 'ç' => 'c']);
    }

    public static function sheetStatus(string $state): string
    {
        return self::STATE_TO_SHEET[self::plain($state)] ?? 'Disponível';
    }

    private static function itemtype(string $type): string
    {
        return 'Glpi\\CustomAsset\\' . $type . (in_array($type, ['Desktop', 'Notebook', 'Celular', 'Tablet'], true) ? 'Asset' : '');
    }

    public static function names(string $table): array
    {
        global $DB;
        $names = [];
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => $table]) as $row) {
            $names[(int) $row['id']] = (string) $row['name'];
        }
        return $names;
    }

    /** Muda sempre que a máquina muda no GLPI: é assim que se percebe o conflito. */
    private static function fingerprint(array $asset, ?array $record): string
    {
        return substr(hash('sha256', implode('|', [
            $asset['id'], $asset['entities_id'], $asset['states_id'], $record['am_status'] ?? '',
            $record['date_mod'] ?? '', $record['transfer_status'] ?? '',
        ])), 0, 24);
    }

    /**
     * Máquinas das escolas, lidas agora do banco.
     * @return array<int, array<string, mixed>>
     */
    public static function machines(array $where): array
    {
        global $DB;
        $types = [];
        foreach ($DB->request(['SELECT' => ['id', 'system_name'], 'FROM' => 'glpi_assets_assetdefinitions', 'WHERE' => ['system_name' => self::TYPES]]) as $row) {
            $types[(int) $row['id']] = (string) $row['system_name'];
        }
        if ($types === []) {
            return [];
        }
        $assets = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'name', 'serial', 'otherserial', 'states_id', 'entities_id', 'manufacturers_id', 'assets_assetdefinitions_id'],
            'FROM'   => 'glpi_assets_assets',
            'WHERE'  => ['assets_assetdefinitions_id' => array_keys($types), 'is_deleted' => 0, 'is_template' => 0] + $where,
            'ORDER'  => ['name ASC', 'id ASC'],
        ]) as $row) {
            $assets[(int) $row['id']] = $row;
        }
        if ($assets === []) {
            return [];
        }
        $records = [];
        foreach ($DB->request(['FROM' => 'glpi_plugin_assetmgrstatus_records', 'WHERE' => ['items_id' => array_keys($assets)]]) as $row) {
            $records[$row['itemtype'] . '#' . $row['items_id']] = $row;
        }
        $states = self::names('glpi_states');
        $makers = self::names('glpi_manufacturers');
        $labels = MaintenanceRecord::getAssetTypes();
        $moves  = RemoteMove::openItems();
        $idents = RemoteIdent::numbers();
        $result = [];
        foreach ($assets as $id => $asset) {
            $type     = $types[(int) $asset['assets_assetdefinitions_id']];
            $itemtype = self::itemtype($type);
            $record   = $records[$itemtype . '#' . $id] ?? null;
            $result[$id] = [
                'states_id' => (int) $asset['states_id'], 'id' => $id, 'entities_id' => (int) $asset['entities_id'], 'itemtype' => $itemtype,
                'name' => (string) $asset['name'], 'serial' => (string) $asset['serial'],
                'ident' => $idents[$itemtype . '#' . $id] ?? 0,
                'control' => (string) $asset['otherserial'], 'type' => $labels[$type]['label'],
                'maker' => $makers[(int) $asset['manufacturers_id']] ?? '',
                'status' => self::sheetStatus($states[(int) $asset['states_id']] ?? ''),
                'transfer' => ($record['transfer_status'] ?? '') === 'transferido', 'move' => $moves[$itemtype . '#' . $id] ?? null,
                'locked' => ($record['transfer_status'] ?? '') === 'transferido' || isset($moves[$itemtype . '#' . $id]),
                'base' => self::fingerprint($asset, $record), 'record' => $record,
            ];
        }
        return $result;
    }

    /**
     * Categoria de cada máquina como sai na planilha oficial (Mafasa). Sem o Mafasa, vale a do
     * cadastro e, por último, o tipo.
     * @param int[] $ids
     * @return array<int, string>
     */
    public static function categories(array $ids): array
    {
        global $DB;
        if ($ids === []) {
            return [];
        }
        $types = [];
        foreach ($DB->request(['SELECT' => ['id', 'system_name'], 'FROM' => 'glpi_assets_assetdefinitions', 'WHERE' => ['system_name' => self::TYPES]]) as $row) {
            $types[(int) $row['id']] = (string) $row['system_name'];
        }
        // Campo "categoria_equipamento": texto ou lista, conforme o tipo de ativo.
        $fields = [];
        if ($DB->tableExists('glpi_assets_customfielddefinitions')) {
            foreach ($DB->request(['SELECT' => ['id', 'itemtype', 'type'], 'FROM' => 'glpi_assets_customfielddefinitions',
                'WHERE' => ['system_name' => 'categoria_equipamento']]) as $row) {
                $options  = null;
                $itemtype = (string) ($row['itemtype'] ?? '');
                if (str_ends_with((string) $row['type'], '\\DropdownType') && $itemtype !== '' && class_exists($itemtype)) {
                    $options = self::names(getTableForItemType($itemtype));
                }
                $fields[(int) $row['id']] = $options;
            }
        }
        $sheet = '\\GlpiPlugin\\Mafasa\\InventorySheet';
        $lists = null;
        if (class_exists($sheet) && is_callable([$sheet, 'mapRow'])) {
            $file  = dirname((string) (new \ReflectionClass($sheet))->getFileName(), 2) . '/resources/planilha-listas.json';
            $lists = is_readable($file) ? json_decode((string) file_get_contents($file), true) : null;
        }
        $makers = self::names('glpi_manufacturers');
        $models = self::names('glpi_assets_assetmodels');
        $kinds  = self::names('glpi_assets_assettypes');
        $labels = MaintenanceRecord::getAssetTypes();
        $cache  = [];
        $result = [];
        foreach ($DB->request(['SELECT' => ['id', 'custom_fields', 'manufacturers_id', 'assets_assetmodels_id', 'assets_assettypes_id', 'assets_assetdefinitions_id'],
            'FROM' => 'glpi_assets_assets', 'WHERE' => ['id' => $ids]]) as $row) {
            $type   = $types[(int) $row['assets_assetdefinitions_id']] ?? '';
            $custom = json_decode((string) ($row['custom_fields'] ?? ''), true);
            $choice = '';
            foreach ($fields as $fieldId => $options) {
                $value = is_array($custom) ? ($custom[$fieldId] ?? '') : '';
                $value = is_array($value) ? ($value[0] ?? '') : $value;
                $value = $options !== null ? (string) ($options[(int) $value] ?? '') : (is_scalar($value) ? trim((string) $value) : '');
                $choice = $value !== '' ? $value : $choice;
            }
            $brand = $makers[(int) ($row['manufacturers_id'] ?? 0)] ?? '';
            $model = $models[(int) ($row['assets_assetmodels_id'] ?? 0)] ?? '';
            $kind  = $kinds[(int) ($row['assets_assettypes_id'] ?? 0)] ?? '';
            $key   = implode("\0", [$type, $brand, $model, $kind, $choice]);
            if (!isset($cache[$key])) {
                $name = '';
                if (is_array($lists)) {
                    try {
                        $mapped = $sheet::mapRow($lists, strtolower($type), ['brand' => $brand, 'model' => $model, 'category' => $choice, 'type' => $kind]);
                        $name   = (string) ($mapped[1]['categoria'] ?? '');
                    } catch (Throwable $e) {
                        $name = '';
                    }
                }
                $cache[$key] = $name ?: ($choice ?: ($labels[$type]['label'] ?? ''));
            }
            $result[(int) $row['id']] = $cache[$key];
        }
        return $result;
    }

    public static function machine(int $id): ?array
    {
        return self::machines(['id' => $id])[$id] ?? null;
    }

    // ---- Pedidos ----

    public static function text($value, int $max): string
    {
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', is_scalar($value) ? (string) $value : '');
        return mb_substr(trim($text), 0, $max);
    }

    /** Motivo para o pedido não valer, ou null se a máquina continua como a escola viu. */
    public static function problem(?array $machine, int $entityId, string $base, int $ignoreMove = 0): ?array
    {
        if ($machine === null || $machine['entities_id'] !== $entityId) {
            return ['invalid', 'A máquina não pertence a esta escola.'];
        }
        if ($machine['locked'] && ($machine['transfer'] || $machine['move'] === null || $machine['move']['moves_id'] !== $ignoreMove || $ignoreMove === 0)) {
            return ['invalid', 'A máquina está em transferência.'];
        }
        if (!hash_equals($machine['base'], $base)) {
            return ['conflict', 'A máquina foi alterada no GLPI depois que a escola abriu a lista.'];
        }
        return null;
    }

    public static function exists(string $table, string $uuid): bool
    {
        global $DB;
        return $DB->request(['SELECT' => ['id'], 'FROM' => $table, 'WHERE' => ['uuid' => $uuid], 'LIMIT' => 1])->count() > 0;
    }

    /** @return string[] Problemas da checklist de um tipo (rótulo, como vai para a página). */
    public static function problemsFor(string $label): array
    {
        foreach (MaintenanceRecord::getAssetTypes() as $type => $def) {
            if ($def['label'] === $label) {
                return array_keys(self::PROBLEMS[$type] ?? []);
            }
        }
        return [];
    }

    /** Só o que está na checklist dos tipos escolhidos. @return string[] */
    public static function cleanProblems($problems, array $labels): array
    {
        $allowed = [];
        foreach ($labels as $label) {
            $allowed = array_merge($allowed, self::problemsFor($label));
        }
        $problems = array_filter(is_array($problems) ? $problems : [], 'is_string');
        return array_values(array_intersect(array_unique($allowed), $problems));
    }

    /** Componentes afetados correspondentes aos problemas marcados. */
    public static function components(array $problems, string $label): array
    {
        $result = [];
        foreach (MaintenanceRecord::getAssetTypes() as $type => $def) {
            foreach ($def['label'] === $label ? (self::PROBLEMS[$type] ?? []) : [] as $problem => $component) {
                if ($component !== '' && in_array($problem, $problems, true)) {
                    $result[$component] = $problem;
                }
            }
        }
        return $result;
    }

    public static function affectedRows(): int
    {
        global $DB;
        return (int) (method_exists($DB, 'getAffectedRows') ? $DB->getAffectedRows() : $DB->affectedRows());
    }

    /**
     * Mudança de status feita pela escola: conferida de novo e aplicada na hora. Receber a mesma de
     * novo não faz nada. Com "back", é a volta da assistência técnica.
     */
    public static function ingest(array $change): bool
    {
        global $DB;
        $uuid = is_string($change['uuid'] ?? null) ? $change['uuid'] : '';
        if (!preg_match('/^[a-f0-9]{32}$/D', $uuid) || self::exists(self::REQUESTS, $uuid)) {
            return false;
        }
        $entityId = (int) ($change['entity'] ?? -1);
        $itemId   = (int) ($change['id'] ?? 0);
        $back     = ($change['back'] ?? false) === true;
        $sheet    = self::text($change['status'] ?? '', 50);
        $machine  = self::machine($itemId);
        $problems = self::cleanProblems($change['problems'] ?? [], [$machine['type'] ?? '']);
        // Script ainda na versão anterior manda o motivo escrito.
        $reason   = $problems !== [] ? 'Problemas informados: ' . implode('; ', $problems) . '.' : self::text($change['reason'] ?? '', 500);
        $userId   = isset($change['user']) && self::validAdmin($change) ? (int) $change['user'] : 0;
        $login    = $DB->request(['FROM' => self::LOGINS, 'WHERE' => ['entities_id' => $entityId], 'LIMIT' => 1])->current();
        if (isset($change['user']) && $userId === 0) {
            $problem = ['invalid', 'O acesso da URE não vale mais.'];
        } elseif (!is_array($login) || (int) $login['is_active'] !== 1) {
            $problem = ['invalid', 'O login desta escola está desativado.'];
        } elseif (!in_array($sheet, self::SCHOOL_STATUSES, true)) {
            $problem = ['invalid', 'Status não permitido.'];
        } elseif (in_array($sheet, self::NEED_PROBLEMS, true) && mb_strlen($reason) < 5) {
            $problem = ['invalid', 'Marque pelo menos um problema.'];
        } else {
            $move    = $back && is_array($machine['move'] ?? null) && $machine['move']['kind'] === 'tech' ? $machine['move']['moves_id'] : 0;
            $problem = $back && $move === 0 && $machine !== null && $machine['entities_id'] === $entityId
                ? ['invalid', 'A máquina não está na assistência técnica.']
                : self::problem($machine, $entityId, self::text($change['base'] ?? '', 24), $move);
            // A URE pode, se confirmou na página que a máquina estava Inservível.
            $unlock = $userId > 0 && ($change['unlock'] ?? false) === true;
            if ($problem === null && !$back && !$unlock && $machine['status'] === self::LOCKED_STATUS) {
                $problem = ['invalid', 'A máquina está Inservível: só a URE pode mudar.'];
            }
        }
        if ($problem === null && $DB->request([
            'FROM' => self::REQUESTS, 'WHERE' => ['items_id' => $itemId, 'state' => 'pending'], 'LIMIT' => 1,
        ])->count() > 0) {
            $problem = ['invalid', 'Já existe um pedido aguardando para esta máquina.'];
        }
        if ($reason === '') {
            $reason = $back ? 'Voltou da assistência técnica.' : ($userId > 0 ? 'Status informado pela URE.' : 'Status informado pela escola.');
        }
        // Máquina de outra escola: não guarda nome nem status, que voltariam para quem pediu.
        $own = $machine !== null && $machine['entities_id'] === $entityId ? $machine : null;
        $at  = strtotime(self::text($change['at'] ?? '', 40));
        $row = [
            'uuid' => $uuid, 'entities_id' => max(0, $entityId), 'itemtype' => $own['itemtype'] ?? '', 'items_id' => max(0, $itemId),
            'item_name' => mb_substr($own['name'] ?? '', 0, 255), 'base' => $own['base'] ?? '',
            'status_from' => $own['status'] ?? '', 'status_to' => isset(self::STATUS_MAP[$sheet]) ? $sheet : '',
            'reason' => $reason, 'requester' => self::text($change['by'] ?? '', 255), 'via' => self::text($change['via'] ?? '', 255),
            'state' => $problem[0] ?? 'applied', 'note' => $problem[1] ?? '', 'users_id' => $userId,
            'states_id_before' => $own['states_id'] ?? 0, 'move_items_id' => $problem === null && $back ? (int) $machine['move']['id'] : 0,
            'date_request' => date('Y-m-d H:i:s', $at !== false && $at <= time() + 300 ? $at : time()),
            'date_creation' => date('Y-m-d H:i:s'),
        ];
        $DB->beginTransaction();
        try {
            $DB->insert(self::REQUESTS, $row);
            $row['id'] = (int) $DB->insertId();
            if ($problem === null) {
                $error = $back ? RemoteMove::ingestReturn($change, $machine, $sheet, $problems) : null;
                // Voltou da assistência, mas a URE já deu como inservível: confirma só o retorno.
                if ($error === null && $back && $machine['status'] === self::LOCKED_STATUS) {
                    $DB->update(self::REQUESTS, ['note' => 'Retorno confirmado. Continua Inservível.'], ['id' => $row['id']]);
                } elseif ($error === null && !self::apply($row, $machine, '', $userId, $problems)) {
                    $error = 'O plugin não aceitou a mudança (máquina em transferência).';
                }
                if ($error !== null) {
                    $DB->update(self::REQUESTS, ['state' => 'invalid', 'note' => $error], ['id' => $row['id']]);
                }
            }
            $DB->commit();
        } catch (Throwable $e) {
            $DB->rollBack();
            // Duas sincronizações ao mesmo tempo: a outra já guardou.
            if (self::exists(self::REQUESTS, $uuid)) {
                return false;
            }
            throw $e;
        }
        return true;
    }

    /** Senha trocada pela própria escola. Se a URE mudou o login no meio do caminho, vale a da URE. */
    private static function ingestPassword(array $change): void
    {
        global $DB;
        foreach (['uuid' => 32, 'salt' => 32, 'hash' => 64, 'version' => 16] as $key => $size) {
            if (!is_string($change[$key] ?? null) || !preg_match('/^[a-f0-9]{' . $size . '}$/D', $change[$key])) {
                return;
            }
        }
        $entityId = (int) ($change['entity'] ?? -1);
        $login    = self::logins()[$entityId] ?? null;
        if (self::exists(self::LOGS, $change['uuid']) || $login === null || (int) $login['id'] === 0) {
            return;
        }
        $who = ' (' . self::text($change['by'] ?? '', 120) . ' · ' . self::text($change['via'] ?? '', 120) . ')';
        if ((int) $login['is_active'] !== 1 || !is_string($change['from'] ?? null) || (string) $login['version'] !== $change['from']) {
            self::log('login', $login['entity_name'] . ': troca de senha da escola descartada, o login mudou no GLPI' . $who, $change['uuid']);
            return;
        }
        $DB->beginTransaction();
        try {
            $DB->update(self::LOGINS, ['salt' => $change['salt'], 'hash' => $change['hash'], 'version' => $change['version'],
                'date_mod' => date('Y-m-d H:i:s')], ['entities_id' => $entityId, 'version' => $change['from']]);
            self::log('login', $login['entity_name'] . ': a escola trocou a própria senha' . $who, $change['uuid']);
            $DB->commit();
        } catch (Throwable $e) {
            $DB->rollBack();
            throw $e;
        }
    }

    /** Aprova e aplica pelas regras do plugin, ou recusa. Devolve o estado final do pedido. */
    public static function decide(int $id, bool $approve, string $note = '', int $userId = 0): string
    {
        global $DB;
        // Com $userId, a decisão veio da página: vale a permissão desse usuário, lida do banco.
        if (!($userId > 0 ? self::userCanManage($userId) : self::canManage())) {
            throw new RuntimeException('Sem permissão para decidir pedidos das escolas.');
        }
        $request = $DB->request(['FROM' => self::REQUESTS, 'WHERE' => ['id' => $id], 'LIMIT' => 1])->current();
        if (!is_array($request)) {
            throw new RuntimeException('Pedido não encontrado.');
        }
        $state = $approve ? 'applied' : 'rejected';
        $DB->beginTransaction();
        try {
            // Só quem tirar o pedido de "pending" continua: duplo clique não aplica duas vezes.
            $DB->update(self::REQUESTS, [
                'state' => $state, 'note' => self::text($note, 500),
                'users_id' => $userId > 0 ? $userId : (int) Session::getLoginUserID(), 'date_decision' => date('Y-m-d H:i:s'),
            ], ['id' => $id, 'state' => 'pending']);
            $affected = method_exists($DB, 'getAffectedRows') ? $DB->getAffectedRows() : $DB->affectedRows();
            if ((int) $affected !== 1) {
                throw new RuntimeException('Este pedido já foi decidido.');
            }
            if ($approve) {
                $machine = self::machine((int) $request['items_id']);
                $problem = self::problem($machine, (int) $request['entities_id'], (string) $request['base']);
                if ($problem === null && !self::apply($request, $machine, $note, $userId)) {
                    $problem = ['invalid', 'O plugin não aceitou a mudança (máquina em transferência).'];
                }
                if ($problem !== null) {
                    $state = $problem[0];
                    $DB->update(self::REQUESTS, ['state' => $state, 'note' => $problem[1]], ['id' => $id]);
                }
            }
            $DB->commit();
            return $state;
        } catch (Throwable $e) {
            $DB->rollBack();
            throw $e;
        }
    }

    private static function apply(array $request, array $machine, string $note, int $userId, ?array $problems = null): bool
    {
        $record = $machine['record'];
        $sheet  = (string) $request['status_to'];
        $status = self::statusMap()[$sheet] ?? null;
        if ($status === null) {
            return false;
        }
        $components = json_decode((string) ($record['components'] ?? ''), true);
        // Mudança da escola: os componentes seguem a checklist; Disponível limpa, Não localizado mantém.
        if ($problems !== null && $sheet !== 'Não localizado' && ($problems !== [] || $sheet === 'Disponível')) {
            $components = self::components($problems, (string) $machine['type']);
        }
        $reason = $request['reason'] . "\n\nPedido da " . ($request['via'] === 'URE' ? 'URE' : 'escola') . ' #' . $request['id'] . ' (' . $sheet . '), por ' . $request['requester']
            . ' · ' . $request['via'] . ', em ' . date('d/m/Y H:i', strtotime((string) $request['date_request']))
            . (trim($note) !== '' ? '. Observação da URE: ' . self::text($note, 500) : '');
        $stateId = 0;
        if (in_array($sheet, self::OWN_STATE, true)) {
            foreach (self::names('glpi_states') as $id => $name) {
                if (self::plain($name) === self::plain($sheet)) {
                    $stateId = $id;
                    break;
                }
            }
        }
        return MaintenanceRecord::saveRecord(
            (string) $machine['itemtype'],
            (int) $machine['id'],
            $status,
            $reason,
            is_array($components) ? $components : [],
            [],
            (int) ($record['users_id_tech'] ?? 0),
            $status === MaintenanceRecord::STATUS_MANUTENCAO ? ($record['expected_return_date'] ?? null) : null,
            $stateId,
            $userId
        );
    }

    /** Só o que ainda pode dar certo aparece com o botão; a conferência de verdade é em undo(). */
    public static function canUndo(array $request): bool
    {
        return (string) $request['state'] === 'applied' && strtotime((string) ($request['date_decision'] ?? '') ?: (string) $request['date_creation']) > time() - 48 * 3600;
    }

    /** Última mudança da máquina, se for exatamente a que tem esta marca e ainda der para desfazer. */
    public static function undoChange(string $itemtype, int $itemsId, string $mark, int $statesBefore, int $author): ?string
    {
        $last = MaintenanceRecord::getUndoableChange($itemtype, $itemsId);
        if ($last === null) {
            return 'passou das 48 horas ou não há mudança para desfazer.';
        }
        if (!str_contains((string) $last['reason'], $mark)) {
            return 'o status já mudou de novo depois disso.';
        }
        return MaintenanceRecord::undoLastChange($itemtype, $itemsId, $statesBefore, $author) ? null : 'o plugin não conseguiu desfazer.';
    }

    /** Desfaz uma mudança de status da escola, se nada mexeu na máquina depois. */
    public static function undo(int $id, int $userId = 0): string
    {
        global $DB;
        if (!($userId > 0 ? self::userCanManage($userId) : self::canManage())) {
            throw new RuntimeException('Sem permissão para desfazer mudanças das escolas.');
        }
        $author  = $userId > 0 ? $userId : (int) Session::getLoginUserID();
        $request = $DB->request(['FROM' => self::REQUESTS, 'WHERE' => ['id' => $id], 'LIMIT' => 1])->current();
        if (!is_array($request) || (string) $request['state'] !== 'applied') {
            throw new RuntimeException('Esta mudança não pode ser desfeita.');
        }
        $machine = self::machine((int) $request['items_id']);
        $problem = null;
        if ($machine === null || $machine['entities_id'] !== (int) $request['entities_id']) {
            $problem = 'a máquina não está mais nesta escola.';
        } elseif ($machine['locked']) {
            $problem = 'a máquina está em transferência.';
        } elseif ($machine['status'] !== (string) $request['status_to']) {
            $problem = 'o status já mudou de novo depois disso.';
        }
        if ($problem !== null) {
            throw new RuntimeException('Não desfeito: ' . $problem);
        }
        $DB->beginTransaction();
        try {
            $DB->update(self::REQUESTS, ['state' => 'undone', 'users_id' => $author, 'date_decision' => date('Y-m-d H:i:s')], ['id' => $id, 'state' => 'applied']);
            if (self::affectedRows() !== 1) {
                throw new RuntimeException('Esta mudança já foi desfeita.');
            }
            $problem = self::undoChange((string) $request['itemtype'], (int) $request['items_id'], 'Pedido da escola #' . $id . ' (',
                (int) ($request['states_id_before'] ?? 0), $author);
            if ($problem !== null) {
                throw new RuntimeException('Não desfeito: ' . $problem);
            }
            // Era a volta da assistência: a máquina volta a ficar "na assistência".
            if ((int) ($request['move_items_id'] ?? 0) > 0) {
                RemoteMove::reopenItem((int) $request['move_items_id']);
            }
            $DB->commit();
        } catch (Throwable $e) {
            $DB->rollBack();
            throw $e;
        }
        return 'undone';
    }

    public static function pendingCount(): int
    {
        try {
            return (int) countElementsInTable(self::REQUESTS, ['state' => 'pending'])
                + (int) countElementsInTable(RemoteMove::MOVES, ['state' => 'pending']);
        } catch (Throwable $e) {
            return 0;
        }
    }

    // ---- Conversa com o Apps Script ----

    public static function call(string $action, array $payload = []): array
    {
        if (!self::configured()) {
            throw new RuntimeException('Configure a URL e o segredo do Apps Script.');
        }
        $body = ['secret' => self::secret(), 'action' => $action] + $payload;
        if (self::$transport !== null) {
            $data = (self::$transport)($body);
        } else {
            $handle = curl_init((string) self::settings()['url']);
            curl_setopt_array($handle, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                // O Apps Script responde com um redirecionamento para o resultado.
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 5,
                CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT        => 60,
            ]);
            $response = curl_exec($handle);
            if ($response === false) {
                throw new RuntimeException('Conexão com o Apps Script falhou: ' . curl_error($handle));
            }
            $data = json_decode((string) $response, true);
        }
        if (!is_array($data)) {
            throw new RuntimeException('O Apps Script não respondeu como esperado. Confira a URL e se ele foi publicado para "qualquer pessoa".');
        }
        if (empty($data['ok'])) {
            throw new RuntimeException('Apps Script: ' . mb_substr((string) ($data['error'] ?? 'erro desconhecido'), 0, 200));
        }
        return $data;
    }

    /**
     * Últimas mudanças de cada máquina, para a URE ver na página.
     * @return array<string, array<int, array<string, mixed>>> "itemtype#id" => mudanças, da mais nova para a mais velha.
     */
    private static function histories(): array
    {
        global $DB;
        $users = [];
        foreach ($DB->request(['SELECT' => ['id', 'name', 'realname', 'firstname'], 'FROM' => 'glpi_users']) as $u) {
            $users[(int) $u['id']] = trim(($u['firstname'] ?? '') . ' ' . ($u['realname'] ?? '')) ?: (string) ($u['name'] ?? '');
        }
        $list = [];
        foreach ($DB->request(['SELECT' => ['id', 'itemtype', 'items_id', 'status_old', 'status_new', 'record_type', 'reason', 'action_description', 'is_undone', 'users_id', 'date_creation'],
            'FROM' => 'glpi_plugin_assetmgrstatus_histories', 'ORDER' => ['id DESC']]) as $h) {
            $key = $h['itemtype'] . '#' . $h['items_id'];
            if (count($list[$key] ?? []) >= self::HISTORY_ITEMS) {
                continue;
            }
            $type   = (string) ($h['record_type'] ?? '');
            $status = $type === '' || $type === 'status_change';
            $text   = self::text($status ? ($h['reason'] ?? '') : (($h['action_description'] ?? '') ?: ($h['reason'] ?? '')), 5000);
            $list[$key][] = [
                'from' => $status ? MaintenanceRecord::getStatusLabel((string) ($h['status_old'] ?? '')) : '',
                'to' => MaintenanceRecord::getStatusLabel($status ? (string) $h['status_new'] : $type),
                'text' => mb_substr(trim(strip_tags($text)), 0, 260), 'by' => $users[(int) ($h['users_id'] ?? 0)] ?? '',
                'undone' => (int) ($h['is_undone'] ?? 0) === 1, 'at' => (string) ($h['date_creation'] ?? ''),
            ];
        }
        return $list;
    }

    /** O que a página mostra e usa para o login de uma escola. */
    private static function snapshot(array $login, array $machines, array $histories): array
    {
        global $DB;
        $list = [];
        $history = [];
        foreach ($machines as $m) {
            if (isset($histories[$m['itemtype'] . '#' . $m['id']])) {
                $history[$m['id']] = $histories[$m['itemtype'] . '#' . $m['id']];
            }
            $list[] = ['id' => $m['id'], 'name' => $m['name'], 'serial' => $m['serial'], 'control' => $m['control'], 'ident' => $m['ident'],
                'type' => $m['type'], 'category' => $m['category'] ?? $m['type'], 'maker' => $m['maker'], 'status' => $m['status'], 'locked' => $m['locked'], 'base' => $m['base'],
                'move' => $m['move'] === null ? '' : ($m['move']['status'] === 'waiting' ? 'waiting' : $m['move']['kind']),
                'where' => $m['move'] === null ? ($m['transfer'] ? 'Em transferência' : '') : RemoteMove::where($m['move'])];
        }
        $requests = [];
        // Os pendentes vão sempre, mesmo os antigos: é o que impede pedido repetido na página.
        foreach ([['pending', 1000], [['applied', 'rejected', 'conflict', 'invalid', 'undone'], 80]] as [$state, $limit]) {
            foreach ($DB->request([
                'FROM' => self::REQUESTS, 'WHERE' => ['entities_id' => (int) $login['entities_id'], 'state' => $state],
                'ORDER' => ['id DESC'], 'LIMIT' => $limit,
            ]) as $r) {
                $requests[] = ['uuid' => (string) $r['uuid'], 'id' => (int) $r['items_id'], 'name' => (string) $r['item_name'],
                    'status' => (string) $r['status_to'], 'reason' => (string) $r['reason'], 'by' => (string) $r['requester'],
                    'state' => (string) $r['state'], 'note' => (string) $r['note'], 'at' => (string) $r['date_request']];
            }
        }
        foreach ([['pending', 500], [['applied', 'rejected', 'conflict', 'invalid', 'done', 'undone'], 40]] as [$state, $limit]) {
            foreach ($DB->request(['FROM' => RemoteMove::MOVES, 'WHERE' => ['entities_id' => (int) $login['entities_id'], 'state' => $state],
                'ORDER' => ['id DESC'], 'LIMIT' => $limit]) as $m) {
                $items = RemoteMove::items((int) $m['id']);
                $requests[] = ['uuid' => (string) $m['uuid'], 'move' => true, 'ids' => array_map(static fn (array $i): int => (int) $i['items_id'], $items),
                    'name' => 'Transferência para ' . (RemoteMove::KINDS[$m['kind']] ?? '?') . ' (' . count($items) . ')',
                    'items' => array_map(static fn (array $i): string => (string) $i['item_name'], $items), 'status' => '', 'reason' => (string) $m['reason'], 'person' => (string) $m['person'],
                    'by' => (string) $m['requester'], 'state' => (string) $m['state'], 'note' => (string) $m['note'], 'at' => (string) $m['date_request']];
            }
        }
        usort($requests, static fn (array $a, array $b): int => strcmp($b['at'], $a['at']) ?: strcmp($a['uuid'], $b['uuid']));
        return [
            'id' => (int) $login['entities_id'], 'name' => (string) $login['entity_name'], 'cie' => ltrim((string) $login['cie'], '0'),
            'active' => true, 'salt' => (string) $login['salt'], 'hash' => (string) $login['hash'],
            'iterations' => self::ITERATIONS, 'version' => (string) $login['version'],
            'emails' => self::parseEmails((string) $login['emails']), 'machines' => $list, 'requests' => $requests,
            'history' => $history === [] ? new \stdClass() : $history,
        ];
    }

    /** @return array<string, string[]> Tipo (rótulo) => checklist. */
    private static function problemLists(): array
    {
        $lists = [];
        foreach (self::TYPES as $type) {
            $label = MaintenanceRecord::getAssetTypes()[$type]['label'];
            $lists[$label] = self::problemsFor($label);
        }
        return $lists;
    }

    /** Busca pedidos e atualiza a página. Confirma o recebimento só depois de tudo guardado. */
    public static function sync(bool $force = false): array
    {
        global $DB;
        $result = ['received' => 0, 'pushed' => 0];
        if (!self::configured()) {
            return $result;
        }
        if (!$DB->getLock('assetmgrstatus_remote')) {
            throw new RuntimeException('Já existe uma sincronização em andamento.');
        }
        try {
            $start = time();
            $pull  = self::call('pull', ['settings' => [
                'statuses' => self::SCHOOL_STATUSES, 'need_problems' => self::NEED_PROBLEMS, 'problems' => self::problemLists(),
                'client_id' => (string) (self::settings()['client_id'] ?? ''),
            ]]);
            $ack = [];
            foreach ((array) ($pull['passwords'] ?? []) as $change) {
                if (is_array($change)) {
                    self::ingestPassword($change);
                    $ack[] = (string) ($change['uuid'] ?? '');
                }
            }
            foreach ((array) ($pull['changes'] ?? []) as $change) {
                if (is_array($change)) {
                    $result['received'] += self::ingest($change) ? 1 : 0;
                    $ack[] = (string) ($change['uuid'] ?? '');
                }
            }
            foreach ((array) ($pull['idents'] ?? []) as $batch) {
                if (is_array($batch)) {
                    $result['received'] += RemoteIdent::ingest($batch) ? 1 : 0;
                    $ack[] = (string) ($batch['uuid'] ?? '');
                }
            }
            foreach ((array) ($pull['checks'] ?? []) as $batch) {
                // Inventário do mês, que não existe mais: só esvazia a fila do script antigo.
                if (is_array($batch)) {
                    $ack[] = (string) ($batch['uuid'] ?? '');
                }
            }
            foreach ((array) ($pull['moves'] ?? []) as $move) {
                if (is_array($move)) {
                    $result['received'] += RemoteMove::ingest($move) ? 1 : 0;
                    $ack[] = (string) ($move['uuid'] ?? '');
                }
            }
            foreach ((array) ($pull['decisions'] ?? []) as $decision) {
                if (is_array($decision)) {
                    self::ingestDecision($decision);
                    $ack[] = (string) ($decision['uuid'] ?? '');
                }
            }
            foreach ((array) ($pull['events'] ?? []) as $event) {
                $uuid = is_array($event) && is_string($event['uuid'] ?? null) ? $event['uuid'] : '';
                if (preg_match('/^[a-f0-9]{32}$/D', $uuid)) {
                    if (!self::exists(self::LOGS, $uuid)) {
                        self::log('page', self::text($event['text'] ?? '', 500), $uuid);
                    }
                    $ack[] = $uuid;
                }
            }
            $last = strtotime((string) (self::settings()['date_push'] ?? ''));
            if ($force || $ack !== [] || !empty($pull['empty']) || $last === false || time() - $last >= self::PUSH_SECONDS) {
                if (!empty($pull['empty'])) {
                    // Script novo ou dados apagados no Drive: manda tudo de novo.
                    self::resetPush();
                }
                RemoteMove::maintain();
                RemoteIdent::reconcile(self::machines([]));
                $result['pushed'] = self::push($start, $complete);
                self::store(['date_push' => $complete ? date('Y-m-d H:i:s') : null]);
            }
            if ($ack !== []) {
                self::call('ack', ['uuids' => $ack]);
            }
            self::store(['date_sync' => date('Y-m-d H:i:s'), 'last_error' => '']);
        } catch (Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 500);
            if ($error !== (string) (self::settings()['last_error'] ?? '')) {
                self::log('error', $error);
            }
            self::store(['last_error' => $error]);
            throw $e;
        } finally {
            $DB->releaseLock('assetmgrstatus_remote');
        }
        if ($result['received'] > 0 || $force) {
            self::log('sync', $result['received'] . ' pedido(s) recebido(s), ' . $result['pushed'] . ' escola(s) atualizada(s)');
        }
        return $result;
    }

    /** Manda só as escolas que mudaram desde o último envio. */
    private static function push(int $start, ?bool &$complete): int
    {
        global $DB;
        $complete = true;
        $pushed   = 0;
        $byEntity = [];
        $machines   = self::machines([]);
        $categories = self::categories(array_keys($machines));
        $histories  = self::histories();
        foreach ($machines as $m) {
            $m['category'] = $categories[$m['id']] ?? $m['type'];
            $byEntity[$m['entities_id']][] = $m;
        }
        $admin = self::adminSnapshot($machines);
        $sha   = hash('sha256', (string) json_encode($admin, JSON_INVALID_UTF8_SUBSTITUTE));
        if ($sha !== (string) (self::settings()['admin_sha'] ?? '')) {
            try {
                self::call('push_admin', ['data' => $admin]);
                self::store(['admin_sha' => $sha]);
            } catch (RuntimeException $e) {
                // Script ainda na versão antiga: as escolas continuam sincronizando.
                if (!str_contains($e->getMessage(), 'Ação desconhecida')) {
                    throw $e;
                }
            }
        }
        foreach (self::logins() as $entityId => $login) {
            if ((int) $login['id'] === 0) {
                continue;
            }
            $snapshot = (int) $login['is_active'] === 1
                ? self::snapshot($login, $byEntity[$entityId] ?? [], $histories) : ['id' => $entityId, 'active' => false];
            $sha = hash('sha256', (string) json_encode($snapshot, JSON_INVALID_UTF8_SUBSTITUTE));
            if ($sha === (string) $login['pushed_sha']) {
                continue;
            }
            if (time() - $start > self::TIME_BUDGET) {
                $complete = false;
                break;
            }
            self::call('push', ['entity' => $snapshot]);
            $DB->update(self::LOGINS, ['pushed_sha' => $sha, 'date_push' => date('Y-m-d H:i:s')], ['entities_id' => $entityId]);
            $pushed++;
        }
        return $pushed;
    }

    public static function log(string $type, string $message, ?string $uuid = null): void
    {
        global $DB;
        $DB->insert(self::LOGS, [
            'uuid' => $uuid, 'type' => $type, 'message' => mb_substr($message, 0, 500),
            'users_id' => (int) Session::getLoginUserID(), 'date_creation' => date('Y-m-d H:i:s'),
        ]);
    }

    public static function cronInfo($name): array
    {
        return ['description' => 'Página das escolas: buscar pedidos de status e atualizar as máquinas'];
    }

    public static function cronSyncRemote($task = null): int
    {
        try {
            $result = self::sync();
        } catch (Throwable $e) {
            if ($task !== null) {
                $task->log('Página das escolas: ' . $e->getMessage());
            }
            return 0;
        }
        $total = $result['received'] + $result['pushed'];
        if ($task !== null && $total > 0) {
            $task->addVolume($total);
        }
        return $total > 0 ? 1 : 0;
    }
}
