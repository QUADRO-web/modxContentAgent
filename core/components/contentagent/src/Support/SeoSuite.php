<?php

namespace ContentAgent\Support;

use MODX\Revolution\modX;

/**
 * SEO Suite liest beim Speichern $_POST. Fehlen dort die Angaben zu Sitemap und Canonical, setzt es sie
 * auf die Standardwerte zurück: Eine aus der Sitemap genommene Seite stünde danach wieder darin.
 * Deshalb gibt diese Klasse dem Plugin die gespeicherten Werte mit.
 */
final class SeoSuite
{
    private const KEYS = ['sitemap', 'searchable', 'canonical'];

    /** Führt $save aus und stellt $_POST danach wieder her. */
    public static function preserve(modX $modx, int $resourceId, callable $save): mixed
    {
        $post = $_POST;
        $service = $modx->services->has('seosuite') ? $modx->services->get('seosuite') : null;
        if ($service && method_exists($service, 'getResourceProperties')) {
            $values = (array) $service->getResourceProperties($resourceId);
            foreach (self::KEYS as $key) {
                if (array_key_exists($key, $values)) {
                    $_POST['seosuite_' . $key] = (int) $values[$key];
                }
            }
        }
        try {
            return $save();
        } finally {
            $_POST = $post;
        }
    }
}
