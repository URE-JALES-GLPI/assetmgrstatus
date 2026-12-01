<?php
// Testa RemoteStatus + MaintenanceRecord::saveRecord com banco de mentira, sem GLPI: php tests/remote.php
namespace {
    error_reporting(E_ALL);
    set_error_handler(static function ($n, $m, $f, $l) { throw new ErrorException($m, 0, $n, $f, $l); });
    if (PHP_SAPI !== 'cli') {
        exit;
    }
    define('GLPI_ROOT', __DIR__);
    define('READ', 1);
    define('UPDATE', 2);
    class CommonGLPI {}
    class CommonDBTM extends CommonGLPI
    {
        public $input = [];
        public $fields = [];
    }
    class GLPIKey
    {
        public function encrypt($v) { return strrev($v); }
        public function decrypt($v) { return strrev($v); }
    }
    class Session
    {
        public static $user = 7;
        public static $rights = true;
        public static $message = '';
        public static function addMessageAfterRedirect($m, $a, $b) { self::$message = $m; }
        public static function haveRight($a, $b) { return self::$rights; }
        public static function getLoginUserID() { return self::$user; }
    }
    function countElementsInTable($t, $w) { global $DB; return $DB->request(['FROM' => $t, 'WHERE' => $w])->count(); }

    class Rows extends ArrayIterator {}

    class FakeDB
    {
        public array $t = [];
        public bool $lock = true;
        private int $affected = 0;
        private ?array $saved = null;
        public $onInsert = null;

        private function match(array $row, array $where): bool
        {
            foreach ($where as $k => $v) {
                $cur = $row[$k] ?? null;
                if (is_array($v) && ($v[0] ?? null) === '>') {
                    $ok = $cur > $v[1];
                } elseif (is_array($v)) {
                    $ok = in_array((string) $cur, array_map('strval', $v), true);
                } else {
                    $ok = (string) $cur === (string) $v;
                }
                if (!$ok) {
                    return false;
                }
            }
            return true;
        }
        public function request(array $q): Rows
        {
            $rows = array_values(array_filter($this->t[$q['FROM']] ?? [], fn ($r) => $this->match($r, $q['WHERE'] ?? [])));
            if (($q['ORDER'][0] ?? '') === 'date_creation DESC') {
                $rows = array_reverse($rows);
                usort($rows, fn ($x, $y) => strcmp($y['date_creation'], $x['date_creation']));
            }
            if (($q['ORDER'][0] ?? '') === 'id DESC') {
                $rows = array_reverse($rows);
            }
            return new Rows(array_slice($rows, 0, $q['LIMIT'] ?? null));
        }
        public function insert(string $t, array $v): bool
        {
            if ($this->onInsert) {
                ($this->onInsert)($t, $v);
            }
            foreach ($this->t[$t] ?? [] as $r) {
                if (str_ends_with($t, '_remote_idents') && $r['entities_id'] === $v['entities_id'] && $r['number'] === $v['number']) {
                    throw new RuntimeException('Duplicate number');
                }
                if (($v['uuid'] ?? null) !== null && ($r['uuid'] ?? null) === $v['uuid']) {
                    throw new RuntimeException('Duplicate entry');
                }
            }
            $this->last = count($this->t[$t] ?? []) + 1;
            if (str_ends_with($t, '_remote_moves')) {
                $v += ['tralla_cards_id' => 0, 'report_sent_at' => null, 'report_error' => '', 'report_to' => '', 'date_decision' => null, 'signed_at' => null, 'signer_name' => '', 'signature_sha256' => ''];
            } elseif (str_ends_with($t, '_move_items')) {
                $v += ['status_back' => '', 'states_id_before' => 0, 'ready_at' => null, 'ready_tried_at' => null];
            } elseif (str_ends_with($t, '_remote_checks')) {
                foreach ($this->t[$t] ?? [] as $r) {
                    if ([$r['month'], $r['itemtype'], $r['items_id']] === [$v['month'], $v['itemtype'], $v['items_id']]) {
                        throw new RuntimeException('Duplicate check');
                    }
                }
            }
            $this->t[$t][] = $v + ['pushed_sha' => '', 'transfer_status' => null, 'id' => count($this->t[$t] ?? []) + 1];
            return true;
        }
        public function update(string $t, array $v, array $w): bool
        {
            $this->affected = 0;
            foreach ($this->t[$t] ?? [] as $i => $r) {
                if ($this->match($r, $w)) {
                    $this->t[$t][$i] = $v + $r;
                    $this->affected++;
                }
            }
            return true;
        }
        public function delete(string $t, array $w): bool { $this->t[$t] = array_values(array_filter($this->t[$t] ?? [], fn ($r) => !$this->match($r, $w))); return true; }
        public function tableExists(string $t): bool { return isset($this->t[$t]); }
        private int $last = 0;
        public function insertId(): int { return $this->last; }
        public function getAffectedRows(): int { return $this->affected; }
        public function beginTransaction(): void { $this->saved = $this->t; }
        public function commit(): void { $this->saved = null; }
        public function rollBack(): void { $this->t = $this->saved; $this->saved = null; }
        public function getLock($n): bool { return $this->lock; }
        public function releaseLock($n) {}
    }

    require __DIR__ . '/../src/MaintenanceRecord.php';
    require __DIR__ . '/../src/RemoteStatus.php';
    require __DIR__ . '/../src/RemoteMove.php';
    require __DIR__ . '/../src/RemoteIdent.php';
    require __DIR__ . '/../src/RemoteCheck.php';
    define('ERROR', 2);
}

namespace Test {

    use GlpiPlugin\Assetmgrstatus\RemoteCheck as C;
    use GlpiPlugin\Assetmgrstatus\RemoteIdent as I;
    use GlpiPlugin\Assetmgrstatus\RemoteMove as M;
    use GlpiPlugin\Assetmgrstatus\RemoteStatus as R;

