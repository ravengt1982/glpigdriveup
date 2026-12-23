<?php

namespace GlpiPlugin\Gdrivestorage;

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Gdrivestorage\Auth\AuthenticatorFactory;
use InvalidArgumentException;
use RuntimeException;
use Session;
use Throwable;

final class ConfigController
{
    public static function formUrl(?int $step = null): string
    {
        global $CFG_GLPI;

        $url = $CFG_GLPI['root_doc'] . '/plugins/gdrivestorage/front/config.form.php';

        if ($step !== null && $step >= Settings::STEP_REQUIREMENTS && $step <= Settings::STEP_FOLDER) {
            $url .= '?step=' . $step;
        }

        return $url;
    }

    public static function pickerTokenUrl(): string
    {
        global $CFG_GLPI;

        return $CFG_GLPI['root_doc'] . '/plugins/gdrivestorage/front/picker.token.php';
    }

    public static function pickerSaveUrl(): string
    {
        global $CFG_GLPI;

        return $CFG_GLPI['root_doc'] . '/plugins/gdrivestorage/front/picker.save.php';
    }

    public static function oauthStartUrl(): string
    {
        global $CFG_GLPI;

        return $CFG_GLPI['root_doc'] . '/plugins/gdrivestorage/front/oauth.authorize.php';
    }

    public static function oauthFinishUrl(): string
    {
        global $CFG_GLPI;

        return $CFG_GLPI['root_doc'] . '/plugins/gdrivestorage/front/oauth.finish.php';
    }

