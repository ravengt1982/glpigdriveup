<?php

include('../../../inc/includes.php');

use GlpiPlugin\Gdrivestorage\ConfigController;
use GlpiPlugin\Gdrivestorage\DocumentHandler;
use GlpiPlugin\Gdrivestorage\OAuthManager;
use GlpiPlugin\Gdrivestorage\Security;
use GlpiPlugin\Gdrivestorage\Settings;

Session::checkLoginUser();
Session::checkRight('config', UPDATE);
Security::requirePost();
Security::checkCsrf($_POST);

if (Settings::authMode() !== Settings::AUTH_OAUTH) {
    Session::addMessageAfterRedirect('El modo de autenticación activo no es OAuth.', false, ERROR);
    Html::redirect(ConfigController::formUrl(Settings::STEP_CONNECTION));
}

$redirectUrl = ConfigController::formUrl(Settings::STEP_CONNECTION);

try {
    $state = OAuthManager::createState();
    $redirectUrl = OAuthManager::authorizationUrl($state);
} catch (Throwable $e) {
    DocumentHandler::log('OAuth authorize: ' . $e->getMessage(), 'error');
    Settings::setOAuthLastError($e->getMessage());
    Session::addMessageAfterRedirect('No se pudo iniciar la conexión con Google: ' . htmlescape($e->getMessage()), false, ERROR);
}

Html::redirect($redirectUrl);
