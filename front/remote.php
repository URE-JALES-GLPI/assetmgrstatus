<?php

include('../../../inc/includes.php');

use GlpiPlugin\Assetmgrstatus\MaintenanceRecord;
use GlpiPlugin\Assetmgrstatus\RemoteCheck;
use GlpiPlugin\Assetmgrstatus\RemoteMove;
use GlpiPlugin\Assetmgrstatus\RemoteStatus;

Session::checkLoginUser();
if (!RemoteStatus::canManage()) {
    Session::addMessageAfterRedirect('Sem permissão para a página das escolas.', false, ERROR);
    Html::redirect($CFG_GLPI['root_doc'] . '/front/central.php');
    exit;
}

global $CFG_GLPI, $DB;

$base  = $CFG_GLPI['root_doc'] . '/plugins/assetmgrstatus/front/remote.php';
$tabs  = ['requests' => ['Pedidos', 'ti-inbox'], 'check' => ['Inventário do mês', 'ti-checklist'], 'logins' => ['Logins', 'ti-key'], 'config' => ['Configuração', 'ti-settings'], 'log' => ['Log', 'ti-list-details']];
$tab   = isset($tabs[$_GET['tab'] ?? '']) ? $_GET['tab'] : 'requests';
$h     = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$date  = static fn ($value): string => $value ? date('d/m/Y H:i', strtotime((string) $value)) : '—';
$flash = static function (string $text, int $type = INFO) use ($h): void {
    Session::addMessageAfterRedirect($h($text), false, $type);
};
$passwords = []; // Mostradas uma única vez, na resposta do próprio envio.