    public static function handlePost(): void
    {
        Security::checkCsrf($_POST);

        $action = (string) ($_POST['action'] ?? '');
        $returnStep = (int) ($_POST['return_step'] ?? Settings::setupStep());
        $redirectStep = max(Settings::STEP_REQUIREMENTS, min(Settings::STEP_FOLDER, $returnStep));

        try {
            switch ($action) {
                case 'goto':
                    $redirectStep = (int) ($_POST['step'] ?? Settings::STEP_REQUIREMENTS);
                    Settings::saveSetupStep($redirectStep);
                    break;

                case 'save_auth_mode':
                    Settings::saveAuthMode(trim((string) ($_POST['auth_mode'] ?? '')));
                    Settings::saveSetupStep(Settings::STEP_CREDENTIALS);
                    $redirectStep = Settings::STEP_CREDENTIALS;
                    Session::addMessageAfterRedirect('Modo de autenticación guardado.', false, INFO);
                    break;

                case 'save_oauth':
                    Settings::saveOAuthCredentials(
                        (string) ($_POST['oauth_client_id'] ?? ''),
                        (string) ($_POST['oauth_client_secret'] ?? ''),
                        (string) ($_POST['picker_api_key'] ?? ''),
                        (string) ($_POST['oauth_project_number'] ?? '')
                    );
                    Settings::saveSetupStep(Settings::STEP_CONNECTION);
                    $redirectStep = Settings::STEP_CONNECTION;
                    Session::addMessageAfterRedirect(
                        'Credenciales OAuth guardadas cifradas. Ahora conecte la cuenta de Google.',
                        false,
                        INFO
                    );
                    break;

                case 'save_service_account':
                    $json = Settings::uploadedServiceAccountJson();
                    if ($json === null) {
                        if (Settings::serviceAccountEmail() === '' || Settings::serviceAccountJson() === null) {
                            throw new InvalidArgumentException(
                                'Debe subir el archivo JSON o pegar su contenido.'
                            );
                        }
                    } else {
                        Settings::saveServiceAccount($json);
                    }
                    Settings::saveAuthMode(Settings::AUTH_SERVICE_ACCOUNT);
                    Settings::saveSetupStep(Settings::STEP_CONNECTION);
                    $redirectStep = Settings::STEP_CONNECTION;
                    Session::addMessageAfterRedirect(
                        'Credencial de cuenta de servicio guardada cifrada.',
                        false,
                        INFO
                    );
                    break;

                case 'test_credentials':
                    self::testAuthentication();
                    $redirectStep = Settings::STEP_CONNECTION;
                    Session::addMessageAfterRedirect('Credenciales de Google válidas.', false, INFO);
                    break;

                case 'disconnect':
                    if (Settings::authMode() === Settings::AUTH_OAUTH) {
                        $token = Settings::oauthRefreshToken();
                        if ($token !== '') {
                            OAuthManager::revoke($token);
                        }
                        Settings::clearOAuthConnection();
                        Settings::saveSetupStep(Settings::STEP_CONNECTION);
                    }
                    $redirectStep = Settings::STEP_CONNECTION;
                    Session::addMessageAfterRedirect('Cuenta de Google desconectada.', false, INFO);
                    break;

                case 'save_folder_sa':
                    Settings::saveFolder(
                        trim((string) ($_POST['root_folder_id'] ?? '')),
                        trim((string) ($_POST['folder_name'] ?? ''))
                    );
                    Settings::saveSetupStep(Settings::STEP_FOLDER);
                    $redirectStep = Settings::STEP_FOLDER;
                    Session::addMessageAfterRedirect(
                        'Carpeta guardada. Ejecute la prueba de conexión para activar el plugin.',
                        false,
                        INFO
                    );
                    break;

                case 'test':
                    if (!Settings::isProvisioned()) {
                        throw new RuntimeException('Complete las credenciales, la conexión y la carpeta antes de probar.');
                    }
                    $drive = DriveClient::fromSettings();
                    if (!$drive->testConnection()) {
                        $error = $drive->getLastError();
                        Settings::markTestResult(false, $error);
                        throw new RuntimeException('Falló la prueba con Google Drive: ' . $error);
                    }
                    Settings::markTestResult(true);
                    DocumentHandler::log('Prueba de conexión y subida superada correctamente.', 'info');
                    Session::addMessageAfterRedirect(
                        'Conexión correcta: se subió y eliminó un archivo de prueba en la carpeta seleccionada. El plugin está activo.',
                        false,
                        INFO
                    );
                    $redirectStep = Settings::STEP_FOLDER;
                    break;

                case 'save_options':
                    Settings::saveOptions(
                        !empty($_POST['delete_local']),
                        (int) ($_POST['max_file_mb'] ?? Settings::MAX_FILE_MB_DEFAULT),
                        (int) ($_POST['chunk_mb'] ?? Settings::CHUNK_MB_DEFAULT),
                        (int) ($_POST['cache_days'] ?? Settings::CACHE_DEFAULT_DAYS),
                        trim((string) ($_POST['log_level'] ?? Settings::LOG_LEVEL_DEFAULT))
                    );
                    Session::addMessageAfterRedirect('Opciones guardadas.', false, INFO);
                    $redirectStep = $returnStep > 0 ? $returnStep : Settings::STEP_FOLDER;
                    break;

                case 'migrate':
                    $report = Migrator::run();
                    $message = sprintf(
                        'Migración finalizada: %1$d de %2$d documentos devueltos a local. Fallidos: %3$d.',
                        $report['ok'],
                        $report['total'],
                        count($report['failed'])
                    );
                    foreach ($report['failed'] as $failure) {
                        $message .= ' [' . $failure['id'] . ': ' . $failure['error'] . ']';
                    }
                    Session::addMessageAfterRedirect(htmlescape($message), false, empty($report['failed']) ? INFO : WARNING);
                    $redirectStep = $returnStep > 0 ? $returnStep : Settings::STEP_FOLDER;
                    break;

                case 'reset':
                    if (Settings::authMode() === Settings::AUTH_OAUTH) {
                        $token = Settings::oauthRefreshToken();
                        if ($token !== '') {
                            OAuthManager::revoke($token);
                        }
                    }
                    Settings::deleteAll(true);
                    Settings::saveSetupStep(Settings::STEP_REQUIREMENTS);
                    $redirectStep = Settings::STEP_REQUIREMENTS;
                    Session::addMessageAfterRedirect(
                        'Configuración reiniciada. Los archivos en Google Drive y el mapeo de documentos no se eliminaron.',
                        false,
                        WARNING
                    );
                    break;

                default:
                    throw new InvalidArgumentException('Acción no válida.');
            }
        } catch (Throwable $e) {
            DocumentHandler::log('Configuración (' . $action . '): ' . $e->getMessage(), 'error');
            Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
            $redirectStep = $returnStep > 0 ? $returnStep : Settings::setupStep();
        }

        self::redirect($redirectStep);
    }

