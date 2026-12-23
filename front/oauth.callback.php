<?php

/**
 * Regreso desde Google.
 *
 * Con session.cookie_samesite = Strict el navegador no envía la cookie de sesión de
 * GLPI en esta petición, porque viene de otro sitio. Por eso esta ruta no usa sesión
 * (ver plugin_gdrivestorage_boot): solo reenvía la respuesta a oauth.finish.php desde
 * una página de GLPI, y esa petición sí lleva la cookie. Aquí no se valida ni se
 * guarda nada; lo hace oauth.finish.php con la sesión del administrador.
 */

use GlpiPlugin\Gdrivestorage\ConfigController;
use Symfony\Component\HttpFoundation\Response;

$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

$fields = '';
foreach (['state', 'code', 'error', 'error_description'] as $name) {
    if (isset($_GET[$name]) && is_string($_GET[$name])) {
        $fields .= sprintf('<input type="hidden" name="%s" value="%s">', $name, $escape($_GET[$name]));
    }
}
$action = $escape(ConfigController::oauthFinishUrl());

return new Response(
    <<<HTML
        <!DOCTYPE html>
        <html lang="es">
        <head><meta charset="UTF-8"><title>GDrive Storage</title></head>
        <body>
            <form method="post" action="{$action}">
                {$fields}
                <p>Terminando la conexión con Google...</p>
                <button type="submit">Continuar</button>
            </form>
            <script>document.forms[0].submit();</script>
        </body>
        </html>
        HTML,
    Response::HTTP_OK,
    [
        'Content-Type' => 'text/html; charset=UTF-8',
        'Cache-Control' => 'no-store',
        'Referrer-Policy' => 'same-origin',
        'X-Frame-Options' => 'DENY',
    ]
);
