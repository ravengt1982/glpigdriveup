<?php

include('../../../inc/includes.php');

use GlpiPlugin\Gdrivestorage\ConfigController;
use GlpiPlugin\Gdrivestorage\DocumentHandler;
use GlpiPlugin\Gdrivestorage\OAuthManager;
use GlpiPlugin\Gdrivestorage\Settings;

Session::checkLoginUser();
Session::checkRight('config', UPDATE);

$redirectUrl = ConfigController::formUrl(Settings::STEP_CONNECTION);

try {
    if (isset($_GET['error']) && $_GET['error'] !== '') {
        $description = (string) ($_GET['error_description'] ?? $_GET['error']);
        throw new RuntimeException('Google denegó la autorización: ' . $description);
    }

    $state = (string) ($_GET['state'] ?? '');
    if (!OAuthManager::validateState($state)) {
        throw new RuntimeException('El estado OAuth no es válido o expiró. Inicie nuevamente la conexión.');
    }

    $code = (string) ($_GET['code'] ?? '');
    if ($code === '') {
        throw new RuntimeException('Google no devolvió el código de autorización.');
    }

    $result = OAuthManager::exchangeCode($code);
    Settings::saveOAuthToken($result['refresh_token'], $result['email']);
    Settings::saveSetupStep(Settings::STEP_FOLDER);

    $label = $result['email'] !== '' ? $result['email'] : 'cuenta de Google';
    Session::addMessageAfterRedirect(
        sprintf('Cuenta conectada correctamente: %s. Ahora seleccione la carpeta de almacenamiento.', $label),
        false,
        INFO
    );
    $redirectUrl = ConfigController::formUrl(Settings::STEP_FOLDER);
} catch (Throwable $e) {
    DocumentHandler::log('OAuth callback: ' . $e->getMessage(), 'error');
    Settings::setOAuthLastError($e->getMessage());
    Session::addMessageAfterRedirect('No se pudo conectar la cuenta de Google: ' . $e->getMessage(), false, ERROR);
    $redirectUrl = ConfigController::formUrl(Settings::STEP_CONNECTION);
}

Html::redirect($redirectUrl);
