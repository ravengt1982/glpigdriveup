<?php

include('../../../inc/includes.php');

use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Gdrivestorage\DocumentHandler;
use GlpiPlugin\Gdrivestorage\OAuthManager;
use GlpiPlugin\Gdrivestorage\Security;
use GlpiPlugin\Gdrivestorage\Settings;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

$respond = static function (array $payload, int $status = 200): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

try {
    Session::checkLoginUser();
    Session::checkRight('config', UPDATE);
    Security::requirePost();
    Security::checkCsrf($_POST);
} catch (AccessDeniedHttpException $e) {
    $respond(['ok' => false, 'error' => 'No autorizado.'], 403);
} catch (Throwable $e) {
    $respond(['ok' => false, 'error' => 'Solicitud no válida.'], 400);
}

try {
    if (Settings::authMode() !== Settings::AUTH_OAUTH) {
        throw new RuntimeException('El modo de autenticación activo no es OAuth.');
    }

    $respond(['ok' => true] + OAuthManager::pickerToken());
} catch (Throwable $e) {
    DocumentHandler::log('Picker token: ' . $e->getMessage(), 'error');
    $respond(['ok' => false, 'error' => $e->getMessage()], 400);
}
