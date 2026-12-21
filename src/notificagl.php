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
