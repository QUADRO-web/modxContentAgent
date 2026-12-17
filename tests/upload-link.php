<?php
/**
 * Upload-Link zum Ansehen in der Docker-Testinstallation, gültig für einen Tag statt 10 Minuten:
 *   docker compose -f tests/docker/compose.yml exec -T -u www-data web php /var/www/extra/tests/upload-link.php [Feld-ID]
 */
require __DIR__ . '/bootstrap.php';

$modx = agentModx();
$modx->setOption('contentagent.upload_minutes', 1440);
$modx->actAs((int) $modx->query("SELECT id FROM modx_users WHERE username = 'redakteur'")->fetchColumn());
echo (new ContentAgent\Service($modx))->uploads()->request(['field' => (int) ($argv[1] ?? 41)])['link'] . "\n";
