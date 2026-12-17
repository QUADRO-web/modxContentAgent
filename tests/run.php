<?php
/**
 * Testlauf in der Docker-Installation:
 *   docker compose -f tests/docker/compose.yml exec -T -u www-data web php /var/www/extra/tests/run.php [Filter]
 * Jeder Test läuft in einem eigenen Prozess, weil sich mehrere modX-Instanzen gegenseitig stören.
 */
require __DIR__ . '/bootstrap.php';

use ContentAgent\AgentException;

$tests = [];
function test(string $name, callable $run): void { $GLOBALS['tests'][$name] = $run; }
function same(mixed $expected, mixed $actual, string $what = ''): void
{
    if ($expected !== $actual) {
        throw new Exception(($what ? $what . ': ' : '') . 'erwartet ' . json_encode($expected, 320) . ', bekommen ' . json_encode($actual, 320));
    }
}
function ok(mixed $value, string $what): void { same(true, (bool) $value, $what); }
function fails(string $reason, callable $run): AgentException
{
    try {
        $run();
    } catch (AgentException $e) {
        same($reason, $e->reason, 'Fehlerart (' . $e->getMessage() . ')');

        return $e;
    }
    throw new Exception('Fehler „' . $reason . '“ erwartet, der Aufruf ging aber durch');
}
/** Service im Namen eines Benutzers: quadro (Admin), redakteur, autor */
function as_user(string $username): ContentAgent\Service
{
    static $modx;
    $modx ??= agentModx();
    $id = (int) $modx->query("SELECT id FROM modx_users WHERE username = " . $modx->quote($username))->fetchColumn();
    $modx->actAs($id);

    return new ContentAgent\Service($modx);
}
function raw(ContentAgent\Service $s, int $id): MODX\Revolution\modResource { return $s->modx->getObject(MODX\Revolution\modResource::class, $id, false); }
function cbjson(ContentAgent\Service $s, int $id): string { return (string) raw($s, $id)->getProperty('content', 'contentblocks', ''); }

foreach (glob(__DIR__ . '/Integration/*.php') as $file) {
    require $file;
}
if (($argv[1] ?? '') === '--one') {
    try {
        $tests[$argv[2]]();
        exit(0);
    } catch (Throwable $e) {
        echo $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
        exit(1);
    }
}
$failed = 0;
foreach (array_keys($tests) as $name) {
    if (isset($argv[1]) && !str_contains($name, $argv[1])) {
        continue;
    }
    $output = [];
    exec(PHP_BINARY . ' ' . escapeshellarg(__FILE__) . ' --one ' . escapeshellarg($name) . ' 2>&1', $output, $code);
    $failed += $code ? 1 : 0;
    echo ($code ? 'FEHLER ' : '  ok   ') . $name . "\n" . ($output ? '       ' . implode("\n       ", $output) . "\n" : '');
}
echo $failed ? "\n$failed fehlgeschlagen\n" : "\nAlle bestanden\n";
exit($failed ? 1 : 0);