if (isset($_GET['report'])) {
    $data = RemoteMove::data((int) $_GET['report']);
    if ($data === null || (int) $data['move']['tralla_cards_id'] === 0) {
        Html::redirect($base);
        exit;
    }
    $pdf = RemoteMove::pdf($data, true);
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="transferencia-' . (int) $_GET['report'] . '.pdf"');
    echo $pdf;
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    ams_check_csrf($_POST);
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'decide') {
            $approve = ($_POST['decision'] ?? '') === 'approve';
            $note    = trim((string) ($_POST['note'] ?? ''));
            $ids     = array_slice(array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['ids'] ?? []))))), 0, 200);
            if ($ids === []) {
                throw new RuntimeException('Selecione pelo menos um pedido.');
            }
            if (!$approve && $note === '') {
                throw new RuntimeException('Escreva o motivo da recusa: a escola vai ver.');
            }
            $count = ['applied' => 0, 'rejected' => 0, 'conflict' => 0, 'invalid' => 0];
            foreach ($ids as $id) {
                try {
                    $count[RemoteStatus::decide($id, $approve, $note)]++;
                } catch (Throwable $e) {
                    $flash('Pedido #' . $id . ': ' . $e->getMessage(), WARNING);
                }
            }
            if ($count['applied'] + $count['rejected'] > 0) {
                $flash($approve ? $count['applied'] . ' pedido(s) aprovado(s) e aplicado(s).' : $count['rejected'] . ' pedido(s) recusado(s).');
            }
            if ($count['conflict'] + $count['invalid'] > 0) {
                $flash(($count['conflict'] + $count['invalid']) . ' pedido(s) não aplicado(s): a máquina mudou no GLPI ou está em transferência.', WARNING);
            }
            $tab = 'requests';
        } elseif ($action === 'move') {
            $approve = ($_POST['decision'] ?? '') === 'approve';
            $note    = trim((string) ($_POST['note'] ?? ''));
            if (!$approve && $note === '') {
                throw new RuntimeException('Escreva o motivo da recusa: a escola vai ver.');
            }
            $state = RemoteMove::decide((int) ($_POST['id'] ?? 0), $approve, $note);
            $move  = RemoteMove::get((int) $_POST['id']);
            $flash(['applied' => 'Transferência aprovada: card criado no Tralla.', 'rejected' => 'Transferência recusada.'][$state]
                ?? 'Transferência não aplicada: as máquinas mudaram no GLPI.', $state === 'conflict' ? WARNING : INFO);
            if ($state === 'applied') {
                $flash((string) $move['report_error'] === '' ? 'Relatório enviado para ' . $move['report_to'] . '.'
                    : 'O relatório não foi enviado (' . $move['report_error'] . '). A tarefa automática tenta de novo.', (string) $move['report_error'] === '' ? INFO : WARNING);
            }
        } elseif ($action === 'undo' || $action === 'undo_move') {
            $state = $action === 'undo' ? RemoteStatus::undo((int) ($_POST['id'] ?? 0)) : RemoteMove::undo((int) ($_POST['id'] ?? 0));
            $flash($state === 'pending' ? 'Recusa desfeita: a transferência voltou a esperar aprovação.' : 'Mudança desfeita.');
        } elseif ($action === 'report') {
            $ok   = RemoteMove::sendReport((int) ($_POST['id'] ?? 0));
            $move = RemoteMove::get((int) ($_POST['id'] ?? 0));
            $flash($ok ? 'Relatório enviado para ' . $move['report_to'] . '.' : 'Não enviado: ' . ($move['report_error'] ?? ''), $ok ? INFO : ERROR);
        } elseif ($action === 'report_config') {
            $tab = 'config';
            RemoteStatus::saveReportSettings((string) ($_POST['report_emails'] ?? ''), (int) ($_POST['tralla_board'] ?? 0));
            $flash('Configuração do relatório salva.');
        } elseif ($action === 'sync') {
            $r = RemoteStatus::sync(true);
            $flash($r['received'] . ' pedido(s) recebido(s), ' . $r['pushed'] . ' escola(s) atualizada(s) na página.');
        } elseif ($action === 'test') {
            RemoteStatus::call('ping');
            $flash('Conexão com o Apps Script funcionando.');
            $tab = 'config';
        } elseif ($action === 'config') {
            $tab = 'config';
            RemoteStatus::saveSettings((string) ($_POST['url'] ?? ''), (string) ($_POST['secret'] ?? ''),
                (string) ($_POST['client_id'] ?? ''), (array) ($_POST['map'] ?? []));
            $flash('Configuração salva.');
        } elseif ($action === 'login') {
            $tab      = 'logins';
            $entity   = (int) ($_POST['entities_id'] ?? -1);
            $mode     = isset($_POST['generate']) ? 'new' : (trim((string) ($_POST['password'] ?? '')) !== '' ? 'type' : 'keep');
            $password = $mode === 'new' ? '' : ($mode === 'type' ? trim((string) $_POST['password']) : null);
            $result = RemoteStatus::saveLogin($entity, (string) ($_POST['cie'] ?? ''), (string) ($_POST['emails'] ?? ''), !empty($_POST['is_active']), $password);
            if ($result !== null && $mode === 'new') {
                $passwords[$entity] = $result;
            }
            $flash('Login salvo. A página recebe na próxima sincronização.');
        } elseif ($action === 'password_all') {
            $tab      = 'logins';
            $password = trim((string) ($_POST['password'] ?? ''));
            if ($password !== trim((string) ($_POST['password2'] ?? ''))) {
                throw new RuntimeException('As duas senhas digitadas são diferentes.');
            }
            $flash(RemoteStatus::setPasswordForAll($password) . ' login(s) com a senha nova. Clique em Sincronizar agora para valer já na página.');
        } elseif ($action === 'admin_save') {
            $tab = 'logins';
            if (trim((string) ($_POST['password'] ?? '')) !== trim((string) ($_POST['password2'] ?? ''))) {
                throw new RuntimeException('As duas senhas digitadas são diferentes.');
            }
            $me = new User();
            $me->getFromDB((int) Session::getLoginUserID());
            RemoteStatus::saveOwnAdmin((string) ($me->fields['name'] ?? ''), getUserName((int) Session::getLoginUserID()), (string) $_POST['password']);
            $flash('Acesso de administrador salvo. A página recebe na próxima sincronização.');
        } elseif ($action === 'admin_remove') {
            $tab = 'logins';
            RemoteStatus::removeAdmin((int) ($_POST['users_id'] ?? 0));
            $flash('Acesso de administrador removido.');
        } elseif ($action === 'create_all') {
            $tab = 'logins';
            foreach (RemoteStatus::logins() as $entity => $login) {
                $cie = (string) $login['cie'] !== '' ? (string) $login['cie'] : RemoteStatus::suggestCie((string) $login['entity_name']);
                if ((int) $login['id'] > 0 || $cie === '') {
                    continue;
                }
                try {
                    $passwords[$entity] = RemoteStatus::saveLogin($entity, $cie, '', true, '');
                } catch (Throwable $e) {
                    $flash($e->getMessage(), WARNING);
                }
            }
            $flash(count($passwords) . ' login(s) criado(s).' . ($passwords !== [] ? ' Copie as senhas agora: elas não aparecem de novo.' : ''));
        } elseif ($action === 'import_emails') {
            $tab   = 'logins';
            $count = 0;
            if (!$DB->tableExists('glpi_plugin_tralla_entity_contacts')) {
                throw new RuntimeException('Os contatos do Tralla não estão disponíveis.');
            }
            $emails = [];
            foreach ($DB->request(['FROM' => 'glpi_plugin_tralla_entity_contacts', 'WHERE' => ['type' => 'email']]) as $row) {
                $emails[(int) $row['entities_id']][] = (string) $row['value'];
            }
            foreach (RemoteStatus::logins() as $entity => $login) {
                $old = RemoteStatus::parseEmails((string) $login['emails']);
                $all = array_unique(array_merge($old, array_map('mb_strtolower', $emails[$entity] ?? [])));
                if ((int) $login['id'] > 0 && count($all) > count($old)) {
                    try {
                        RemoteStatus::saveLogin($entity, (string) $login['cie'], implode("\n", $all), (int) $login['is_active'] === 1);
                        $count++;
                    } catch (Throwable $e) {
                        $flash($e->getMessage(), WARNING);
                    }
                }
            }
            $flash($count . ' escola(s) com e-mails trazidos dos contatos do Tralla.');
        } else {
            throw new RuntimeException('Ação desconhecida.');
        }
    } catch (Throwable $e) {
        $flash($e->getMessage(), ERROR);
    }
    if (($_POST['back'] ?? '') === 'log') {
        $tab = 'log';
    }
    if ($passwords === []) {
        Html::redirect($base . '?tab=' . $tab);
        exit;
    }
    header('Cache-Control: no-store');
}

Html::header('Pedidos das escolas', $_SERVER['PHP_SELF'], 'tools', 'assetmgrstatus', 'remote');

