<?php

/**
 * Ligação da Página das escolas com a Central de Avisos (plugin notificagl).
 * Se a central não estiver instalada e ativa, tudo aqui libera o envio e o plugin segue como sempre.
 */

/** Avisos que a Página das escolas manda, para a central listar. Os dois tentam de novo sozinhos: fora do horário, esperam. */
function assetmgrstatus_notificagl_avisos(): array
{
    return [
        ['aviso' => 'pronto', 'nome' => 'Máquina pronta para retirar',
            'descricao' => 'Avisa a escola que a máquina da transferência ficou pronta (card na Retirada do Tralla).',
            'quando' => 'Tarefa automática, uma vez por máquina; se falhar, tenta de novo a cada 10 minutos',
            'para' => 'E-mails da escola nos contatos do Tralla', 'canais' => ['email']],
        ['aviso' => 'relatorio', 'nome' => 'Relatório de transferência',
            'descricao' => 'PDF da transferência aprovada, com as máquinas.',
            'quando' => 'Ao aprovar a transferência; se falhar, tenta de novo por até 7 dias',
            'para' => 'Contatos da escola e e-mails do relatório', 'canais' => ['email']],
    ];
}

function assetmgrstatus_notificagl_ativa(): bool
{
    static $ativa = null;
    if ($ativa === null) {
        $ativa = class_exists('Plugin') && Plugin::isPluginActive('notificagl')
            && class_exists(\GlpiPlugin\Notificagl\Central::class);
    }
    return $ativa;
}

/** '' = pode mandar agora; senão, o motivo. $manual: pedido na mão passa pela pausa e pelo horário. */
function assetmgrstatus_aviso_situacao(string $aviso, bool $manual = false): string
{
    if (!assetmgrstatus_notificagl_ativa()) {
        return '';
    }
    try {
        return \GlpiPlugin\Notificagl\Central::situacao('assetmgrstatus', $aviso, 'email', $manual);
    } catch (Throwable $e) {
        return '';
    }
}

/** $status: enviado | falhou | bloqueado. */
function assetmgrstatus_aviso_log(string $aviso, array $destinos, string $resumo, string $status, string $detalhe = ''): void
{
    if (assetmgrstatus_notificagl_ativa()) {
        \GlpiPlugin\Notificagl\Central::registrar('assetmgrstatus', $aviso, 'email', implode(', ', $destinos), $resumo, $status, $detalhe);
    }
}

/** Relatórios de transferência que ainda não saíram (a tarefa automática tenta por 7 dias). */
function assetmgrstatus_notificagl_fila(): array
{
    global $DB;
    $itens = [];
    foreach ($DB->request(['FROM' => \GlpiPlugin\Assetmgrstatus\RemoteMove::MOVES,
        'WHERE' => ['kind' => 'ure', 'state' => ['applied', 'done'], 'report_sent_at' => null, 'tralla_cards_id' => ['>', 0],
            'date_decision' => ['>', date('Y-m-d H:i:s', time() - 7 * 86400)]], 'ORDER' => 'id']) as $m) {
        $itens[] = ['aviso' => 'relatorio', 'canal' => 'email', 'id' => (string) $m['id'], 'destino' => 'escola #' . (int) $m['entities_id'],
            'resumo' => 'Relatório da transferência #' . $m['id'] . ((string) ($m['report_error'] ?? '') !== '' ? ' — ' . $m['report_error'] : ''),
            'desde' => (string) $m['date_decision']];
    }
    return $itens;
}

function assetmgrstatus_notificagl_enviar_agora(string $id): bool
{
    return \GlpiPlugin\Assetmgrstatus\RemoteMove::sendReport((int) $id, true);
}
