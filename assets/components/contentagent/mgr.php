<?php
/**
 * ContentAgent – Daten der Übersicht im Manager.
 *
 * GET  action=connections
 * GET  action=log&show=all|changes|errors&user=…&before=…
 * POST action=revoke&id=…
 * Header X-ContentAgent-Token: Manager-Token des Benutzers. Antwort: JSON
 */

use ContentAgent\Http\Reply;
use ContentAgent\Manager\Overview;

require_once dirname(__DIR__, 3) . '/config.core.php';
require_once MODX_CORE_PATH . 'vendor/autoload.php';

$modx = new \MODX\Revolution\modX();
$modx->initialize('mgr');

$token = $modx->user ? (string) $modx->user->getUserToken('mgr') : '';
if ($token === '' || !$modx->user->hasSessionContext('mgr') || !hash_equals($token, (string) ($_SERVER['HTTP_X_CONTENTAGENT_TOKEN'] ?? ''))) {
    $reply = new Reply(401, ['error' => 'login']);
} elseif (!$modx->hasPermission('contentagent_use')) {
    $reply = new Reply(403, ['error' => 'forbidden']);
} else {
    $overview = new Overview($modx);
    $reply = match (($_SERVER['REQUEST_METHOD'] ?? '') . ' ' . (string) ($_GET['action'] ?? '')) {
        'GET connections' => new Reply(200, ['connections' => $overview->connections()]),
        'GET log' => new Reply(200, $overview->log(['show' => (string) ($_GET['show'] ?? 'all'), 'user' => (int) ($_GET['user'] ?? 0), 'before' => (int) ($_GET['before'] ?? 0)])),
        'POST revoke' => $overview->revoke((int) ($_POST['id'] ?? 0)) ? new Reply(200, ['ok' => true]) : new Reply(404, ['error' => 'not_found']),
        default => new Reply(400, ['error' => 'unknown_action']),
    };
}
$reply->send();
