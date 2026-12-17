<?php

namespace ContentAgent\Support;

use MODX\Revolution\modX;

/**
 * Öffentliche Adressen des Extras. Der Aussteller (issuer) der Anmeldung ist oauth.php selbst:
 * Agenten finden die Angaben dann unter oauth.php/.well-known/openid-configuration, ohne Regel
 * im Hauptverzeichnis der Website.
 */
final class Urls
{
    public const SCOPE = 'content';

    /** Schema und Host, z. B. https://www.example.com */
    public static function origin(modX $modx): string
    {
        $url = parse_url((string) ($modx->getOption('contentagent.base_url') ?: $modx->getOption('site_url')));

        // hinter einem Proxy, der HTTPS beendet, hält MODX die Anfrage für HTTP
        $scheme = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https' ? 'https' : ($url['scheme'] ?? 'https');

        return strtolower($scheme . '://' . ($url['host'] ?? 'localhost')) . (isset($url['port']) ? ':' . $url['port'] : '');
    }

    public static function assets(modX $modx): string
    {
        return self::origin($modx) . MODX_ASSETS_URL . 'components/contentagent/';
    }

    public static function mcp(modX $modx): string
    {
        return self::assets($modx) . 'mcp.php';
    }

    public static function issuer(modX $modx): string
    {
        return self::assets($modx) . 'oauth.php';
    }

    public static function isHttps(modX $modx): bool
    {
        return str_starts_with(self::origin($modx), 'https://');
    }

    /** Tokens nur über HTTPS. Ausgenommen ist der eigene Rechner. */
    public static function isSecure(modX $modx): bool
    {
        return self::isHttps($modx) || self::isLoopback((string) parse_url(self::origin($modx), PHP_URL_HOST));
    }

    public static function isLoopback(string $host): bool
    {
        return in_array(strtolower($host), ['localhost', '127.0.0.1', '[::1]', '::1'], true);
    }
}
