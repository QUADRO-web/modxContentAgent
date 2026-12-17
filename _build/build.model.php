<?php
/**
 * ContentAgent – Modellklassen aus dem Schema erzeugen
 *
 * Aufruf: php _build/build.model.php [/pfad/zu/modx/public] (ohne Pfad: config.core.php im Repo-Root)
 * Schreibt nach core/components/contentagent/src/Model/ (vorhandene Klassen werden neu erzeugt).
 */

use MODX\Revolution\modX;

$root = dirname(__DIR__) . '/';
$coreConfig = isset($argv[1]) ? rtrim($argv[1], '/') . '/config.core.php' : $root . 'config.core.php';
if (!is_file($coreConfig)) {
    fwrite(STDERR, "Keine MODX-Installation gefunden: config.core.php im Repo-Root anlegen oder den Pfad zum Webroot angeben.\n");
    exit(1);
}
require_once $coreConfig;
require_once MODX_CORE_PATH . 'vendor/autoload.php';

$modx = new modX();
$modx->initialize('mgr');
$modx->setLogLevel(modX::LOG_LEVEL_INFO);
$modx->setLogTarget('ECHO');

$modx->getManager()->getGenerator()->parseSchema(
    $root . 'core/components/contentagent/schema/contentagent.mysql.schema.xml',
    $root . 'core/components/contentagent/src/',
    ['compile' => 0, 'update' => 0, 'regenerate' => 1, 'namespacePrefix' => 'ContentAgent\\']
);
echo "Fertig.\n";
