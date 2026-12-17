<?php
/**
 * ContentAgent – wird von MODX beim Start für den Namespace geladen.
 *
 * @var \MODX\Revolution\modX $modx
 * @var array $namespace
 */

\MODX\Revolution\modX::getLoader()->addPsr4('ContentAgent\\', $namespace['path'] . 'src/');
$modx->addPackage('ContentAgent\Model', $namespace['path'] . 'src/', null, 'ContentAgent\\');
