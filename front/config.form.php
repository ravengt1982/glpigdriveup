<?php

include('../../../inc/includes.php');

use GlpiPlugin\Gdrivestorage\ConfigController;
use GlpiPlugin\Gdrivestorage\Settings;

Session::checkLoginUser();
Session::checkRight('config', UPDATE);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    ConfigController::handlePost();
}

$requestedStep = null;
if (isset($_GET['step']) && is_scalar($_GET['step'])) {
    $candidate = (int) $_GET['step'];
    if ($candidate >= Settings::STEP_REQUIREMENTS && $candidate <= Settings::STEP_FOLDER) {
        $requestedStep = $candidate;
    }
}

Html::header(__('GDrive Storage', 'gdrivestorage'), $_SERVER['PHP_SELF'], 'config', 'plugins');
ConfigController::render($requestedStep);
Html::footer();
