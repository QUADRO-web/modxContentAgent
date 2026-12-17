<?php
/**
 * ContentAgent – Tabellen anlegen, bei einem Update fehlende Spalten ergänzen. Beim Deinstallieren bleiben
 * sie stehen, damit das Protokoll nicht verloren geht.
 *
 * @var object $object
 * @var array $options
 */

use ContentAgent\Model;
use MODX\Revolution\modX;
use xPDO\Transport\xPDOTransport;

if (!$object->xpdo || ($options[xPDOTransport::PACKAGE_ACTION] ?? null) === xPDOTransport::ACTION_UNINSTALL) {
    return true;
}
/** @var modX $modx */
$modx = $object->xpdo;
$path = MODX_CORE_PATH . 'components/contentagent/src/';
modX::getLoader()->addPsr4('ContentAgent\\', $path);
$modx->addPackage('ContentAgent\Model', $path, null, 'ContentAgent\\');
$manager = $modx->getManager();
foreach ([Model\Client::class, Model\Code::class, Model\Connection::class, Model\Token::class, Model\LogEntry::class, Model\Upload::class] as $class) {
    $manager->createObjectContainer($class);
    $statement = $modx->query('SHOW COLUMNS FROM ' . $modx->getTableName($class));
    $columns = $statement ? $statement->fetchAll(\PDO::FETCH_COLUMN) : [];
    if (!$columns) {
        $modx->log(modX::LOG_LEVEL_ERROR, '[ContentAgent] Table for ' . $class . ' could not be created.');

        return false;
    }
    foreach (array_diff(array_keys($modx->getFields($class)), $columns) as $field) {
        $manager->addField($class, $field);
    }
}

return true;
