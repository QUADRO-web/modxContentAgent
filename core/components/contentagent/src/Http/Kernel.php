<?php

namespace ContentAgent\Http;

use ContentAgent\Security\AgentModX;
use ContentAgent\Support\Urls;
use MODX\Revolution\modX;

/**
 * Gemeinsamer Ablauf der öffentlichen Endpunkte: MODX ohne Sitzung starten, Fehler und fremde
 * Ausgaben abfangen, genau eine Antwort senden.
 */
final class Kernel
{
    /** @param callable(AgentModX, array<string, string>): Reply $handler */
    public static function run(callable $handler): void
    {
        ini_set('display_errors', '0');
        ob_start(); // Plugins anderer Extras geben manchmal Text aus
        $reply = null;
        class_exists(Reply::class);
        register_shutdown_function(static function () use (&$reply): void {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            ($reply ?? Reply::error(500, -32603, 'Internal error'))->send();
        });
        set_time_limit(120);

        $modx = new AgentModX();
        $modx->initialize('mgr');
        $modx->setLogTarget('FILE');
        try {
            $reply = Urls::isSecure($modx)
                ? $handler($modx, self::headers($_SERVER))
                : Reply::error(403, -32600, 'HTTPS required');
        } catch (\Throwable $e) {
            $modx->log(modX::LOG_LEVEL_ERROR, '[ContentAgent] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        }
    }

    /** @return array<string, string> Namen in Kleinbuchstaben */
    public static function headers(array $server): array
    {
        $headers = ['content-type' => (string) ($server['CONTENT_TYPE'] ?? '')];
        foreach ($server as $key => $value) {
            if (str_starts_with($key, 'HTTP_') && is_string($value)) {
                $headers[strtolower(strtr(substr($key, 5), '_', '-'))] = trim($value);
            }
        }
        // je nach Server kommt der Header nur über eine Umleitung an
        $headers['authorization'] = trim((string) (($headers['authorization'] ?? '') ?: ($server['REDIRECT_HTTP_AUTHORIZATION'] ?? '')));

        return $headers;
    }
}
