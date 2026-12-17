<?php
/**
 * ContentAgent – Transportpaket bauen: php _build/build.transport.php [/pfad/zu/modx/public]
 *
 * Ohne Pfad gilt config.core.php im Repo-Root (lokal, nicht in Git). Von der MODX-Installation werden nur
 * Klassen und Datenbankverbindung genutzt, installiert wird dort nichts. Name, Version, Einstellungen und Menü
 * stehen in _build/config.json. Vorher in core/components/contentagent „composer install --no-dev“ ausführen.
 * Das Paket landet in _packages/.
 */

use MODX\Revolution\modCategory;
use MODX\Revolution\modMenu;
use MODX\Revolution\modSystemSetting;
use MODX\Revolution\modX;
use MODX\Revolution\Transport\modPackageBuilder;
use xPDO\Transport\xPDOTransport;

$root = dirname(__DIR__) . '/';
$stop = static function (string $message): never {
    fwrite(STDERR, $message . "\n");
    exit(1);
};
$config = json_decode((string) file_get_contents(__DIR__ . '/config.json'), true, 512, JSON_THROW_ON_ERROR);
$namespace = $config['lowCaseName'];
[$version, $release] = explode('-', $config['version'], 2) + [1 => 'pl'];
$core = $root . 'core/components/' . $namespace;

$coreConfig = isset($argv[1]) ? rtrim($argv[1], '/') . '/config.core.php' : $root . 'config.core.php';
is_file($coreConfig) || $stop('Keine MODX-Installation gefunden: config.core.php im Repo-Root anlegen oder den Pfad zum Webroot angeben.');
is_file($core . '/vendor/autoload.php') || $stop('Erst „composer install --no-dev“ in core/components/contentagent ausführen.');
require_once $coreConfig;
require_once MODX_CORE_PATH . 'vendor/autoload.php';
modX::getLoader()->addPsr4('ContentAgent\\', $core . '/src/');
\ContentAgent\Service::VERSION === $version || $stop('Version in config.json (' . $version . ') und Service::VERSION (' . \ContentAgent\Service::VERSION . ') stimmen nicht überein.');

$modx = new modX();
$modx->initialize('mgr');
$modx->setLogLevel(modX::LOG_LEVEL_WARN);
$modx->setLogTarget('ECHO');

$builder = new modPackageBuilder($modx);
$builder->createPackage($namespace, $version, $release);
$builder->registerNamespace($namespace, false, true, '{core_path}components/' . $namespace . '/', '{assets_path}components/' . $namespace . '/');

/* Systemeinstellungen: eigene Werte bleiben bei einem Update erhalten */
foreach ($config['package']['systemSettings'] as $item) {
    $setting = $modx->newObject(modSystemSetting::class);
    $setting->fromArray(['key' => $namespace . '.' . $item['key'], 'value' => $item['value'], 'xtype' => $item['xtype'] ?? 'textfield', 'namespace' => $namespace, 'area' => $item['area']], '', true, true);
    $builder->putVehicle($builder->createVehicle($setting, [
        xPDOTransport::UNIQUE_KEY => 'key',
        xPDOTransport::PRESERVE_KEYS => true,
        xPDOTransport::UPDATE_OBJECT => false,
    ]));
}

foreach ($config['package']['menus'] as $item) {
    $menu = $modx->newObject(modMenu::class);
    $menu->fromArray($item + ['namespace' => $namespace, 'menuindex' => 0], '', true, true);
    $builder->putVehicle($builder->createVehicle($menu, [
        xPDOTransport::UNIQUE_KEY => 'text',
        xPDOTransport::PRESERVE_KEYS => true,
        xPDOTransport::UPDATE_OBJECT => true,
    ]));
}

/* Dateien, Tabellen und Berechtigungen hängen an einer Kategorie */
$category = $modx->newObject(modCategory::class);
$category->set('category', $config['name']);
$vehicle = $builder->createVehicle($category, [
    xPDOTransport::UNIQUE_KEY => 'category',
    xPDOTransport::PRESERVE_KEYS => false,
    xPDOTransport::UPDATE_OBJECT => true,
]);
$vehicle->resolve('file', ['source' => $core, 'target' => "return MODX_CORE_PATH . 'components/';"]);
$vehicle->resolve('file', ['source' => $root . 'assets/components/' . $namespace, 'target' => "return MODX_ASSETS_PATH . 'components/';"]);
foreach (['tables', 'permissions'] as $resolver) {
    $vehicle->resolve('php', ['source' => __DIR__ . '/resolvers/resolve.' . $resolver . '.php']);
}
$builder->putVehicle($vehicle);

$builder->setPackageAttributes([
    'author' => $config['author'],
    'license' => file_get_contents($core . '/docs/license.md'),
    'readme' => file_get_contents($core . '/docs/readme.md'),
    'changelog' => file_get_contents($core . '/docs/changelog.md'),
    'requires' => array_column($config['dependencies'], 'version', 'name'),
]);
$builder->pack() || $stop('Paket konnte nicht gepackt werden.');

/* aus core/packages/ der Bau-Installation nach _packages/ verschieben */
$file = $builder->getSignature() . '.transport.zip';
$target = $root . '_packages/';
is_dir($target) || mkdir($target, 0775, true);
rename($builder->directory . $file, $target . $file) || $stop('Paket konnte nicht nach _packages/ verschoben werden.');
$modx->getCacheManager()->deleteTree($builder->directory . $builder->getSignature(), ['deleteTop' => true, 'skipDirs' => false, 'extensions' => []]);
echo 'Fertig: _packages/' . $file . ' (' . round(filesize($target . $file) / 1024) . " KB)\n";
