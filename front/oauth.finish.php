<?php

use GlpiPlugin\Gdrivestorage\ConfigController;
use GlpiPlugin\Gdrivestorage\DocumentHandler;
use GlpiPlugin\Gdrivestorage\OAuthManager;
use GlpiPlugin\Gdrivestorage\Security;
use GlpiPlugin\Gdrivestorage\Settings;

Session::checkLoginUser();
Session::checkRight('config', UPDATE);

$redirectUrl = ConfigController::formUrl(Settings::STEP_CONNECTION);

// Solo se llega por GET al volver del inicio de sesión: hay que empezar de nuevo.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    Html::redirect($redirectUrl);
}
Security::checkCsrf($_POST);

try {
    $state = (string) ($_POST['state'] ?? '');
    if (!OAuthManager::validateState($state)) {
        throw new RuntimeException('El estado OAuth no es válido o expiró. Inicie nuevamente la conexión.');
    }

    if (isset($_POST['error']) && $_POST['error'] !== '') {
        $description = (string) ($_POST['error_description'] ?? $_POST['error']);
        throw new RuntimeException('Google denegó la autorización: ' . $description);
    }

    $code = (string) ($_POST['code'] ?? '');
    if ($code === '') {
        throw new RuntimeException('Google no devolvió el código de autorización.');
    }

    $result = OAuthManager::exchangeCode($code);
    Settings::saveOAuthToken($result['refresh_token'], $result['email']);
    Settings::saveSetupStep(Settings::STEP_FOLDER);

    $label = $result['email'] !== '' ? $result['email'] : 'cuenta de Google';
    Session::addMessageAfterRedirect(
        sprintf('Cuenta conectada correctamente: %s. Ahora seleccione la carpeta de almacenamiento.', htmlescape($label)),
        false,
        INFO
    );
    $redirectUrl = ConfigController::formUrl(Settings::STEP_FOLDER);
} catch (Throwable $e) {
    DocumentHandler::log('OAuth callback: ' . $e->getMessage(), 'error');
    Settings::setOAuthLastError($e->getMessage());
    Session::addMessageAfterRedirect('No se pudo conectar la cuenta de Google: ' . htmlescape($e->getMessage()), false, ERROR);
    $redirectUrl = ConfigController::formUrl(Settings::STEP_CONNECTION);
}

Html::redirect($redirectUrl);
