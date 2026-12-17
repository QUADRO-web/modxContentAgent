<?php
/** Startet MODX in der Docker-Testinstallation, ohne angemeldeten Benutzer. */
if (PHP_SAPI !== 'cli') {
    exit;
}
require_once '/var/www/site/public/config.core.php';
require_once MODX_CORE_PATH . 'vendor/autoload.php';
require_once MODX_CORE_PATH . 'components/contentagent/src/Security/AgentModX.php';

use ContentAgent\Security\AgentModX;
use MODX\Revolution\modX;

modX::getLoader()->addPsr4('ContentAgent\\', MODX_CORE_PATH . 'components/contentagent/src/');

function agentModx(): AgentModX
{
    $modx = new AgentModX();
    $modx->initialize('mgr');
    $modx->setLogLevel(modX::LOG_LEVEL_ERROR);
    $modx->setLogTarget('FILE');

    return $modx;
}