    $n = 0;
    $ok = static function ($v, string $label) use (&$n): void {
        if (!$v) {
            fwrite(STDERR, "FALHOU: $label\n");
            exit(1);
        }
        $n++;
        echo "ok $label\n";
    };
    $fails = static function (callable $f): string {
        try {
            $f();
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
        return '';
    };
    $REC  = 'glpi_plugin_assetmgrstatus_records';
    $HIST = 'glpi_plugin_assetmgrstatus_histories';
    $TYPE = 'Glpi\\CustomAsset\\NotebookAsset';
    $DB = $GLOBALS['DB'] = new \FakeDB();
    $asset = static fn (int $id, int $ent, int $state = 1, int $def = 2): array => ['id' => $id, 'name' => "NB$id", 'serial' => "S$id", 'otherserial' => '',
        'states_id' => $state, 'entities_id' => $ent, 'manufacturers_id' => 1, 'assets_assetdefinitions_id' => $def, 'is_deleted' => 0, 'is_template' => 0];
    $DB->t = [
        'glpi_entities' => [['id' => 0, 'name' => 'URE'], ['id' => 1, 'name' => 'EE Um'], ['id' => 2, 'name' => 'EE Dois']],
        'glpi_states' => [['id' => 1, 'name' => 'Estoque'], ['id' => 9, 'name' => 'Ativo'], ['id' => 10, 'name' => 'Inativo'], ['id' => 16, 'name' => 'Manutenção'], ['id' => 30, 'name' => 'Não localizado']],
        'glpi_manufacturers' => [['id' => 1, 'name' => 'Positivo']],
        'glpi_assets_assetdefinitions' => [['id' => 2, 'system_name' => 'Notebook'], ['id' => 3, 'system_name' => 'Switch']],
        'glpi_assets_assets' => [$asset(11, 1), $asset(12, 1), $asset(13, 1), $asset(14, 1, 1, 3), $asset(15, 1), $asset(16, 1), $asset(17, 1), $asset(21, 2)],
        $REC => [
            ['id' => 1, 'itemtype' => $TYPE, 'items_id' => 12, 'am_status' => 'manutencao', 'transfer_status' => 'transferido', 'date_mod' => '2026-01-01 00:00:00', 'components' => '[]', 'reason' => ''],
            ['id' => 2, 'itemtype' => $TYPE, 'items_id' => 13, 'am_status' => 'ativo', 'transfer_status' => null, 'date_mod' => '2026-01-01 00:00:00', 'components' => '{"screen":"trincada"}', 'reason' => 'antigo', 'users_id_tech' => 5, 'expected_return_date' => null],
        ],
        $HIST => [],
    ];

    $ok($fails(fn () => R::saveSettings('http://mal.com/exec', 'x', '', [])) !== '', 'URL fora do Google recusada');
    $ok($fails(fn () => R::saveSettings('', '', '', ['Danificado' => 'roubado'])) !== '', 'status inválido no mapa recusado');
    R::saveSettings('https://script.google.com/macros/s/ABC/exec', 'segredo', '', []);
    $ok(R::configured() && $DB->t[R::SETTINGS][0]['secret_encrypted'] !== 'segredo', 'segredo guardado cifrado');

    $p = R::saveLogin(1, '27054', "Um@educacao.sp.gov.br", true, '');
    $row = $DB->t[R::LOGINS][0];
    $ok(preg_match('/^[a-z0-9]{4}-[a-z0-9]{4}-[a-z0-9]{4}$/', $p) === 1 && strpos(json_encode($DB->t), $p) === false, 'senha gerada e nunca guardada em texto');
    $ok($row['hash'] === hash_pbkdf2('sha256', $p, $row['salt'], 20000, 64) && strlen($row['hash']) === 64, 'hash PBKDF2 com sal');
    $ok($fails(fn () => R::saveLogin(2, '27054', '', true)) !== '', 'CIE repetido recusado');
    $ok($fails(fn () => R::saveLogin(2, '027054', '', true)) !== '' && $fails(fn () => R::saveLogin(2, '0000', '', true)) !== '', 'CIE repetido com zero na frente recusado');
    $ok($fails(fn () => R::saveLogin(2, '27066', 'um@educacao.sp.gov.br', true)) !== '', 'e-mail de duas escolas recusado');
    $ok($fails(fn () => R::saveLogin(2, '27066', '', true, 'curta')) !== '', 'senha curta recusada');
    $v = $row['version'];
    R::saveLogin(1, '27054', 'um@educacao.sp.gov.br', true);
    $ok($DB->t[R::LOGINS][0]['version'] === $v, 'salvar sem mudar não derruba sessões');
    R::saveLogin(1, '27054', 'um@educacao.sp.gov.br', true, 'outra-senha-1');
    $ok($DB->t[R::LOGINS][0]['version'] !== $v, 'senha nova derruba sessões');
    R::saveLogin(2, '027066', '', true, '');

    $before = $DB->t[R::LOGINS];
    $ok($fails(fn () => R::setPasswordForAll('curta')) !== '' && $DB->t[R::LOGINS] === $before, 'senha única curta não muda ninguém');
    $ok(R::setPasswordForAll('senha.123') === 2 && count($DB->t[R::LOGINS]) === 2, 'senha única só em quem já tem login');
    $l = $DB->t[R::LOGINS];
    $ok($l[0]['hash'] === R::hash('senha.123', $l[0]['salt']) && $l[1]['hash'] === R::hash('senha.123', $l[1]['salt']) && $l[0]['salt'] !== $l[1]['salt'], 'senha única com sal diferente por escola');
    $ok($l[0]['cie'] === '27054' && $l[0]['emails'] === 'um@educacao.sp.gov.br' && $l[0]['version'] !== $before[0]['version'], 'senha única mantém CIE e e-mails e derruba sessões');

    // Apps Script de mentira
    $box = ['changes' => [], 'events' => [], 'passwords' => [], 'decisions' => [], 'moves' => [], 'idents' => []];
    $adminData = null;
    $pushed = [];
    $fail = null;
    $calls = [];
    R::$transport = function (array $b) use (&$box, &$pushed, &$fail, &$calls, &$adminData): array {
        if ($b['action'] === 'push_admin') {
            $adminData = $b['data'];
        }
        $calls[] = $b['action'];
        if ($b['secret'] !== 'segredo') {
            return ['ok' => false, 'error' => 'Segredo inválido.'];
        }
        if ($fail === $b['action']) {
            throw new \RuntimeException('rede caiu');
        }
        if ($b['action'] === 'push') {
            $pushed[$b['entity']['id']] = $b['entity'];
        }
        if ($b['action'] === 'ack') {
            foreach (['changes', 'events', 'passwords', 'decisions', 'moves', 'idents'] as $k) {
                $box[$k] = array_values(array_filter($box[$k], fn ($c) => !in_array($c['uuid'], $b['uuids'], true)));
            }
        }
        return ['ok' => true] + $box;
    };
    $r = R::sync(true);
    $ids = array_column($pushed[1]['machines'], 'id');
    $ok($r['pushed'] === 2 && $ids === [11, 12, 13, 15, 16, 17], 'envia por escola só os tipos permitidos (sem switch)');
    $ok($pushed[2]['cie'] === '27066', 'CIE vai para a página sem o zero da frente');
    $ok(array_column($pushed[2]['machines'], 'id') === [21], 'cada escola recebe só as máquinas dela');
    $ok($pushed[1]['machines'][1]['locked'] === true, 'transferência vai marcada');
    $ok(R::sync(true)['pushed'] === 0, 'sem mudança não reenvia');
    $ok($pushed[1]['machines'][0]['category'] === 'Notebook', 'sem categoria no cadastro, vale o tipo');
    $baseBefore = $pushed[1]['machines'][0]['base'];
    $DB->t['glpi_assets_customfielddefinitions'] = [['id' => 5, 'system_name' => 'categoria_equipamento', 'type' => 'StringType', 'itemtype' => '']];
    $DB->update('glpi_assets_assets', ['custom_fields' => '{"5":"Notebook Multiplica"}'], ['id' => 11]);
    R::sync(true);
    $ok($pushed[1]['machines'][0]['category'] === 'Notebook Multiplica' && $pushed[1]['machines'][1]['category'] === 'Notebook', 'categoria vem do cadastro da máquina');
    $ok($pushed[1]['machines'][0]['base'] === $baseBefore, 'categoria não provoca conflito');
    $base = static function (int $id) use (&$pushed): string {
        foreach ($pushed as $e) {
            foreach ($e['machines'] as $m) {
                if ($m['id'] === $id) {
                    return $m['base'];
                }
            }
        }
        return '';
    };
    $mk = static fn (int $ent, int $id, string $st = 'Danificado', array $x = []): array => $x + ['uuid' => bin2hex(random_bytes(16)), 'entity' => $ent, 'id' => $id, 'base' => $base($id),
        'status' => $st, 'reason' => 'tela quebrada', 'by' => 'Ana Souza', 'via' => 'CIE 27054', 'at' => gmdate('c')];
    $get = static function (string $uuid) use ($DB): array {
        foreach ($DB->t[R::REQUESTS] as $r) {
            if ($r['uuid'] === $uuid) {
                return $r;
            }
        }
        return [];
    };

    $c = $mk(1, 17, 'Danificado', ['problems' => ['Tela ou imagem', 'Sistema ou lentidão', 'Inventado'], 'reason' => '']);
    $box['changes'] = [$c];
    $box['events'] = [['uuid' => bin2hex(random_bytes(16)), 'text' => 'EE Um: Ana entrou']];
    $fail = 'push';
    $ok($fails(fn () => R::sync()) === 'rede caiu' && count($box['changes']) === 1, 'queda no meio: não confirma, o pedido continua na fila');
    $fail = null;
    $logs = count($DB->t[R::LOGS]);
    $r = R::sync();
    $ok($r['received'] === 0 && count(array_filter($DB->t[R::REQUESTS], fn ($x) => $x['uuid'] === $c['uuid'])) === 1 && $box['changes'] === [], 'cron repetido não duplica e confirma');
    $ok(count($DB->t[R::LOGS]) === $logs, 'evento do log não duplica');
    $h = $DB->t[$HIST][0];
    $ok($get($c['uuid'])['state'] === 'applied' && count($DB->t[$HIST]) === 1 && $DB->t['glpi_assets_assets'][6]['states_id'] === 10, 'mudança da escola aplica na hora, uma vez só');
    $ok(json_decode($h['components'], true) === ['screen' => 'Tela ou imagem'] && str_contains($h['reason'], 'Sistema ou lentidão') && !str_contains($h['reason'], 'Inventado') && str_contains($h['reason'], 'Ana Souza'), 'checklist vira Componentes Afetados e histórico, sem itens inventados');
    $ok($pushed[1]['machines'][5]['status'] === 'Danificado', 'a página recebe o novo status na mesma sincronização');
    $x = $mk(1, 17, 'Disponível', ['reason' => '']);
    R::ingest($x);
    $ok($get($x['uuid'])['state'] === 'applied' && json_decode(end($DB->t[$HIST])['components'], true) === [], 'voltar para Disponível limpa os componentes');
    R::sync(true);
    $DB->t[$HIST] = [];
    // Pedido guardado pela versão anterior, que esperava aprovação.
    $pending = static function (array $c) use ($DB, $TYPE): void {
        $DB->insert(R::REQUESTS, ['uuid' => $c['uuid'], 'entities_id' => $c['entity'], 'itemtype' => $TYPE, 'items_id' => $c['id'], 'item_name' => 'NB' . $c['id'], 'base' => $c['base'],
            'status_from' => 'Disponível', 'status_to' => $c['status'], 'reason' => $c['reason'], 'requester' => $c['by'], 'via' => $c['via'], 'state' => 'pending', 'note' => '',
            'users_id' => 0, 'date_request' => date('Y-m-d H:i:s')]);
    };
    $c = $mk(1, 11);
    $pending($c);
    R::sync(true);
    $ok(count($pushed[1]['requests']) === 3 && !isset($pushed[1]['requests'][0]['entity']), 'histórico volta para a página da escola');
    $DB->lock = false;
    $ok($fails(fn () => R::sync()) !== '', 'duas sincronizações ao mesmo tempo não rodam');
    $DB->lock = true;

    $bad = [
        'outra escola' => [$mk(2, 11), 'invalid'], 'máquina inexistente' => [$mk(1, 999), 'invalid'], 'em transferência' => [$mk(1, 12), 'invalid'],
        'tipo não permitido' => [$mk(1, 14), 'invalid'], 'status inventado' => [$mk(1, 13, 'Roubado'), 'invalid'], 'sem motivo' => [$mk(1, 13, 'Danificado', ['reason' => ' ']), 'invalid'],
        'conflito na chegada' => [$mk(1, 13, 'Danificado', ['base' => 'velho']), 'conflict'], 'segundo pedido da máquina' => [$mk(1, 11), 'invalid'], 'escola sem login' => [$mk(0, 13), 'invalid'],
    ];
    foreach ($bad as $label => [$x, $state]) {
        R::ingest($x);
        $ok($get($x['uuid'])['state'] === $state, $label . ': ' . $state);
    }
    $ok($get($bad['outra escola'][0]['uuid'])['item_name'] === '', 'nome da máquina de outra escola não volta para quem pediu');
    $ok(R::ingest(['uuid' => "x' OR 1=1"]) === false && R::ingest(['uuid' => ['a']]) === false, 'número de pedido malformado ignorado');
    $ok(R::ingest(['uuid' => bin2hex(random_bytes(16)), 'status' => ['x'], 'reason' => ['y'], 'id' => '1', 'entity' => '1']) === true, 'campos de tipo errado não quebram');

    \Session::$rights = false;
    $ok($fails(fn () => R::decide($get($c['uuid'])['id'], true)) !== '' && $get($c['uuid'])['state'] === 'pending', 'sem permissão não aprova');
    \Session::$rights = true;
    $id = $get($c['uuid'])['id'];
    $ok(R::decide($id, true, 'ok') === 'applied', 'aprovar aplica');
    $h = $DB->t[$HIST][0];
    $ok($h['status_new'] === 'inativo' && $h['users_id'] === 7 && str_contains($h['reason'], 'Ana Souza') && str_contains($h['reason'], 'Danificado') && str_contains($h['reason'], 'CIE 27054'), 'histórico com quem pediu, por onde e quem aprovou');
    $ok($DB->t['glpi_assets_assets'][0]['states_id'] === 10, 'estado do GLPI atualizado pela regra do plugin');
    $ok($fails(fn () => R::decide($id, true)) !== '' && count($DB->t[$HIST]) === 1, 'aprovar duas vezes não aplica de novo');

    $c = $mk(1, 13, 'Não localizado');
    $pending($c);
    R::decide($get($c['uuid'])['id'], true);
    $ok($DB->t['glpi_assets_assets'][2]['states_id'] === 30, 'Não localizado usa o estado próprio do GLPI');
    $ok(end($DB->t[$HIST])['components'] === '{"screen":"trincada"}' && $DB->t[$REC][1]['users_id_tech'] === 5, 'mantém Componentes Afetados e técnico');

    $c = $mk(1, 15);
    $pending($c);
    $DB->update('glpi_assets_assets', ['states_id' => 9], ['id' => 15]);
    $before = count($DB->t[$HIST]);
    $ok(R::decide($get($c['uuid'])['id'], true) === 'conflict' && count($DB->t[$HIST]) === $before && $DB->t['glpi_assets_assets'][4]['states_id'] === 9, 'mudou no GLPI antes de aprovar: conflito, nada gravado');

    R::sync(true);
    $c = $mk(1, 16);
    $pending($c);
    $DB->t[$REC][] = ['id' => 9, 'itemtype' => $TYPE, 'items_id' => 16, 'am_status' => 'ativo', 'transfer_status' => 'transferido', 'date_mod' => '', 'components' => ''];
    $ok(R::decide($get($c['uuid'])['id'], true) === 'invalid', 'entrou em transferência antes de aprovar: não aplica');
    array_pop($DB->t[$REC]);

    $c = $mk(1, 16);
    $pending($c);
    $DB->onInsert = static function (string $t) use ($HIST): void {
        if ($t === $HIST) {
            throw new \RuntimeException('banco caiu');
        }
    };
    $records = count($DB->t[$REC]);
    $ok($fails(fn () => R::decide($get($c['uuid'])['id'], true)) === 'banco caiu' && $get($c['uuid'])['state'] === 'pending' && count($DB->t[$REC]) === $records, 'erro no meio desfaz tudo e o pedido volta a pendente');
    $DB->onInsert = null;
    $ok(R::decide($get($c['uuid'])['id'], false, 'conferir antes') === 'rejected' && count($DB->t[$REC]) === $records, 'recusar não muda a máquina');
    R::sync(true);
    $ok(in_array('conferir antes', array_column($pushed[1]['requests'], 'note'), true), 'motivo da recusa volta para a escola');

    // Acesso da URE
    $DB->t['glpi_users'] = [['id' => 7, 'is_active' => 1, 'is_deleted' => 0], ['id' => 8, 'is_active' => 1, 'is_deleted' => 0], ['id' => 9, 'is_active' => 1, 'is_deleted' => 0]];
    $DB->t['glpi_profiles_users'] = [['users_id' => 7, 'profiles_id' => 4], ['users_id' => 8, 'profiles_id' => 5], ['users_id' => 8, 'profiles_id' => 6]];
    $DB->t['glpi_profilerights'] = [
        ['profiles_id' => 4, 'name' => 'plugin_assetmgrstatus_admin', 'rights' => 1], ['profiles_id' => 4, 'name' => 'plugin_assetmgrstatus', 'rights' => 3],
        ['profiles_id' => 5, 'name' => 'plugin_assetmgrstatus_admin', 'rights' => 1], ['profiles_id' => 6, 'name' => 'plugin_assetmgrstatus', 'rights' => 3]];
    $ok(R::userCanManage(7) && !R::userCanManage(8) && !R::userCanManage(9) && !R::userCanManage(0), 'permissão da URE lida do banco, no mesmo perfil');
    R::sync(true);
    $ok($adminData === null || $adminData['requests'] === [], 'sem acesso criado, nenhum pedido vai para a página da URE');
    $ok($fails(fn () => R::saveOwnAdmin('leo', 'Leo', 'curta-11-ch')) !== '', 'senha da URE exige 12 caracteres');
    \Session::$rights = false;
    $ok($fails(fn () => R::saveOwnAdmin('leo', 'Leo', 'senha-bem-grande')) !== '', 'sem permissão não cria acesso da URE');
    \Session::$rights = true;
    R::saveOwnAdmin('Leo', 'Leo', 'senha-bem-grande');
    $DB->insert(R::ADMINS, ['users_id' => 8, 'login' => 'oito', 'name' => '', 'salt' => 'x', 'hash' => 'x', 'version' => 'v8']);
    $c = $mk(1, 16, 'Danificado', ['base' => $base(16)]);
    $pending($c);
    R::sync(true);
    $ok(array_column($adminData['admins'], 'login') === ['leo'] && $adminData['admins'][0]['hash'] !== 'senha-bem-grande', 'só vai para a página quem tem permissão');
    $ok($adminData['requests'][0]['uuid'] === $c['uuid'] && $adminData['requests'][0]['school'] === 'EE Um', 'URE recebe o pedido com a escola');
    $ver = R::admin(7)['version'];
    $dec = static fn (array $x): array => $x + ['uuid' => bin2hex(random_bytes(16)), 'request' => $c['uuid'], 'approve' => true, 'note' => '', 'user' => 7, 'version' => $ver];
    \Session::$user = 0;
    foreach (['usuário sem permissão' => ['user' => 8, 'version' => 'v8'], 'usuário sem acesso' => ['user' => 9], 'senha já trocada' => ['version' => 'velha'],
        'pedido inexistente' => ['request' => bin2hex(random_bytes(16))], 'recusa sem motivo' => ['approve' => false], 'malformada' => ['uuid' => 'x']] as $label => $x) {
        $box['decisions'] = [$dec($x)];
        R::sync();
        $ok($get($c['uuid'])['state'] === 'pending', 'decisão descartada: ' . $label);
    }
    $hist = count($DB->t[$HIST]);
    $d = $dec(['note' => 'pode']);
    $box['decisions'] = [$d];
    R::sync();
    $last = end($DB->t[$HIST]);
    $ok($get($c['uuid'])['state'] === 'applied' && count($DB->t[$HIST]) === $hist + 1 && $last['users_id'] === 7 && $get($c['uuid'])['users_id'] === 7, 'decisão da página aplicada pelo GLPI no nome de quem aprovou');
    $box['decisions'] = [$d, $dec([])];
    R::sync();
    $ok(count($DB->t[$HIST]) === $hist + 1, 'decisão repetida não aplica de novo');
    $DB->update('glpi_users', ['is_active' => 0], ['id' => 7]);
    R::sync(true);
    $ok($adminData['admins'] === [] && $adminData['requests'] === [], 'usuário desativado sai da página');
    $DB->update('glpi_users', ['is_active' => 1], ['id' => 7]);
    \Session::$user = 7;
    R::removeAdmin(7);
    $ok(R::admin(7) === null, 'acesso da URE removido');

    // Transferências
    R::sync(true);
    $mails = [];
    $cards = [];
    $open  = true;
    $mailFail = false;
    $cardFail = false;
    M::$mailer = function (array $to, array $data) use (&$mails, &$mailFail): void {
        if ($mailFail) {
            throw new \RuntimeException('smtp fora');
        }
        $mails[] = [$to, $data];
    };
    M::$cardMaker = function (int $ent, array $assets, string $text, int $author) use (&$cards, &$cardFail): int {
        if ($cardFail) {
            throw new \RuntimeException('Tralla fora');
        }
        $cards[] = [$ent, $assets, $text, $author];
        return 900 + count($cards);
    };
    M::$cardOpen = function (string $t, int $i) use (&$open): ?bool { return $open; };
    $DB->t['glpi_plugin_tralla_entity_contacts'] = [['entities_id' => 1, 'type' => 'email', 'value' => 'Escola@x.gov.br'], ['entities_id' => 2, 'type' => 'email', 'value' => 'outra@x.gov.br']];
    $DB->update(R::SETTINGS, ['report_emails' => "a@x.gov.br\nb@x.gov.br"], ['id' => 1]);
    $mv = static fn (int $ent, array $ids, string $kind, array $x = []): array => $x + ['uuid' => bin2hex(random_bytes(16)), 'entity' => $ent, 'kind' => $kind,
        'items' => array_map(fn ($i) => ['id' => $i, 'base' => $base($i)], $ids), 'person' => 'Maria  da Silva', 'doc_type' => 'CPF', 'doc' => '529.982.247-25', 'by' => 'Ana Souza', 'via' => 'CIE 27054', 'at' => gmdate('c')];
    $gm = static function (string $uuid) use ($DB): array {
        foreach ($DB->t[M::MOVES] as $r) {
            if ($r['uuid'] === $uuid) {
                return $r;
            }
        }
        return [];
    };
    $state = static fn (int $id): int => (int) $DB->t['glpi_assets_assets'][array_search($id, array_column($DB->t['glpi_assets_assets'], 'id'), true)]['states_id'];
    foreach (['outra escola' => $mv(2, [17], 'ure'), 'destino inventado' => $mv(1, [17], 'casa'), 'sem nome completo' => $mv(1, [17], 'ure', ['person' => 'Maria']), 'CPF falso' => $mv(1, [17], 'ure', ['doc' => '52998224724']), 'documento inventado' => $mv(1, [17], 'ure', ['doc_type' => 'CNH']),
        'em transferência' => $mv(1, [12], 'tech'), 'conflito' => $mv(1, [17], 'ure', ['items' => [['id' => 17, 'base' => 'velho']]]), 'malformada' => $mv(1, [17], 'ure', ['items' => ['x', ['id' => []]], 'person' => ['y'], 'doc' => [], 'doc_type' => []])] as $label => $x) {
        M::ingest($x);
        $ok($gm($x['uuid'])['state'] === 'invalid' && M::items($gm($x['uuid'])['id']) === [], 'transferência não aceita: ' . $label);
    }
    $before = $state(17);
    $u = $mv(1, [17, 16], 'ure');
    $box['moves'] = [$u, $u];
    R::sync();
    $m = $gm($u['uuid']);
    $ok($m['state'] === 'pending' && $box['moves'] === [] && count(M::items($m['id'])) === 2 && $state(17) === $before && $cards === [], 'transferência para a URE espera aprovação, sem mudar nada');
    $ms = array_column($pushed[1]['machines'], null, 'id');
    $ok($ms[17]['locked'] && $ms[17]['move'] === 'waiting', 'máquina fica travada na página enquanto espera');
    $x = $mk(1, 17, 'Disponível');
    R::ingest($x);
    $x2 = $mv(1, [17], 'tech');
    M::ingest($x2);
    $ok($get($x['uuid'])['state'] === 'invalid' && $gm($x2['uuid'])['state'] === 'invalid', 'máquina esperando não muda nem transfere de novo');
    \Session::$rights = false;
    $ok($fails(fn () => M::decide($m['id'], true)) !== '' && $gm($u['uuid'])['state'] === 'pending', 'sem permissão não aprova transferência');
    \Session::$rights = true;
    $ok($m['person'] === 'MARIA DA SILVA' && !str_contains(json_encode($DB->t), '52998224725') && M::document($m, true) === 'CPF 529.982.247-25' && M::document($m) === 'CPF 529.***.***-**', 'documento guardado cifrado e mostrado com máscara');
    $ok(!preg_match('~529[.]|52998224725~', (string) json_encode($pushed)) && M::document([]) === '', 'documento não volta para o Google');
    $rg = M::cleanDocument('RG', '24.678.131-2');
    $ok($rg === '246781312' && M::formatDocument('RG', $rg) === '24.678.131-2' && M::cleanDocument('RG', '24.678.131-4') === '' && M::cleanDocument('RG', '111111111') === '' && M::cleanDocument('CPF', '11111111111') === '', 'RG e CPF conferidos pelo dígito');
    $ok(M::cleanName("josé d'ávila-souza") === "JOSÉ D'ÁVILA-SOUZA" && M::cleanName('Ana B') === '' && M::cleanName('Ana <b>') === '', 'nome completo conferido');
    $cardFail = true;
    $hist = count($DB->t[$HIST]);
    $ok($fails(fn () => M::decide($m['id'], true)) === 'Tralla fora' && $gm($u['uuid'])['state'] === 'pending' && count($DB->t[$HIST]) === $hist && $state(17) === $before, 'Tralla fora do ar: nada aplicado, continua esperando');
    $cardFail = false;
    $mailFail = true;
    $ok(M::decide($m['id'], true, 'podem trazer') === 'applied' && count($cards) === 1 && str_contains($cards[0][2], 'MARIA DA SILVA') && !str_contains($cards[0][2], '529') && array_column($cards[0][1], 'id') === [17, 16] && $cards[0][0] === 1 && $cards[0][3] === 7, 'aprovar cria um card com todas as máquinas');
    $ok($state(17) === 16 && $DB->t['glpi_assets_assets'][6]['entities_id'] === 1, 'máquina fica Em manutenção e continua na escola');
    $ok($gm($u['uuid'])['report_error'] === 'smtp fora' && $gm($u['uuid'])['state'] === 'applied', 'e-mail que falha não desfaz a aprovação');
    $ok($fails(fn () => M::decide($m['id'], true)) !== '' && count($cards) === 1, 'aprovar duas vezes não cria dois cards');
    $mailFail = false;
    R::sync(true);
    $ok($mails === [], 'reenvio espera 10 minutos');
    $DB->update(M::MOVES, ['report_tried_at' => date('Y-m-d H:i:s', time() - 700)], ['id' => $m['id']]);
    R::sync(true);
    R::sync(true);
    $ok(count($mails) === 1 && $mails[0][0] === ['escola@x.gov.br', 'a@x.gov.br', 'b@x.gov.br'] && count($mails[0][1]['items']) === 2, 'relatório reenviado uma vez, para a escola e os e-mails fixos');
    $ms = array_column($pushed[1]['machines'], null, 'id');
    $ok($ms[17]['move'] === 'ure' && $ms[17]['where'] === 'Na URE' && $ms[17]['status'] === 'Em manutenção', 'página mostra a máquina na URE');
    $x = $mk(1, 17, 'Disponível', ['back' => true]);
    R::ingest($x);
    $ok($get($x['uuid'])['state'] === 'invalid', 'escola não confirma retorno do que está na URE');
    $open = null;
    R::sync(true);
    $ok(M::items($m['id'])[0]['status'] === 'out', 'sem resposta do Tralla a máquina continua travada');
    $open = false;
    R::sync(true);
    $ms = array_column($pushed[1]['machines'], null, 'id');
    $ok($gm($u['uuid'])['state'] === 'done' && !$ms[17]['locked'], 'card concluído destrava a máquina');
    $u = $mv(1, [17], 'ure');
    M::ingest($u);
    $ok(M::decide($gm($u['uuid'])['id'], false, 'não precisa') === 'rejected' && count($cards) === 1 && !isset(M::openItems()[$TYPE . '#17']), 'recusar destrava e não cria card');
    R::sync(true);
    $u = $mv(1, [17], 'ure');
    M::ingest($u);
    $DB->update('glpi_assets_assets', ['states_id' => 9], ['id' => 17]);
    $ok(M::decide($gm($u['uuid'])['id'], true) === 'conflict' && count($cards) === 1, 'máquina mudou antes de aprovar: conflito, sem card');
    R::sync(true);
    $u = $mv(1, [17, 16], 'tech');
    $box['moves'] = [$u];
    R::sync();
    $m = $gm($u['uuid']);
    $ok($m['state'] === 'applied' && $state(17) === 16 && count($cards) === 1 && count($mails) === 1, 'assistência técnica vale na hora, sem card nem e-mail');
    $ms = array_column($pushed[1]['machines'], null, 'id');
    $ok($ms[17]['move'] === 'tech' && $ms[17]['locked'], 'página mostra a máquina na assistência');
    $x = $mk(1, 17, 'Danificado', ['back' => true, 'problems' => [], 'reason' => '']);
    R::ingest($x);
    $ok($get($x['uuid'])['state'] === 'invalid', 'retorno Danificado sem checklist não vale');
    $x = $mk(1, 17, 'Disponível', ['back' => true, 'reason' => '']);
    R::ingest($x);
    $ok($get($x['uuid'])['state'] === 'applied' && $state(17) === 9 && $gm($u['uuid'])['state'] === 'applied', 'retorno confirmado aplica o status do aparelho');
    $x = $mk(1, 17, 'Disponível', ['back' => true, 'reason' => '']);
    R::ingest($x);
    $ok($get($x['uuid'])['state'] === 'invalid', 'retorno repetido não vale');
    R::ingest($mk(1, 16, 'Não localizado', ['back' => true, 'reason' => '']));
    $ok($gm($u['uuid'])['state'] === 'done', 'todos de volta: transferência concluída');
    // URE decide transferência pela página
    $open = true;
    $DB->insert(R::ADMINS, ['users_id' => 7, 'login' => 'leo', 'name' => '', 'salt' => 'x', 'hash' => 'x', 'version' => 'v7']);
    R::sync(true);
    $u = $mv(1, [17], 'ure');
    M::ingest($u);
    R::sync(true);
    $ok($adminData['requests'][0]['uuid'] === $u['uuid'] && $adminData['requests'][0]['move'] === true, 'URE vê a transferência na página');
    \Session::$user = 0;
    $box['decisions'] = [['uuid' => bin2hex(random_bytes(16)), 'request' => $u['uuid'], 'approve' => true, 'note' => '', 'user' => 8, 'version' => 'v8']];
    R::sync();
    $ok($gm($u['uuid'])['state'] === 'pending' && count($cards) === 1, 'usuário sem permissão não aprova transferência pela página');
    $box['decisions'] = [['uuid' => bin2hex(random_bytes(16)), 'request' => $u['uuid'], 'approve' => true, 'note' => '', 'user' => 7, 'version' => 'v7']];
    R::sync();
    $ok($gm($u['uuid'])['state'] === 'applied' && count($cards) === 2 && $cards[1][3] === 7 && count($mails) === 2, 'aprovar pela página cria card e envia relatório');
    \Session::$user = 7;
    R::removeAdmin(7);
    R::sync(true);

    // Desfazer
    $ds = static fn (array $x): array => $x + ['uuid' => bin2hex(random_bytes(16)), 'undo' => true, 'approve' => false, 'note' => '', 'user' => 7, 'version' => 'v7'];
    $DB->update('glpi_assets_assets', ['states_id' => 30], ['id' => 15]);
    R::sync(true);
    $c = $mk(1, 15, 'Danificado', ['problems' => ['Não liga'], 'reason' => '']);
    R::ingest($c);
    $rid = $get($c['uuid'])['id'];
    \Session::$rights = false;
    $ok($fails(fn () => R::undo($rid)) !== '' && $state(15) === 10, 'sem permissão não desfaz');
    \Session::$rights = true;
    $ok(R::undo($rid) === 'undone' && $state(15) === 30 && $get($c['uuid'])['state'] === 'undone', 'desfazer devolve o estado exato de antes');
    $ok($fails(fn () => R::undo($rid)) !== '', 'desfazer duas vezes não faz nada');
    R::sync(true);
    $a1 = $mk(1, 15, 'Danificado', ['problems' => ['Não liga'], 'reason' => '']);
    R::ingest($a1);
    R::sync(true);
    $a2 = $mk(1, 15, 'Disponível', ['reason' => '']);
    R::ingest($a2);
    $ok(str_contains($fails(fn () => R::undo($get($a1['uuid'])['id'])), 'já mudou') && $get($a1['uuid'])['state'] === 'applied', 'não desfaz por cima de mudança mais nova');
    $ok(R::undo($get($a2['uuid'])['id']) === 'undone' && $state(15) === 10 && R::undo($get($a1['uuid'])['id']) === 'undone' && $state(15) === 30, 'desfaz da mais nova para a mais antiga');
    R::sync(true);
    $c = $mk(1, 15, 'Danificado', ['problems' => ['Não liga'], 'reason' => '']);
    R::ingest($c);
    $DB->update('glpi_plugin_assetmgrstatus_histories', ['date_creation' => date('Y-m-d H:i:s', time() - 49 * 3600)], ['items_id' => 15]);
    $ok(str_contains($fails(fn () => R::undo($get($c['uuid'])['id'])), '48 horas') && $state(15) === 10, 'depois de 48 horas não desfaz');
    R::sync(true);
    $u = $mv(1, [15, 16], 'tech');
    M::ingest($u);
    $before15 = 10;
    $ok($state(15) === 16 && M::undo($gm($u['uuid'])['id']) === 'undone' && $state(15) === $before15 && M::openItems() === array_filter(M::openItems(), fn ($o) => $o['moves_id'] !== $gm($u['uuid'])['id']), 'desfazer assistência devolve o status e destrava as máquinas');
    R::sync(true);
    $u = $mv(1, [15, 16], 'tech');
    M::ingest($u);
    R::sync(true);
    $x = $mk(1, 15, 'Disponível', ['back' => true, 'reason' => '']);
    R::ingest($x);
    $x2 = $mk(1, 16, 'Disponível', ['back' => true, 'reason' => '']);
    R::ingest($x2);
    $ok($gm($u['uuid'])['state'] === 'done' && R::undo($get($x['uuid'])['id']) === 'undone' && $gm($u['uuid'])['state'] === 'applied' && isset(M::openItems()[$TYPE . '#15']) && $state(15) === 16, 'desfazer o retorno volta a máquina para a assistência');
    $ok(str_contains($fails(fn () => R::undo($get($x['uuid'])['id'])), 'não pode'), 'retorno desfeito não desfaz de novo');
    $x = $mk(1, 15, 'Disponível', ['back' => true, 'reason' => '']);
    R::sync(true);
    $x['base'] = $base(15);
    R::ingest($x);
    $ok($gm($u['uuid'])['state'] === 'done' && $fails(fn () => M::undo($gm($u['uuid'])['id'])) !== '', 'assistência já concluída não é desfeita');
    R::sync(true);
    $u = $mv(1, [15], 'ure');
    M::ingest($u);
    M::decide($gm($u['uuid'])['id'], false, 'sem querer');
    $ok(M::undo($gm($u['uuid'])['id']) === 'pending' && isset(M::openItems()[$TYPE . '#15']), 'desfazer recusa volta a esperar aprovação');
    $nc = count($cards);
    M::decide($gm($u['uuid'])['id'], true);
    $ok(count($cards) === $nc + 1 && !M::canUndo($gm($u['uuid'])) && $fails(fn () => M::undo($gm($u['uuid'])['id'])) !== '', 'transferência aprovada, com card, não é desfeita');
    $open = false;
    R::sync(true);
    // pela página
    $DB->insert(R::ADMINS, ['users_id' => 7, 'login' => 'leo', 'name' => '', 'salt' => 'x', 'hash' => 'x', 'version' => 'v7']);
    $c = $mk(1, 15, 'Danificado', ['problems' => ['Não liga'], 'reason' => '']);
    R::ingest($c);
    R::sync(true);
    $ok(array_column($adminData['requests'], 'undo', 'uuid')[$c['uuid']] === true, 'página da URE sabe o que pode desfazer');
    \Session::$user = 0;
    $box['decisions'] = [$ds(['request' => $c['uuid'], 'user' => 8, 'version' => 'v8'])];
    R::sync();
    $ok($get($c['uuid'])['state'] === 'applied', 'usuário sem permissão não desfaz pela página');
    $d = $ds(['request' => $c['uuid']]);
    $box['decisions'] = [$d, $d];
    R::sync();
    $ok($get($c['uuid'])['state'] === 'undone' && $get($c['uuid'])['users_id'] === 7 && end($DB->t[$HIST])['users_id'] === 7, 'desfazer pela página vale no nome de quem pediu');
    $c = $mk(1, 15, 'Danificado', ['problems' => ['Não liga'], 'reason' => '', 'base' => array_column($pushed[1]['machines'], 'base', 'id')[15]]);
    R::ingest($c);
    $DB->update('glpi_assets_assets', ['states_id' => 9], ['id' => 15]);
    $box['decisions'] = [$ds(['request' => $c['uuid']])];
    R::sync();
    $ok($get($c['uuid'])['state'] === 'applied' && str_contains($get($c['uuid'])['note'], 'Não desfeito'), 'o motivo de não desfazer aparece no pedido');
    \Session::$user = 7;
    R::removeAdmin(7);
    R::sync(true);

    // Inservível: só a URE
    $was = $state(17);
    $DB->t['glpi_states'][] = ['id' => 31, 'name' => 'Inservível'];
    $DB->update('glpi_assets_assets', ['states_id' => 31], ['id' => 17]);
    R::sync(true);
    $ok(R::machine(17)['status'] === 'Inservível', 'estado Inservível reconhecido');
    $x = $mk(1, 17, 'Disponível');
    R::ingest($x);
    $u = $mv(1, [17], 'ure');
    M::ingest($u);
    $ok($get($x['uuid'])['state'] === 'invalid' && str_contains($get($x['uuid'])['note'], 'só a URE') && $gm($u['uuid'])['state'] === 'invalid' && $state(17) === 31, 'Inservível: escola não muda nem transfere');
    $DB->update('glpi_assets_assets', ['states_id' => 9], ['id' => 17]);
    R::sync(true);
    $u = $mv(1, [17], 'tech');
    M::ingest($u);
    $DB->update('glpi_assets_assets', ['states_id' => 31], ['id' => 17]);
    R::sync(true);
    $x = $mk(1, 17, 'Disponível', ['back' => true, 'reason' => '']);
    R::ingest($x);
    $ok($get($x['uuid'])['state'] === 'applied' && $gm($u['uuid'])['state'] === 'done' && $state(17) === 31, 'voltou da assistência, mas continua Inservível');
    $ok(!R::canUndo($get($x['uuid'])) || $fails(fn () => R::undo($get($x['uuid'])['id'])) !== '' || $state(17) === 31, 'desfazer esse retorno não ressuscita a máquina');
    foreach ($DB->t[M::ITEMS] as $it) { $DB->update(M::ITEMS, ['status' => 'back'], ['id' => $it['id'], 'status' => 'out']); }
    $DB->update('glpi_assets_assets', ['states_id' => 9], ['id' => 17]);
    R::sync(true);

    // Termo e aviso de retirada
    $open = true;
    $u = $mv(1, [17, 16], 'ure');
    M::ingest($u);
    $ref = 'transferencia:' . $gm($u['uuid'])['id'];
    $ok(M::term($ref) === null, 'sem aprovação não há termo');
    M::decide($gm($u['uuid'])['id'], true);
    $ok(!M::checkToken(''), 'sem token ninguém entra');
    $tok = M::token();
    $ok(strlen($tok) === 64 && M::token() === $tok && M::checkToken($tok) && !M::checkToken('x') && !str_contains(json_encode($DB->t), $tok), 'token do termo criado uma vez e guardado cifrado');
    $ok(count(M::term($ref)['machines']) === 2 && M::term($ref)['status'] === 'pending' && in_array($ref, array_column(M::pendingTerms(50, 0), 'id'), true) && !str_contains(json_encode(M::term($ref)), '529'), 'termo com as máquinas, sem o documento');
    $ready = [];
    $isReady = true;
    $mailReady = true;
    M::$cardReady = static function ($t, $i) use (&$isReady) { return $isReady && $i === 17; };
    M::$readyMailer = static function ($to, $move, $items) use (&$ready, &$mailReady) { if (!$mailReady) { throw new \RuntimeException('smtp'); } $ready[] = [$to, array_column($items, 'items_id')]; };
    $mailReady = false;
    R::sync(true);
    $mailReady = true;
    R::sync(true);
    $ok($ready === [], 'aviso que falhou espera 10 minutos');
    $DB->update(M::ITEMS, ['ready_tried_at' => date('Y-m-d H:i:s', time() - 700)], ['items_id' => 17, 'status' => 'out']);
    R::sync(true);
    R::sync(true);
    $ok($ready === [[['escola@x.gov.br'], [17]]], 'Retirada avisa a escola uma vez, só da máquina pronta e só a escola');
    $ok(array_column($pushed[1]['machines'], 'where', 'id')[17] === 'Pronta para retirar na URE', 'página mostra que está pronta');
    $sg = ['id' => $ref, 'signer_name' => 'Maria da Silva', 'signature_sha256' => str_repeat('a', 64)];
    $ok($fails(fn () => M::completeSignature(['id' => 'transferencia:999'] + $sg)) !== '' && $fails(fn () => M::completeSignature(['signature_sha256' => 'x'] + $sg)) !== '' && $fails(fn () => M::completeSignature(['id' => []] + $sg)) !== '', 'assinatura inválida recusada');
    M::completeSignature($sg);
    M::completeSignature($sg);
    $ok($gm($u['uuid'])['signer_name'] === 'Maria da Silva' && M::term($ref)['status'] === 'done' && !in_array($ref, array_column(M::pendingTerms(50, 0), 'id'), true), 'assinatura registrada uma vez e sai da lista');
    $ok($fails(fn () => M::completeSignature(['signature_sha256' => str_repeat('b', 64)] + $sg)) !== '', 'outra assinatura não troca a primeira');
    $open = false;
    R::sync(true);

    // O que a URE faz pela escola, e o painel
    $DB->insert(R::ADMINS, ['users_id' => 7, 'login' => 'leo', 'name' => '', 'salt' => 'x', 'hash' => 'x', 'version' => 'v7']);
    foreach ([['user' => 7, 'version' => 'velha'], ['user' => 8, 'version' => 'v7'], ['user' => '7', 'version' => 'v7']] as $bad) {
        $u = $mv(1, [16], 'tech', $bad);
        M::ingest($u);
        $ok($gm($u['uuid'])['state'] === 'invalid', 'transferência com acesso da URE vencido não entra');
        $ok(!I::ingest($bad + ['uuid' => bin2hex(random_bytes(16)), 'entity' => 1, 'by' => 'Leo', 'via' => 'URE', 'items' => [['id' => 16, 'number' => 77]]]) && I::number($TYPE, 16) === 0, 'identificação com acesso da URE vencido não entra');
    }
    $box['checks'] = [['uuid' => str_repeat('c', 32), 'ids' => [17]]];
    R::sync();
    $box['checks'] = [];
    $ok(!isset($pushed[1]['month']) && !isset($pushed[1]['machines'][0]['checked']), 'inventário do mês não existe mais e a fila antiga não atrapalha');
    $u = $mv(1, [16], 'tech', ['user' => 7, 'version' => 'v7', 'by' => 'Leo', 'via' => 'URE']);
    M::ingest($u);
    $ok($gm($u['uuid'])['state'] === 'applied' && end($DB->t[$HIST])['users_id'] === 7, 'transferência feita pela URE vale no nome da pessoa');
    $hist = json_decode((string) json_encode(array_values((array) $pushed[1]['history'])), true);
    $ok($hist !== [] && max(array_map('count', $hist)) <= 8 && isset($hist[0][0]['to'], $hist[0][0]['text'], $hist[0][0]['by'], $hist[0][0]['at']), 'histórico de cada máquina vai para a página, no máximo 8');
    M::undo($gm($u['uuid'])['id']);
    $was15 = $state(15);
    $DB->t['glpi_states'][] = ['id' => 77, 'name' => 'Inservível'];
    $DB->update('glpi_assets_assets', ['states_id' => 77], ['id' => 15]);
    if (R::machine(15)['status'] === R::LOCKED_STATUS && !R::machine(15)['locked']) {
        foreach ([[], ['unlock' => true], ['user' => 7, 'version' => 'v7'], ['user' => 7, 'version' => 'velha', 'unlock' => true], ['user' => 7, 'version' => 'v7', 'unlock' => 1]] as $bad) {
            $x = $mk(1, 15, 'Disponível', ['base' => R::machine(15)['base'], 'problems' => [], 'reason' => ''] + $bad);
            R::ingest($x);
            $ok($get($x['uuid'])['state'] === 'invalid' && R::machine(15)['status'] === R::LOCKED_STATUS, 'Inservível não sai sem a URE confirmar');
        }
        $x = $mk(1, 15, 'Disponível', ['base' => R::machine(15)['base'], 'problems' => [], 'reason' => '', 'user' => 7, 'version' => 'v7', 'unlock' => true]);
        R::ingest($x);
        $ok($get($x['uuid'])['state'] === 'applied' && R::machine(15)['status'] === 'Disponível', 'URE tira de Inservível confirmando');
    } else {
        $ok(false, 'máquina 15 devia estar Inservível e livre');
    }
    $DB->update('glpi_assets_assets', ['states_id' => $was15], ['id' => 15]);
    $u = $mv(1, [16], 'tech');
    M::ingest($u);
    $DB->update(M::MOVES, ['date_request' => date('Y-m-d H:i:s', time() - 40 * 86400)], ['uuid' => $u['uuid']]);
    $away = C::away();
    $ok(count($away) === 1 && C::days($away[0]['since']) >= 39 && $away[0]['school'] === 'EE Um', 'assistência parada aparece com os dias');
    R::sync(true);
    $ok($adminData['stats']['schools'][0]['id'] === 1, 'painel leva o id da escola');
    $was = $state(17);
    $mi = $mk(1, 17, 'Não localizado', ['problems' => [], 'reason' => '', 'user' => 7, 'version' => 'velha']);
    R::ingest($mi);
    $ok($get($mi['uuid'])['state'] === 'invalid' && $state(17) === $was, 'mudança com acesso da URE vencido não aplica');
    $mi = $mk(1, 17, 'Não localizado', ['problems' => [], 'reason' => '', 'user' => 7, 'version' => 'v7']);
    R::ingest($mi);
    $ok($get($mi['uuid'])['state'] === 'applied' && $get($mi['uuid'])['users_id'] === 7 && $state(17) === 30 && end($DB->t[$HIST])['users_id'] === 7, 'mudança aplica no nome da URE');
    R::undo($get($mi['uuid'])['id']);
    R::sync(true);
    $ok($adminData['stats']['away'] === $away && array_column($adminData['stats']['schools'], 'total', 'name')['EE Um'] > 0 && array_sum(array_column($adminData['stats']['problems'], 'count')) > 0, 'painel da URE recebe os números');
    R::removeAdmin(7);
    R::sync(true);
    $ok($adminData['stats'] === null, 'sem acesso da URE nada do painel vai para o Google');
    M::undo($gm($u['uuid'])['id']);
    R::sync(true);

    // Identificação
    $DB->t['glpi_assets_customfielddefinitions'][] = ['id' => 60, 'system_name' => 'identificacao', 'assets_assetdefinitions_id' => 2, 'type' => 'StringType', 'itemtype' => ''];
    $cf = static function (int $id) use ($DB): array {
        return json_decode($DB->t['glpi_assets_assets'][array_search($id, array_column($DB->t['glpi_assets_assets'], 'id'), true)]['custom_fields'] ?? '[]', true);
    };
    $edit = static function (int $id, $v) use ($DB, $cf): void { $DB->update('glpi_assets_assets', ['custom_fields' => json_encode([60 => $v] + $cf($id))], ['id' => $id]); };
    $num = static fn (int $id): int => I::number($TYPE, $id);
    $id = static fn (int $ent, array $items): array => ['uuid' => bin2hex(random_bytes(16)), 'entity' => $ent, 'by' => 'Ana Souza', 'via' => 'CIE 27054',
        'items' => array_map(fn ($i, $n) => ['id' => $i, 'number' => $n], array_keys($items), $items)];
    $ok(I::parse('007') === 7 && I::parse('') === 0 && I::parse(null) === 0 && I::parse('0') === null && I::parse('1a') === null && I::parse('1234567') === null && I::parse([]) === null, 'número da identificação conferido');
    $b = $id(1, [11 => 5, 13 => 6]);
    $box['idents'] = [$b, $b];
    R::sync();
    $ok($num(11) === 5 && $num(13) === 6 && $cf(11)[60] === '05' && $cf(11)[5] === 'Notebook Multiplica' && $box['idents'] === [], 'identificação gravada no plugin e no campo do ativo, sem perder os outros campos');
    $ok(array_column($pushed[1]['machines'], 'ident', 'id')[11] === 5, 'identificação volta para a página');
    foreach (['repetida' => $id(1, [15 => 5]), 'repetida no pacote' => $id(1, [15 => 9, 16 => 9]), 'outra escola' => $id(1, [15 => 9, 21 => 10]), 'inválida' => $id(1, [15 => 'x']), 'escola sem login' => $id(0, [15 => 9]), 'vazia' => $id(1, [])] as $label => $x) {
        $ok(I::ingest($x) === false && $num(15) === 0, 'identificação não aceita: ' . $label);
    }
    I::ingest($id(1, [11 => 6, 13 => 5]));
    $ok($num(11) === 6 && $num(13) === 5 && $cf(11)[60] === '06', 'inverter números entre duas máquinas');
    $DB->insert(I::TABLE, ['itemtype' => $TYPE, 'items_id' => 21, 'entities_id' => 2, 'number' => 6]);
    $ok($num(21) === 6 && $num(11) === 6, 'escolas diferentes podem ter o mesmo número');
    $edit(21, '6');
    $edit(15, '20');
    R::sync(true);
    $ok($num(15) === 20, 'número digitado no ativo do GLPI vale no plugin e na página');
    $edit(15, '6');
    R::sync(true);
    $ok($num(15) === 20 && $cf(15)[60] === '20', 'número repetido digitado no GLPI é desfeito');
    $edit(15, 'abc');
    R::sync(true);
    $ok($num(15) === 20 && $cf(15)[60] === '20', 'texto digitado no GLPI é desfeito');
    $edit(15, '');
    R::sync(true);
    $ok($num(15) === 0, 'limpar no GLPI libera o número');
    $DB->update('glpi_assets_assets', ['entities_id' => 2], ['id' => 11]);
    R::sync(true);
    $ok($num(11) === 0 && $cf(11)[60] === '', 'máquina que muda para escola onde o número já existe fica sem número');
    $DB->update('glpi_assets_assets', ['entities_id' => 1], ['id' => 11]);
    $DB->update('glpi_assets_assets', ['is_deleted' => 1], ['id' => 13]);
    R::sync(true);
    $ok(!I::taken(1, 5, $TYPE, 99), 'excluir a máquina libera o número');
    $DB->update('glpi_assets_assets', ['is_deleted' => 0], ['id' => 13]);
    R::sync(true);
    $item = new \CommonDBTM();
    $item->fields = ['entities_id' => 1];
    $item->input = ['name' => 'x', 'custom_identificacao' => '5'];
    I::preUpdate($item, $TYPE, 16);
    $ok(!isset($item->input['custom_identificacao']) && $item->input['name'] === 'x' && str_contains(\Session::$message, 'já está'), 'editar o ativo no GLPI não salva número repetido, mas salva o resto');
    $item->input = ['custom_identificacao' => '0005'];
    I::preUpdate($item, $TYPE, 13);
    $ok($item->input['custom_identificacao'] === '05', 'editar mantendo o próprio número funciona');
    $item->input = ['custom_identificacao' => 'PC-1'];
    I::preUpdate($item, $TYPE, 16);
    $ok(!isset($item->input['custom_identificacao']), 'editar no GLPI só aceita número');
    $ok(I::format(0) === '' && I::format(9) === '09' && I::format(10) === '10' && I::format(123) === '123', 'de 1 a 9 completa com zero');
    $edit(16, '3');
    R::sync(true);
    $ok($num(16) === 3 && $cf(16)[60] === '03', 'número digitado no GLPI sem zero é completado');
    $edit(16, '3');
    R::sync(true);
    $ok($cf(16)[60] === '03', 'número antigo sem zero é completado');
    I::ingest($id(1, [13 => '']));
    $ok($num(13) === 0 && $cf(13)[60] === '', 'escola tira a identificação');
    $DB->t['glpi_assets_customfielddefinitions'] = array_slice($DB->t['glpi_assets_customfielddefinitions'], 0, 1);
    R::sync(true);


    // Tralla
    $ok(R::applyFromTralla('Computer', 11, 'manutencao', 'x') === null && R::assetInfo('Computer', 11) === null, 'Tralla: computador nativo fica de fora');
    $hist = count($DB->t[$HIST]);
    $ok(R::applyFromTralla($TYPE, 11, 'manutencao', 'card M1') === true && count($DB->t[$HIST]) === $hist + 1 && $DB->t['glpi_assets_assets'][0]['states_id'] === 16, 'Tralla: Em andamento vira Manutenção');
    $ok(R::applyFromTralla($TYPE, 11, 'manutencao', 'card M1') === true && count($DB->t[$HIST]) === $hist + 1, 'Tralla: repetir não duplica o histórico');
    $ok(R::applyFromTralla($TYPE, 11, 'ativo', 'fim', 30) === true && $DB->t['glpi_assets_assets'][0]['states_id'] === 30, 'Tralla: resultado mantém o estado próprio');
    $ok(R::applyFromTralla($TYPE, 12, 'ativo', 'x') === false, 'Tralla: não passa por cima de transferência');
    R::sync(true);
    $c = $mk(1, 11, 'Danificado');
    $pending($c);
    $info = R::assetInfo($TYPE, 11);
    $ok($info['status'] === 'Ativo' && $info['request']['status'] === 'Danificado' && $info['request']['url'] !== '', 'Tralla: card vê status e pedido da escola');
    \Session::$rights = false;
    $ok(R::assetInfo($TYPE, 11)['request']['url'] === '', 'Tralla: sem permissão não vê o link de aprovar');
    \Session::$rights = true;
    R::applyFromTralla($TYPE, 11, 'manutencao', 'card');
    $ok(R::decide($get($c['uuid'])['id'], true) === 'conflict', 'Tralla mudou antes de aprovar: conflito');

    $c = $mk(2, 21);
    $pending($c);
    $DB->update('glpi_assets_assets', ['entities_id' => 1], ['id' => 21]);
    $ok(R::decide($get($c['uuid'])['id'], true) === 'invalid', 'máquina trocou de escola antes de aprovar: não aplica');
    $login = static fn (): array => $DB->t[R::LOGINS][0];
    $pw = static fn (string $from): array => ['uuid' => bin2hex(random_bytes(16)), 'entity' => 1, 'from' => $from, 'version' => bin2hex(random_bytes(8)),
        'salt' => bin2hex(random_bytes(16)), 'hash' => bin2hex(random_bytes(32)), 'by' => 'Ana Souza', 'via' => 'CIE 27054'];
    $p1 = $pw($login()['version']);
    $p2 = $pw($p1['version']);
    $box['passwords'] = [$p1, $p2];
    R::sync();
    $ok($login()['hash'] === $p2['hash'] && $login()['version'] === $p2['version'] && $box['passwords'] === [] && $pushed[1]['hash'] === $p2['hash'], 'troca de senha da escola chega ao GLPI, em sequência');
    $same = $login();
    $box['passwords'] = [$p1];
    R::sync();
    $ok($login() === $same || $login()['hash'] === $same['hash'], 'troca de senha repetida não volta a senha antiga');
    $box['passwords'] = [$pw('outra-versao')];
    R::sync();
    $ok($login()['hash'] === $same['hash'], 'senha mudada pela URE no meio do caminho vence');
    $box['passwords'] = [['hash' => 'x'] + $pw($same['version']), ['salt' => ['a']] + $pw($same['version'])];
    R::sync();
    $ok($login()['hash'] === $same['hash'], 'troca de senha malformada ignorada');
    R::saveLogin(2, '27066', '', false);
    R::sync(true);
    $ok($pushed[2] === ['id' => 2, 'active' => false], 'login desativado: nada da escola vai para o Google');
    $c = $mk(2, 21);
    R::ingest($c);
    $ok($get($c['uuid'])['state'] === 'invalid', 'pedido de login desativado não é aceito');
    $box['empty'] = true;
    $ok(R::sync()['pushed'] === 2, 'script novo recebe tudo de novo');
    unset($box['empty']);
    $calls = [];
    R::sync();
    $ok($calls === ['pull'], 'minuto sem novidade faz uma chamada só');
    $fail = 'pull';
    $ok(R::cronSyncRemote() === 0 && $DB->t[R::SETTINGS][0]['last_error'] === 'rede caiu', 'cron registra a falha sem quebrar');
    echo "$n testes passaram\n";
}
