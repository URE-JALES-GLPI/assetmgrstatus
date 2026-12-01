<?php
/**
 * Endpoint do Assignat-ure (integração "Genérica"): transferências aprovadas esperando o termo de entrega.
 * Autenticação só pelo cabeçalho X-Assignature-Token (token em Escolas > Configuração).
 */
include('../../../inc/includes.php');

use GlpiPlugin\Assetmgrstatus\RemoteMove;

function ams_assignature_json(array $payload, int $code = 200): void
{
    while (ob_get_level()) {
        ob_end_clean();
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
    ams_assignature_json(['ok' => false, 'error' => 'Método não permitido.'], 405);
}
try {
    if (!RemoteMove::checkToken((string) ($_SERVER['HTTP_X_ASSIGNATURE_TOKEN'] ?? ''))) {
        ams_assignature_json(['ok' => false, 'error' => 'Token inválido.'], 401);
    }
    if ($method === 'POST') {
        $data = json_decode((string) file_get_contents('php://input', false, null, 0, 16385), true);
        if (!is_array($data) || ($data['action'] ?? '') !== 'signature_completed') {
            ams_assignature_json(['ok' => false, 'error' => 'Dados inválidos.'], 400);
        }
        try {
            RemoteMove::completeSignature($data);
        } catch (RuntimeException $e) {
            ams_assignature_json(['ok' => false, 'error' => $e->getMessage()], 409);
        }
        ams_assignature_json(['ok' => true, 'data' => ['completed' => true]]);
    }
    if (($_GET['list'] ?? '') === 'pending') {
        $list = RemoteMove::pendingTerms(max(1, min(500, (int) ($_GET['limit'] ?? 500))), max(0, (int) ($_GET['offset'] ?? 0)));
        ams_assignature_json(['ok' => true, 'data' => ['requests' => $list, 'count' => count($list)]]);
    }
    $term = RemoteMove::term((string) ($_GET['id'] ?? ''));
    if ($term === null) {
        ams_assignature_json(['ok' => false, 'error' => 'Transferência não encontrada.'], 404);
    }
    ams_assignature_json(['ok' => true, 'data' => $term]);
} catch (Throwable $e) {
    error_log('[assetmgrstatus] endpoint Assignat-ure: ' . $e->getMessage());
    ams_assignature_json(['ok' => false, 'error' => 'Erro interno no Inventário de Ativos.'], 500);
}
