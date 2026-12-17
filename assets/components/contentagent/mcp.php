<?php
/**
 * ContentAgent – MCP-Endpunkt. Diese Adresse wird im Agenten als Connector eingetragen.
 */

use ContentAgent\Mcp\Endpoint;
use ContentAgent\Mcp\Reply;
use ContentAgent\Security\AgentModX;
use MODX\Revolution\modX;

ini_set('display_errors', '0');
ob_start(); // fremde Plugins dürfen die JSON-Antwort nicht stören
$reply = null;
register_shutdown_function(static function () use (&$reply): void {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    ($reply ?? Reply::error(500, -32603, 'Internal error'))->send();
});

require_once dirname(__DIR__, 3) . '/config.core.php';
require_once MODX_CORE_PATH . 'vendor/autoload.php';
// AgentModX wird gebraucht, bevor MODX den Namespace geladen hat
modX::getLoader()->addPsr4('ContentAgent\\', MODX_CORE_PATH . 'components/contentagent/src/');
class_exists(Reply::class);

set_time_limit(120);
$modx = new AgentModX();
$modx->initialize('mgr');
$modx->setLogTarget('FILE');
try {
    $reply = (new Endpoint($modx))->handle(
        $_SERVER['REQUEST_METHOD'] ?? 'GET',
        Endpoint::requestHeaders($_SERVER),
        static fn (int $limit) => file_get_contents('php://input', false, null, 0, $limit)
    );
} catch (Throwable $e) {
    $modx->log(modX::LOG_LEVEL_ERROR, '[ContentAgent] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
}