$settings = RemoteStatus::settings();
$logins   = RemoteStatus::logins();
$pending  = RemoteStatus::pendingCount();
$form     = static function (string $action, string $class = '', string $extra = '') use ($base, $h): string {
    return '<form method="post" action="' . $h($base) . '" class="' . $class . '" ' . $extra . '><input type="hidden" name="action" value="' . $h($action)
        . '"><input type="hidden" name="_glpi_csrf_token" value="' . $h(ams_csrf_token()) . '">';
};
?>
<style>
.amr{--amr-line:rgba(128,140,155,.28);--amr-muted:#6b778c;max-width:1200px;margin:0 auto;padding:16px}
.amr h2{font-size:1.25rem;margin:0}.amr h3{font-size:1rem;margin:0 0 4px}
.amr-head{display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between;margin-bottom:16px}
.amr-tabs{display:flex;gap:4px;border-bottom:1px solid var(--amr-line);margin-bottom:16px;overflow-x:auto}
.amr-tabs a{padding:8px 16px;color:inherit;text-decoration:none;border-bottom:3px solid transparent;white-space:nowrap}
.amr-tabs a.on{border-color:#0079bf;font-weight:700}
.amr-box{background:var(--tblr-bg-surface,#fff);border:1px solid var(--amr-line);border-radius:10px;padding:16px;margin-bottom:16px}
.amr table{width:100%;border-collapse:collapse}.amr th{text-align:left;font-size:.75rem;color:var(--amr-muted)}
.amr th,.amr td{padding:10px 8px;border-bottom:1px solid var(--amr-line);vertical-align:top}
.amr-scroll{overflow-x:auto}.amr small,.amr-muted{color:var(--amr-muted)}
.amr-pill{display:inline-block;border-radius:99px;padding:2px 10px;font-size:.75rem;font-weight:700;background:rgba(128,140,155,.18)}
.amr-pill.applied{background:#e3f4e5;color:#1b6b34}.amr-pill.rejected,.amr-pill.invalid{background:#fdecea;color:#b3261e}
.amr-pill.pending,.amr-pill.conflict{background:#fff3dc;color:#8a5200}
.amr-bar{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:12px}.amr-bar input[type=text]{flex:1;min-width:220px}
.amr-pass{border-color:#0079bf}.amr-pass code{font-size:1rem;user-select:all}
.amr-login{display:grid;grid-template-columns:minmax(180px,1.4fr) 110px minmax(200px,1.4fr) minmax(170px,1fr) auto;gap:12px;align-items:start;padding:12px 0;border-bottom:1px solid var(--amr-line)}
.amr-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px}
@media(max-width:900px){.amr-login{grid-template-columns:1fr}}
</style>
<div class="amr">
    <div class="amr-head">
        <div>
            <h2><i class="ti ti-school"></i> Pedidos das escolas</h2>
            <small>Última sincronização: <?= $date($settings['date_sync'] ?? null) ?></small>
        </div>
        <div style="display:flex;gap:8px">
            <a class="btn btn-outline-secondary" href="<?= $h($CFG_GLPI['root_doc']) ?>/plugins/assetmgrstatus/front/maintenance.php"><i class="ti ti-arrow-left"></i>&nbsp;Inventário</a>
            <?= $form('sync') ?><button class="btn btn-primary" <?= RemoteStatus::configured() ? '' : 'disabled' ?>><i class="ti ti-refresh"></i>&nbsp;Sincronizar agora</button></form>
        </div>
    </div>
    <?php if (!RemoteStatus::configured()): ?>
        <div class="alert alert-warning">A página ainda não está ligada. Publique o Apps Script (veja <b>appscript/README.md</b> do plugin) e preencha a aba Configuração.</div>
    <?php elseif ((string) ($settings['last_error'] ?? '') !== ''): ?>
        <div class="alert alert-danger">Última sincronização falhou: <?= $h($settings['last_error']) ?></div>
    <?php endif; ?>
    <nav class="amr-tabs">
        <?php foreach ($tabs as $key => [$label, $icon]): ?>
            <a href="<?= $h($base) ?>?tab=<?= $key ?>" class="<?= $tab === $key ? 'on' : '' ?>"><i class="ti <?= $icon ?>"></i> <?= $label ?><?= $key === 'requests' && $pending ? ' (' . $pending . ')' : '' ?></a>
        <?php endforeach; ?>
    </nav>

<?php if ($tab === 'requests'):
    $map  = RemoteStatus::statusMap();
    $rows = iterator_to_array($DB->request(['FROM' => RemoteStatus::REQUESTS, 'WHERE' => ['state' => 'pending'], 'ORDER' => ['id ASC'], 'LIMIT' => 300]), false);
    $old  = iterator_to_array($DB->request(['FROM' => RemoteStatus::REQUESTS, 'WHERE' => ['NOT' => ['state' => 'pending']], 'ORDER' => ['id DESC'], 'LIMIT' => 100]), false);
    $asset = static function (array $r) use ($h, $CFG_GLPI): string {
        $name = $h($r['item_name'] !== '' ? $r['item_name'] : 'Máquina #' . $r['items_id']);
        return $r['itemtype'] === '' ? $name : '<a target="_blank" href="' . $h($CFG_GLPI['root_doc'] . '/front/asset/asset.form.php?class='
            . preg_replace('/Asset$/', '', basename(str_replace('\\', '/', (string) $r['itemtype'])))
            . '&id=' . (int) $r['items_id']) . '">' . $name . '</a>';
    };
    $moves = iterator_to_array($DB->request(['FROM' => RemoteMove::MOVES, 'WHERE' => ['state' => 'pending'], 'ORDER' => ['id ASC']]), false);
    $done  = iterator_to_array($DB->request(['FROM' => RemoteMove::MOVES, 'WHERE' => ['NOT' => ['state' => 'pending']], 'ORDER' => ['id DESC'], 'LIMIT' => 50]), false);
    ?>
    <?php $late = array_values(array_filter(RemoteCheck::away(), static fn (array $a): bool => RemoteCheck::days($a['since']) > RemoteCheck::LATE_DAYS));
    if ($late !== []): ?>
    <div class="alert alert-warning">
        <b><?= count($late) ?> máquina(s) há mais de <?= RemoteCheck::LATE_DAYS ?> dias na assistência técnica</b>
        <ul style="margin:6px 0 0"><?php foreach (array_slice($late, 0, 30) as $a): ?><li><?= $h($a['school']) ?>: <?= $h($a['name']) ?> · desde <?= date('d/m/Y', strtotime($a['since'])) ?> (<?= RemoteCheck::days($a['since']) ?> dias, transferência #<?= $a['move'] ?>)</li><?php endforeach; ?></ul>
    </div>
    <?php endif; ?>
    <div class="amr-box">
        <h3>Transferências para a URE aguardando aprovação</h3>
        <?php if ($moves === []): ?><p class="amr-muted" style="margin:8px 0 0">Nenhuma transferência esperando.</p><?php endif; ?>
        <?php foreach ($moves as $m): $items = RemoteMove::items((int) $m['id']); ?>
        <?= $form('move', '', 'style="border-top:1px solid var(--amr-line);padding:12px 0"') ?><input type="hidden" name="id" value="<?= (int) $m['id'] ?>">
            <b>#<?= (int) $m['id'] ?> · <?= $h($logins[(int) $m['entities_id']]['entity_name'] ?? '') ?></b> · <?= count($items) ?> equipamento(s)<br>
            <small><?= $h($m['requester']) ?> · <?= $h($m['via']) ?> · <?= $date($m['date_request']) ?></small>
            <ul style="margin:6px 0"><?php foreach ($items as $i): ?><li><?= $h($i['item_name']) ?> <small><?= $h(trim($i['category'] . ' · ' . $i['serial'], ' ·')) ?></small></li><?php endforeach; ?></ul>
            <?php if ((string) $m['person'] !== ''): ?><div><b>Responsável pela entrega:</b> <?= $h($m['person']) ?> · <?= $h(RemoteMove::document($m, true)) ?></div><?php endif; ?>
            <?php if ((string) $m['reason'] !== ''): ?><div><b>Problemas:</b> <?= $h($m['reason']) ?></div><?php endif; ?>
            <?php if ((string) $m['note'] !== ''): ?><small><?= $h($m['note']) ?></small><?php endif; ?>
            <div class="amr-bar"><input type="text" class="form-control" name="note" maxlength="300" placeholder="Observação (obrigatória ao recusar)" aria-label="Observação para a escola">
                <button class="btn btn-success" name="decision" value="approve"><i class="ti ti-check"></i>&nbsp;Aprovar e criar card</button>
                <button class="btn btn-outline-danger" name="decision" value="reject"><i class="ti ti-x"></i>&nbsp;Recusar</button></div>
        </form>
        <?php endforeach; ?>
    </div>
    <div class="amr-box">
        <h3>Últimas transferências</h3>
        <?php if ($done === []): ?><p class="amr-muted" style="margin:8px 0 0">Nada por aqui ainda.</p><?php else: ?>
        <div class="amr-scroll"><table>
            <tr><th>Nº</th><th>Escola</th><th>Destino</th><th>Equipamentos</th><th>Quem pediu</th><th>Situação</th><th>Relatório</th></tr>
            <?php foreach ($done as $m): ?>
            <tr><td>#<?= (int) $m['id'] ?><br><small><?= $date($m['date_request']) ?></small></td><td><?= $h($logins[(int) $m['entities_id']]['entity_name'] ?? '') ?></td>
                <td><?= $h(RemoteMove::KINDS[$m['kind']] ?? '') ?></td>
                <td><?php foreach (RemoteMove::items((int) $m['id']) as $i): ?><div><?= $h($i['item_name']) ?> <small><?= $h(['waiting' => 'aguardando', 'out' => 'fora', 'back' => 'voltou' . ($i['status_back'] !== '' ? ': ' . $i['status_back'] : ''), 'dropped' => 'não foi'][$i['status']] ?? '') ?></small></div><?php endforeach; ?></td>
                <td><?= $h($m['requester']) ?><?php if ((string) $m['person'] !== ''): ?><br><small>Responsável: <?= $h($m['person']) ?> · <?= $h(RemoteMove::document($m)) ?></small><?php endif; ?></td>
                <td><span class="amr-pill <?= $h($m['state']) ?>"><?= $h(RemoteStatus::STATES[$m['state']] ?? $m['state']) ?></span><?php if ((string) $m['note'] !== ''): ?><br><small><?= $h($m['note']) ?></small><?php endif; ?>
                    <?php if (RemoteMove::canUndo($m)): ?><?= $form('undo_move', '', 'onsubmit="return confirm(\'Desfazer esta transferência?\')"') ?><input type="hidden" name="id" value="<?= (int) $m['id'] ?>"><button class="btn btn-sm btn-outline-secondary"><i class="ti ti-arrow-back-up"></i>&nbsp;Desfazer</button></form><?php endif; ?></td>
                <td><?php if (!empty($m['signed_at'])): ?><div><small>Termo assinado por <?= $h($m['signer_name']) ?>, <?= $date($m['signed_at']) ?></small></div><?php endif; ?><?php if ((int) $m['tralla_cards_id'] > 0): ?><a href="<?= $h($base) ?>?report=<?= (int) $m['id'] ?>" target="_blank">Ver PDF</a><br>
                    <small><?= $m['report_sent_at'] ? 'Enviado para ' . $h($m['report_to']) : 'Não enviado: ' . $h($m['report_error']) ?></small>
                    <button type="submit" class="btn btn-sm btn-link" form="amr-report-<?= (int) $m['id'] ?>">Enviar de novo</button><?php else: ?>—<?php endif; ?></td></tr>
            <?php endforeach; ?>
        </table></div>
        <?php foreach ($done as $m): if ((int) $m['tralla_cards_id'] > 0): ?><?= $form('report', '', 'id="amr-report-' . (int) $m['id'] . '"') ?><input type="hidden" name="id" value="<?= (int) $m['id'] ?>"></form><?php endif; endforeach; ?>
        <?php endif; ?>
    </div>
    <?php if ($rows !== []): ?>
    <?= $form('decide') ?>
    <div class="amr-box">
        <h3>Pedidos de status antigos, aguardando aprovação</h3>
        <?php if ($rows === []): ?><p class="amr-muted" style="margin:8px 0 0">Nenhum pedido esperando.</p><?php else: ?>
        <div class="amr-scroll"><table>
            <tr><th><input type="checkbox" aria-label="Selecionar todos" onclick="document.querySelectorAll('.amr-id').forEach(c=>c.checked=this.checked)"></th><th>Máquina</th><th>Escola</th><th>Mudança</th><th>Motivo</th><th>Quem pediu</th></tr>
            <?php foreach ($rows as $r): ?>
            <tr>
                <td><input type="checkbox" class="amr-id" name="ids[]" value="<?= (int) $r['id'] ?>" aria-label="Selecionar pedido <?= (int) $r['id'] ?>"></td>
                <td><?= $asset($r) ?><br><small>Pedido #<?= (int) $r['id'] ?></small></td>
                <td><?= $h($logins[(int) $r['entities_id']]['entity_name'] ?? '') ?></td>
                <td><?= $h($r['status_from']) ?> → <b><?= $h($r['status_to']) ?></b><br><small>No plugin: <?= $h(MaintenanceRecord::getStatusLabel($map[$r['status_to']] ?? '')) ?></small></td>
                <td style="white-space:pre-line"><?= $h($r['reason']) ?></td>
                <td><?= $h($r['requester']) ?><br><small><?= $h($r['via']) ?> · <?= $date($r['date_request']) ?></small></td>
            </tr>
            <?php endforeach; ?>
        </table></div>
        <div class="amr-bar">
            <input type="text" class="form-control" name="note" maxlength="300" placeholder="Observação para a escola (obrigatória ao recusar)" aria-label="Observação para a escola">
            <button class="btn btn-success" name="decision" value="approve"><i class="ti ti-check"></i>&nbsp;Aprovar selecionados</button>
            <button class="btn btn-outline-danger" name="decision" value="reject"><i class="ti ti-x"></i>&nbsp;Recusar selecionados</button>
        </div>
        <?php endif; ?>
    </div>
    </form>
    <?php endif; ?>
    <div class="amr-box">
        <h3>Últimas mudanças de status</h3>
        <?php if ($old === []): ?><p class="amr-muted" style="margin:8px 0 0">Nada por aqui ainda.</p><?php else: ?>
        <div class="amr-scroll"><table>
            <tr><th>Pedido</th><th>Máquina</th><th>Escola</th><th>Mudança</th><th>Quem pediu</th><th>Resultado</th></tr>
            <?php foreach ($old as $r): ?>
            <tr>
                <td>#<?= (int) $r['id'] ?><br><small><?= $date($r['date_request']) ?></small></td><td><?= $asset($r) ?></td>
                <td><?= $h($logins[(int) $r['entities_id']]['entity_name'] ?? '') ?></td>
                <td><?= $h($r['status_from']) ?> → <?= $h($r['status_to']) ?></td>
                <td><?= $h($r['requester']) ?><br><small><?= $h($r['via']) ?></small></td>
                <td><span class="amr-pill <?= $h($r['state']) ?>"><?= $h(RemoteStatus::STATES[$r['state']] ?? $r['state']) ?></span>
                    <?php if ($r['users_id']): ?><br><small><?= $h(getUserName((int) $r['users_id'])) ?> · <?= $date($r['date_decision']) ?></small><?php endif; ?>
                    <?php if ($r['note'] !== ''): ?><br><small><?= $h($r['note']) ?></small><?php endif; ?>
                    <?php if (RemoteStatus::canUndo($r)): ?><?= $form('undo', '', 'onsubmit="return confirm(\'Desfazer esta mudança?\')"') ?><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><button class="btn btn-sm btn-outline-secondary"><i class="ti ti-arrow-back-up"></i>&nbsp;Desfazer</button></form><?php endif; ?></td>
            </tr>
            <?php endforeach; ?>
        </table></div>
        <?php endif; ?>
    </div>

<?php elseif ($tab === 'check'):
    $month  = RemoteCheck::validMonth($_GET['month'] ?? null) ? $_GET['month'] : RemoteCheck::month();
    $sum    = RemoteCheck::summary(RemoteStatus::machines([]), $month);
    $expect = array_sum(array_column($sum, 'expected'));
    $check  = array_sum(array_column($sum, 'checked'));
    $open   = (int) ($_GET['school'] ?? -1);
    ?>
    <div class="amr-box">
        <form method="get" action="<?= $h($base) ?>" class="amr-bar" style="margin:0 0 12px"><input type="hidden" name="tab" value="check">
            <select class="form-select" style="max-width:240px" name="month" aria-label="Mês" onchange="this.form.submit()">
                <?php for ($i = 0; $i < 12; $i++): $opt = date('Y-m', strtotime("first day of -$i month")); ?><option value="<?= $opt ?>" <?= $opt === $month ? 'selected' : '' ?>><?= $h(RemoteCheck::monthName($opt)) ?></option><?php endfor; ?>
            </select>
            <b><?= $check ?> de <?= $expect ?> confirmadas (<?= $expect ? floor($check * 100 / $expect) : 0 ?>%)</b></form>
        <p class="amr-muted">A confirmação é feita na página, em <b>Sou da URE</b> &gt; Inventário do mês. Máquina na URE, na assistência ou não localizada não entra na conta. Nos meses anteriores, a comparação é com as máquinas de hoje.</p>
        <div class="amr-scroll"><table>
            <tr><th>Escola</th><th>Confirmadas</th><th style="width:40%">Andamento</th><th></th></tr>
            <?php foreach ($sum as $entity => $s): $pct = $s['expected'] ? (int) floor($s['checked'] * 100 / $s['expected']) : 0; ?>
            <tr><td><?= $h($s['name']) ?></td><td><?= $s['checked'] ?> de <?= $s['expected'] ?></td>
                <td><div style="background:rgba(128,140,155,.2);border-radius:99px;height:10px;margin-top:6px"><div style="width:<?= $pct ?>%;height:10px;border-radius:99px;background:<?= $pct >= 100 ? '#2e7d32' : '#0079bf' ?>"></div></div><small><?= $pct ?>%</small></td>
                <td><?php if ($s['missing'] !== []): ?><a href="<?= $h($base) ?>?tab=check&month=<?= $month ?>&school=<?= (int) $entity ?>#escola">Ver as <?= count($s['missing']) ?> que faltam</a><?php endif; ?></td></tr>
            <?php endforeach; ?>
        </table></div>
    </div>
    <?php if (isset($sum[$open])): ?>
    <div class="amr-box" id="escola">
        <h3>Não confirmadas: <?= $h($sum[$open]['name']) ?></h3>
        <div class="amr-scroll"><table><tr><th>Identif.</th><th>Máquina</th><th>Nº de série</th><th>Status</th></tr>
            <?php foreach ($sum[$open]['missing'] as $m): ?><tr><td><?= $h(\GlpiPlugin\Assetmgrstatus\RemoteIdent::format((int) $m['ident']) ?: '—') ?></td><td><?= $h($m['name']) ?><br><small><?= $h($m['type'] . ' · ' . $m['maker']) ?></small></td><td><?= $h($m['serial']) ?></td><td><?= $h($m['status']) ?></td></tr><?php endforeach; ?>
        </table></div>
    </div>
    <?php endif; ?>

<?php elseif ($tab === 'logins'): ?>
    <?php if ($passwords !== []): ?>
    <div class="amr-box amr-pass">
        <h3>Senhas novas: copie agora</h3>
        <p class="amr-muted">Elas não ficam guardadas em lugar nenhum e não aparecem de novo. Se perder, gere outra.</p>
        <div class="amr-scroll"><table>
            <tr><th>Escola</th><th>CIE</th><th>Senha</th></tr>
            <?php foreach ($passwords as $entity => $password): ?>
            <tr><td><?= $h($logins[$entity]['entity_name']) ?></td><td><?= $h($logins[$entity]['cie']) ?></td><td><code><?= $h($password) ?></code></td></tr>
            <?php endforeach; ?>
        </table></div>
    </div>
    <?php endif; ?>
    <div class="amr-box">
        <h3>Aprovar pela página (acesso da URE)</h3>
        <p class="amr-muted">Crie a sua senha de administrador para ver e aprovar pedidos de todas as escolas no link da página, em "Sou da URE". O login é o seu usuário do GLPI. Use uma senha só para isso: a página fica na internet.</p>
        <?= $form('admin_save', 'amr-bar') ?>
            <input class="form-control" style="max-width:260px" type="password" name="password" minlength="12" maxlength="100" required autocomplete="new-password" placeholder="Senha (mínimo 12)" aria-label="Senha de administrador">
            <input class="form-control" style="max-width:260px" type="password" name="password2" minlength="12" maxlength="100" required autocomplete="new-password" placeholder="Repita a senha" aria-label="Repita a senha de administrador">
            <button class="btn btn-outline-primary"><i class="ti ti-user-shield"></i>&nbsp;<?= RemoteStatus::admin((int) Session::getLoginUserID()) ? 'Trocar minha senha' : 'Criar meu acesso' ?></button>
        </form>
        <?php foreach ($DB->request(['FROM' => RemoteStatus::ADMINS, 'ORDER' => ['login ASC']]) as $a): ?>
        <?= $form('admin_remove', 'amr-bar') ?><input type="hidden" name="users_id" value="<?= (int) $a['users_id'] ?>">
            <span><b><?= $h($a['login']) ?></b> · <?= $h($a['name']) ?><?= RemoteStatus::userCanManage((int) $a['users_id']) ? '' : ' · sem permissão, não entra' ?></span>
            <button class="btn btn-sm btn-outline-danger">Remover acesso</button></form>
        <?php endforeach; ?>
    </div>
    <div class="amr-box">
        <h3>Login de cada escola</h3>
        <p class="amr-muted">A escola entra com CIE e senha ou com uma conta Google cujo e-mail esteja na lista dela. Mudar senha, CIE ou e-mails derruba quem estiver conectado.</p>
        <div class="amr-bar">
            <?= $form('create_all', '', 'onsubmit="return confirm(\'Criar login e senha para todas as escolas que ainda não têm?\')"') ?><button class="btn btn-primary"><i class="ti ti-wand"></i>&nbsp;Criar os logins que faltam</button></form>
            <?= $form('import_emails') ?><button class="btn btn-outline-secondary"><i class="ti ti-download"></i>&nbsp;Trazer e-mails do Tralla</button></form>
        </div>
        <?= $form('password_all', 'amr-bar', 'onsubmit="return confirm(\'Trocar a senha de TODAS as escolas que já têm login?\')"') ?>
            <b>Mesma senha para todas</b>
            <input class="form-control" style="max-width:240px" type="password" name="password" minlength="8" maxlength="100" required autocomplete="new-password" placeholder="Senha" aria-label="Senha para todas">
            <input class="form-control" style="max-width:240px" type="password" name="password2" minlength="8" maxlength="100" required autocomplete="new-password" placeholder="Repita a senha" aria-label="Repita a senha">
            <button class="btn btn-outline-primary"><i class="ti ti-key"></i>&nbsp;Aplicar em todos os logins</button>
        </form>
        <?php foreach ($logins as $entity => $login):
            $cie = (string) $login['cie'] !== '' ? (string) $login['cie'] : RemoteStatus::suggestCie((string) $login['entity_name']); ?>
        <?= $form('login', 'amr-login') ?>
            <input type="hidden" name="entities_id" value="<?= (int) $entity ?>">
            <div><b><?= $h($login['entity_name']) ?></b><br>
                <small><?= (int) $login['id'] === 0 ? 'Sem login' : ($login['hash'] !== '' ? 'Com senha' : 'Só conta Google') . ' · página: ' . $date($login['date_push']) ?></small><br>
                <label><input type="checkbox" name="is_active" value="1" <?= (int) $login['id'] === 0 || (int) $login['is_active'] === 1 ? 'checked' : '' ?>> Ativo</label></div>
            <input class="form-control" name="cie" value="<?= $h($cie) ?>" placeholder="CIE" inputmode="numeric" aria-label="CIE">
            <textarea class="form-control" name="emails" rows="2" placeholder="E-mails Google, um por linha" aria-label="E-mails Google"><?= $h($login['emails']) ?></textarea>
            <input class="form-control" type="password" name="password" minlength="8" maxlength="100" autocomplete="new-password" placeholder="Nova senha (vazio mantém)" aria-label="Nova senha">
            <div style="display:flex;gap:6px"><button class="btn btn-outline-primary">Salvar</button>
                <button class="btn btn-outline-secondary" name="generate" value="1" title="Gerar uma senha nova e mostrar uma vez"><i class="ti ti-wand"></i>&nbsp;Gerar</button></div>
        </form>
        <?php endforeach; ?>
    </div>

<?php elseif ($tab === 'config'): ?>
    <div class="amr-box">
        <?= $form('config') ?>
        <h3>Apps Script</h3>
        <p class="amr-muted">O passo a passo está em <b>appscript/README.md</b>. O GLPI é quem chama o Google: nada precisa ser aberto na rede.</p>
        <label class="form-label" for="amr-url">URL do App da Web</label>
        <input class="form-control mb-3" id="amr-url" name="url" value="<?= $h($settings['url'] ?? '') ?>" placeholder="https://script.google.com/macros/s/.../exec">
        <label class="form-label" for="amr-secret">Segredo (mostrado pela função configurar)</label>
        <input class="form-control mb-3" id="amr-secret" type="password" name="secret" autocomplete="new-password" placeholder="<?= !empty($settings['secret_encrypted']) ? 'Salvo. Deixe em branco para manter.' : 'Cole o segredo' ?>">
        <label class="form-label" for="amr-client">ID do cliente Google (opcional, liga o botão "Entrar com Google")</label>
        <input class="form-control mb-3" id="amr-client" name="client_id" value="<?= $h($settings['client_id'] ?? '') ?>" placeholder="000000-xxxx.apps.googleusercontent.com">
        <h3>Status da planilha → status no plugin</h3>
        <p class="amr-muted">A escola escolhe um dos status da planilha oficial. Ao aprovar, o plugin grava o correspondente, e o histórico guarda o nome escolhido pela escola.</p>
        <div class="amr-grid mb-3">
            <?php foreach (RemoteStatus::statusMap() as $sheet => $to): ?>
            <label><?= $h($sheet) ?><select class="form-select" name="map[<?= $h($sheet) ?>]">
                <?php foreach (MaintenanceRecord::getStatusOptions() as $key => $label): ?><option value="<?= $h($key) ?>" <?= $key === $to ? 'selected' : '' ?>><?= $h($label) ?></option><?php endforeach; ?>
            </select></label>
            <?php endforeach; ?>
        </div>
        <button class="btn btn-primary"><i class="ti ti-device-floppy"></i>&nbsp;Salvar</button>
        </form>
        <div class="amr-bar"><?= $form('test') ?><button class="btn btn-outline-secondary"><i class="ti ti-plug"></i>&nbsp;Testar conexão</button></form></div>
    </div>

    <div class="amr-box">
        <?= $form('report_config') ?>
        <h3>Transferência para a URE</h3>
        <p class="amr-muted">Ao aprovar, cria um card no Tralla e envia o relatório em PDF para os contatos da escola (Contatos do Tralla) e para os e-mails abaixo.</p>
        <label class="form-label" for="amr-report">E-mails que recebem todo relatório, um por linha</label>
        <textarea class="form-control mb-3" id="amr-report" name="report_emails" rows="3"><?= $h($settings['report_emails'] ?? '') ?></textarea>
        <label class="form-label" for="amr-board">Quadro do Tralla</label>
        <select class="form-select mb-3" id="amr-board" name="tralla_board">
            <?php foreach ($DB->tableExists('glpi_plugin_tralla_boards') ? $DB->request(['FROM' => 'glpi_plugin_tralla_boards', 'WHERE' => ['type' => 'maintenance']]) : [] as $b): ?>
            <option value="<?= (int) $b['id'] ?>" <?= (int) $b['id'] === (int) ($settings['tralla_board'] ?? 1) ? 'selected' : '' ?>><?= $h($b['name']) ?></option>
            <?php endforeach; ?>
        </select>
        <button class="btn btn-primary"><i class="ti ti-device-floppy"></i>&nbsp;Salvar</button>
        </form>
    </div>
    <div class="amr-box">
        <h3>Termo de entrega no Assignat-ure</h3>
        <p class="amr-muted">Em Assignat-ure &gt; Administração, adicione uma fonte com identificador <b>transferencia</b>, integração <b>Genérica</b> e estes dados. Depois libere os usuários e os técnicos para essa fonte.</p>
        <label class="form-label" for="amr-aurl">URL do endpoint</label>
        <input class="form-control mb-3" id="amr-aurl" readonly onclick="this.select()" value="<?= $h((empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off' ? 'http://' : 'https://') . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $CFG_GLPI['root_doc'] . '/plugins/assetmgrstatus/front/assignature.php') ?>">
        <label class="form-label" for="amr-atok">Token</label>
        <div style="display:flex;gap:8px"><input class="form-control" id="amr-atok" type="password" readonly autocomplete="off" value="<?= $h(RemoteMove::token()) ?>">
            <button type="button" class="btn btn-outline-secondary" onclick="var i=document.getElementById('amr-atok');i.type=i.type==='password'?'text':'password';i.select()">Mostrar</button></div>
    </div>

<?php else: ?>
    <?php
    // O Log junta os eventos com as mudanças de status e transferências, que têm o Desfazer.
    $entries = [];
    foreach ($DB->request(['FROM' => RemoteStatus::LOGS, 'ORDER' => ['id DESC'], 'LIMIT' => 200]) as $r) {
        $entries[] = ['at' => (string) $r['date_creation'], 'user' => (int) $r['users_id'], 'text' => (string) $r['message'], 'state' => '', 'note' => '', 'undo' => '', 'id' => 0,
            'type' => ['page' => 'Página', 'login' => 'Login', 'config' => 'Configuração', 'sync' => 'Sincronização', 'error' => 'Erro'][$r['type']] ?? (string) $r['type']];
    }
    foreach ($DB->request(['FROM' => RemoteStatus::REQUESTS, 'ORDER' => ['id DESC'], 'LIMIT' => 200]) as $r) {
        $entries[] = ['at' => (string) $r['date_creation'], 'user' => (int) $r['users_id'], 'type' => 'Status', 'state' => (string) $r['state'], 'note' => (string) $r['note'],
            'text' => ($logins[(int) $r['entities_id']]['entity_name'] ?? '') . ': ' . ($r['item_name'] !== '' ? $r['item_name'] : 'máquina #' . $r['items_id'])
                . ', ' . $r['status_from'] . ' → ' . $r['status_to'] . ' (pedido #' . $r['id'] . ', ' . $r['via'] . ')',
            'undo' => RemoteStatus::canUndo($r) ? 'undo' : '', 'id' => (int) $r['id']];
    }
    foreach ($DB->request(['FROM' => RemoteMove::MOVES, 'ORDER' => ['id DESC'], 'LIMIT' => 100]) as $m) {
        $items = array_column(RemoteMove::items((int) $m['id']), 'item_name');
        $entries[] = ['at' => (string) $m['date_creation'], 'user' => (int) $m['users_id'], 'type' => 'Transferência', 'state' => (string) $m['state'], 'note' => (string) $m['note'],
            'text' => ($logins[(int) $m['entities_id']]['entity_name'] ?? '') . ': ' . count($items) . ' para ' . (RemoteMove::KINDS[$m['kind']] ?? '?')
                . ' (transferência #' . $m['id'] . ($m['person'] !== '' ? ', responsável ' . $m['person'] : '') . '): ' . implode(', ', array_slice($items, 0, 5)) . (count($items) > 5 ? '…' : ''),
            'undo' => RemoteMove::canUndo($m) ? 'undo_move' : '', 'id' => (int) $m['id']];
    }
    usort($entries, static fn (array $a, array $b): int => strcmp($b['at'], $a['at']));
    ?>
    <div class="amr-box amr-scroll"><table>
        <tr><th>Quando</th><th>Tipo</th><th>O que aconteceu</th><th>Usuário</th><th></th></tr>
        <?php foreach (array_slice($entries, 0, 200) as $e): ?>
        <tr><td style="white-space:nowrap"><?= $date($e['at']) ?></td><td><?= $h($e['type']) ?></td>
            <td><?= $h($e['text']) ?><?php if ($e['state'] !== ''): ?> <span class="amr-pill <?= $h($e['state']) ?>"><?= $h(RemoteStatus::STATES[$e['state']] ?? $e['state']) ?></span><?php endif; ?>
                <?php if ($e['note'] !== ''): ?><br><small><?= $h($e['note']) ?></small><?php endif; ?></td>
            <td><?= $e['user'] ? $h(getUserName($e['user'])) : '—' ?></td>
            <td><?php if ($e['undo'] !== ''): ?><?= $form($e['undo'], '', 'onsubmit="return confirm(\'Desfazer esta mudança?\')"') ?><input type="hidden" name="id" value="<?= $e['id'] ?>"><input type="hidden" name="back" value="log">
                <button class="btn btn-sm btn-outline-secondary" style="white-space:nowrap"><i class="ti ti-arrow-back-up"></i>&nbsp;Desfazer</button></form><?php endif; ?></td></tr>
        <?php endforeach; ?>
    </table></div>
<?php endif; ?>
</div>
<?php
Html::footer();