    public static function render(?int $requestedStep = null): void
    {
        global $CFG_GLPI;

        $settings = Settings::all();
        $step = $requestedStep ?? Settings::setupStep();
        if ($step < Settings::STEP_REQUIREMENTS || $step > Settings::STEP_FOLDER) {
            $step = Settings::STEP_REQUIREMENTS;
        }

        $requirements = Requirements::checkAll();
        $requirementsOk = true;
        foreach ($requirements as $item) {
            if (!$item['ok']) {
                $requirementsOk = false;
                break;
            }
        }

        if ($requestedStep !== null && $requestedStep >= Settings::STEP_REQUIREMENTS && $requestedStep <= Settings::STEP_FOLDER) {
            Settings::saveSetupStep($step);
        }

        TemplateRenderer::getInstance()->display('@gdrivestorage/config.html.twig', [
            'form_url' => self::formUrl(),
            'picker_token_url' => self::pickerTokenUrl(),
            'picker_save_url' => self::pickerSaveUrl(),
            'oauth_start_url' => self::oauthStartUrl(),
            'plugin_web_dir' => $CFG_GLPI['root_doc'] . '/plugins/gdrivestorage',
            'step' => $step,
            'settings' => $settings,
            'requirements' => $requirements,
            'requirements_ok' => $requirementsOk,
            'auth_mode' => $settings['auth_mode'],
            'csrf_token' => Security::csrfToken(),
            'pending_documents' => Mapping::count(),
            'pending_deletions' => RemoteDeletions::count(),
            'pending_deletions_error' => RemoteDeletions::lastError(),
            'cache_min' => Settings::CACHE_MIN_DAYS,
            'cache_max' => Settings::CACHE_MAX_DAYS,
            'chunk_min' => Settings::CHUNK_MB_MIN,
            'chunk_max' => Settings::CHUNK_MB_MAX,
            'max_file_limit' => Settings::MAX_FILE_MB_LIMIT,
            'log_levels' => Settings::LOG_LEVELS,
            'glpi_max_file_mb' => (int) ($CFG_GLPI['document_max_size'] ?? 0),
            'plugin_version' => defined('PLUGIN_GDRIVESTORAGE_VERSION') ? PLUGIN_GDRIVESTORAGE_VERSION : '',
        ]);
    }

    private static function testAuthentication(): void
    {
        $mode = Settings::authMode();

        if ($mode === Settings::AUTH_OAUTH) {
            if (!Settings::hasOAuthClientCredentials()) {
                throw new RuntimeException('Configure primero las credenciales OAuth.');
            }
            if (Settings::oauthRefreshToken() === '') {
                throw new RuntimeException('La cuenta de Google aún no está conectada.');
            }
            if (!OAuthManager::testConnection()) {
                $error = (string) (Settings::raw()['oauth_last_error'] ?? '');
                throw new RuntimeException(
                    'No se pudo validar la conexión OAuth' . ($error !== '' ? ': ' . $error : '.')
                );
            }

            return;
        }

        if ($mode === Settings::AUTH_SERVICE_ACCOUNT) {
            if (Settings::serviceAccountJson() === null) {
                throw new RuntimeException('Falta el archivo JSON de la cuenta de servicio.');
            }
            $drive = new DriveClient(AuthenticatorFactory::fromSettings(), '');
            if (!$drive->testAuthentication()) {
                throw new RuntimeException(
                    'No se pudo autenticar la cuenta de servicio: ' . $drive->getLastError()
                );
            }

            return;
        }

        throw new RuntimeException('Seleccione un modo de autenticación.');
    }

    private static function redirect(int $step): void
    {
        \Html::redirect(self::formUrl($step));
    }
}
