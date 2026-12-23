<?php

namespace GlpiPlugin\Gdrivestorage;

use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\BadRequestHttpException;
use Session;

final class Security
{
    public static function csrfToken(): string
    {
        if (version_compare(GLPI_VERSION, '12.0.0', '<')) {
            return Session::getNewCSRFToken();
        }

        return '';
    }

    /**
     * Valida CSRF. En GLPI < 12 usa el token nativo; en GLPI >= 12 la protección
     * es sin tokens y se refuerza comprobando el origen de la petición.
     */
    public static function checkCsrf(array $data): void
    {
        if (version_compare(GLPI_VERSION, '12.0.0', '<')) {
            Session::checkCSRF($data);
        }

        if (!self::isSameOriginRequest()) {
            throw new AccessDeniedHttpException('Solicitud rechazada por origen no válido.');
        }
    }

    public static function requirePost(): void
    {
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            throw new BadRequestHttpException('Método no permitido.');
        }
    }

    public static function isSameOriginRequest(): bool
    {
        $fetchSite = strtolower((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
        if ($fetchSite !== '' && !in_array($fetchSite, ['same-origin', 'same-site', 'none'], true)) {
            return false;
        }

        $allowed = self::allowedOrigins();
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origin !== '') {
            return self::originAllowed($origin, $allowed);
        }

        $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        if ($referer !== '') {
            return self::originAllowed($referer, $allowed);
        }

        return true;
    }

    /**
     * Orígenes aceptados: el configurado en GLPI (url_base) y el host real de la petición
     * (útil si GLPI se prueba por IP antes de publicar el dominio definitivo).
     *
     * @return string[]
     */
    private static function allowedOrigins(): array
    {
        $allowed = [];

        $configured = self::normalizeOrigin(Settings::origin());
        if ($configured !== '') {
            $allowed[] = $configured;
        }

        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if ($host !== '') {
            $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
                || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
            $forwardedProto = strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
            if ($forwardedProto === 'https' || $forwardedProto === 'http') {
                $https = $forwardedProto === 'https';
            }
            $requestOrigin = self::normalizeOrigin(($https ? 'https://' : 'http://') . $host);
            if ($requestOrigin !== '') {
                $allowed[] = $requestOrigin;
            }
        }

        return array_values(array_unique($allowed));
    }

    private static function originAllowed(string $value, array $allowed): bool
    {
        $parts = parse_url($value);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        $origin = $parts['scheme'] . '://' . $parts['host']
            . (!empty($parts['port']) ? ':' . (int) $parts['port'] : '');
        $normalized = self::normalizeOrigin($origin);

        return $allowed === [] || in_array($normalized, $allowed, true);
    }

    private static function normalizeOrigin(string $origin): string
    {
        $origin = rtrim(strtolower(trim($origin)), '/');
        $parts = parse_url($origin);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return $origin;
        }

        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        $defaultPort = $scheme === 'https' ? 443 : ($scheme === 'http' ? 80 : null);
        $suffix = ($port !== null && $port !== $defaultPort) ? ':' . $port : '';

        return $scheme . '://' . $host . $suffix;
    }
}
