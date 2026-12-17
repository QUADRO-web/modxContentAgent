<?php
/**
 * ContentAgent – MCP-Endpunkt. Diese Adresse wird im Agenten als Connector eingetragen.
 */

use ContentAgent\Http\Kernel;
use ContentAgent\Mcp\Endpoint;

require_once dirname(__DIR__, 3) . '/config.core.php';
require_once MODX_CORE_PATH . 'vendor/autoload.php';
\MODX\Revolution\modX::getLoader()->addPsr4('ContentAgent\\', MODX_CORE_PATH . 'components/contentagent/src/');

Kernel::run(static fn ($modx, array $headers) => (new Endpoint($modx))->handle(
    $_SERVER['REQUEST_METHOD'] ?? 'GET',
    $headers,
    static fn (int $limit) => file_get_contents('php://input', false, null, 0, $limit)
));
