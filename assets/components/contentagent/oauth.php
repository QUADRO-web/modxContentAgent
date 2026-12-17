<?php
/**
 * ContentAgent – Anmeldung für Agenten (OAuth 2.1 mit PKCE), Adressen siehe ContentAgent\Http\OAuthEndpoint.
 */

use ContentAgent\Http\Kernel;
use ContentAgent\Http\OAuthEndpoint;

require_once dirname(__DIR__, 3) . '/config.core.php';
require_once MODX_CORE_PATH . 'vendor/autoload.php';
\MODX\Revolution\modX::getLoader()->addPsr4('ContentAgent\\', MODX_CORE_PATH . 'components/contentagent/src/');

// vor dem Start von MODX lesen: MODX bereinigt $_GET und $_POST und könnte state oder Codes verändern
$query = $_GET;
$form = $_POST;

Kernel::run(static fn ($modx) => (new OAuthEndpoint($modx))->handle(
    $_SERVER['REQUEST_METHOD'] ?? 'GET',
    OAuthEndpoint::path($_SERVER),
    $query,
    $form,
    static fn (int $limit) => file_get_contents('php://input', false, null, 0, $limit)
));
