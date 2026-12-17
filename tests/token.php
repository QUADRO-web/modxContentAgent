<?php
/**
 * Test-Token für die Docker-Testinstallation ausstellen, gültig für einen Tag:
 *   docker compose -f tests/docker/compose.yml exec -T -u www-data web php /var/www/extra/tests/token.php redakteur
 */
require __DIR__ . '/bootstrap.php';

$modx = agentModx();
$user = $modx->getObject(MODX\Revolution\modUser::class, ['username' => $argv[1] ?? 'redakteur']) ?: exit("Diesen Benutzer gibt es nicht.\n");
$tokens = new ContentAgent\Security\Tokens($modx);
echo $tokens->issue($tokens->connect((int) $user->get('id'), 'test', 'Test', 'localhost', 86400), 'access', 86400) . "\n";
