<?php
use ContentAgent\Mcp\Schema;
use ContentAgent\Model\LogEntry;
use ContentAgent\Model\Token;
use ContentAgent\Security\Tokens;

const MODERN = '2026-07-28';
function token(string $username): string
{
    $s = as_user('quadro');
    $id = (int) $s->modx->query('SELECT id FROM modx_users WHERE username = ' . $s->modx->quote($username))->fetchColumn();

    $tokens = new Tokens($s->modx);

    return $tokens->issue($tokens->connect($id, 'test', 'Test', 'localhost'), 'access', 600);
}
function curl(string|array|null $body, array $headers = [], string $method = 'POST'): CurlHandle
{
    $headers += ['Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream', 'Host' => 'localhost:8099'];
    $c = curl_init('http://localhost/assets/components/contentagent/mcp.php');
    curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 60,
        CURLOPT_POSTFIELDS => is_array($body) ? json_encode($body) : $body, CURLOPT_HTTPHEADER => array_map(fn ($k, $v) => "$k: $v", array_keys($headers), $headers)]);

    return $c;
}
/** @return array{status: int, body: mixed, head: string} */
function answer(CurlHandle $c, string $raw): array
{
    $size = curl_getinfo($c, CURLINFO_HEADER_SIZE);

    return ['status' => curl_getinfo($c, CURLINFO_RESPONSE_CODE), 'head' => substr($raw, 0, $size), 'body' => json_decode(substr($raw, $size), true)];
}
function http(string|array|null $body, array $headers = [], string $method = 'POST'): array { $c = curl($body, $headers, $method); return answer($c, curl_exec($c)); }
/** Anfrage nach der neuen Fassung */
function modern(string $token, string $method, array $params = [], array $headers = [], array $meta = []): CurlHandle
{
    $params['_meta'] = $meta + ['io.modelcontextprotocol/protocolVersion' => MODERN, 'io.modelcontextprotocol/clientCapabilities' => new stdClass()];
    $headers += ['Authorization' => 'Bearer ' . $token, 'MCP-Protocol-Version' => MODERN, 'Mcp-Method' => $method] + (isset($params['name']) ? ['Mcp-Name' => $params['name']] : []);

    return curl(['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => $params], $headers);
}
function ask(string $token, string $method, array $params = [], array $headers = [], array $meta = []): array { $c = modern($token, $method, $params, $headers, $meta); return answer($c, curl_exec($c)); }
/** Werkzeug aufrufen, Ergebnis als Array */
function tool(string $token, string $name, array $arguments = [], bool $error = false): array
{
    $r = ask($token, 'tools/call', ['name' => $name, 'arguments' => $arguments ?: new stdClass()]);
    same(200, $r['status'], json_encode($r['body']));
    same($error, $r['body']['result']['isError'], $r['body']['result']['content'][0]['text']);

    return json_decode($r['body']['result']['content'][0]['text'], true);
}

test('MCP: ohne gültiges Token kein Zugriff', function () {
    $list = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];
    $r = http($list);
    same(401, $r['status']);
    ok(stripos($r['head'], 'WWW-Authenticate: Bearer') !== false, 'WWW-Authenticate');
    same(401, http($list, ['Authorization' => 'Bearer cat_' . str_repeat('a', 43)])['status']);
    same(401, http($list, ['Authorization' => 'Bearer x'])['status']);
    $t = token('redakteur');
    same(200, http($list, ['Authorization' => 'Bearer ' . $t])['status']);
    $modx = as_user('quadro')->modx;
    $row = $modx->getObject(Token::class, ['hash' => hash('sha256', $t)]);
    ok(!str_contains(json_encode($row->toArray()), $t), 'Token nicht im Klartext gespeichert');
    $row->set('expireson', time() - 1); $row->save();
    same(401, http($list, ['Authorization' => 'Bearer ' . $t])['status'], 'abgelaufen');
    $row->set('expireson', time() + 600); $row->save();
    $connection = $modx->getObject(ContentAgent\Model\Connection::class, $row->get('connection_id')); $connection->set('revokedon', time()); $connection->save();
    same(401, http($list, ['Authorization' => 'Bearer ' . $t])['status'], 'widerrufen');
});
test('MCP: ohne das Recht contentagent_use und für inaktive Benutzer gesperrt', function () {
    $list = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];
    same(403, http($list, ['Authorization' => 'Bearer ' . token('autor')])['status']);
    same(401, http($list, ['Authorization' => 'Bearer ' . token('jan.daehne')])['status']);
});
test('MCP: HTTP-Regeln', function () {
    $auth = ['Authorization' => 'Bearer ' . token('redakteur')];
    $ping = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'];
    foreach (['GET', 'DELETE', 'OPTIONS'] as $method) {
        same(405, http(null, $auth, $method)['status'], $method);
    }
    same(403, http($ping, $auth + ['Origin' => 'https://evil.example'])['status']);
    same(403, http($ping, $auth + ['Origin' => 'null'])['status']);
    same(200, http($ping, $auth + ['Origin' => 'https://claude.ai'])['status']);
    same(415, http($ping, $auth + ['Content-Type' => 'text/plain'])['status']);
    same(413, http(str_repeat(' ', 2 * 1024 * 1024 + 10), $auth)['status']);
    same([400, -32700], [($r = http('{kaputt', $auth))['status'], $r['body']['error']['code']]);
    foreach (['1', '"x"', '{}', '[]', '{"jsonrpc":"2.0","id":null,"method":"ping"}', '{"jsonrpc":"2.0","id":{},"method":"ping"}', '{"jsonrpc":"2.0","id":1,"method":5}'] as $bad) {
        same(400, http($bad, $auth)['status'], $bad);
    }
    ok(!preg_match('/^set-cookie/im', http($ping, $auth)['head']), 'kein Cookie');
});
test('MCP: ältere Fassung mit initialize', function () {
    $auth = ['Authorization' => 'Bearer ' . token('redakteur')];
    $init = fn (string $v) => http(['jsonrpc' => '2.0', 'id' => 'a', 'method' => 'initialize', 'params' => ['protocolVersion' => $v, 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 't', 'version' => '1']]], $auth);
    foreach (['2025-11-25', '2025-06-18', '2025-03-26'] as $version) {
        same($version, $init($version)['body']['result']['protocolVersion']);
    }
    $r = $init('2024-11-05');
    same('2025-11-25', $r['body']['result']['protocolVersion']);
    same('a', $r['body']['id']);
    same(202, http(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $auth)['status']);
    $auth['MCP-Protocol-Version'] = '2025-11-25';
    same(13, count(http(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], $auth)['body']['result']['tools']));
    same(-32601, http(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'resources/list'], $auth)['body']['error']['code']);
    $batch = [['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['jsonrpc' => '2.0', 'method' => 'notifications/x'], ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping']];
    same(400, http($batch, $auth)['status']);
    same([1, 2], array_column(http($batch, ['MCP-Protocol-Version' => '2025-03-26'] + $auth)['body'], 'id'));
});
test('MCP: Fassung 2026-07-28', function () {
    $t = token('redakteur');
    $r = ask($t, 'server/discover');
    same('complete', $r['body']['result']['resultType']);
    ok(in_array(MODERN, $r['body']['result']['supportedVersions'], true) && isset($r['body']['result']['ttlMs'], $r['body']['result']['cacheScope'], $r['body']['result']['_meta']['io.modelcontextprotocol/serverInfo']), 'discover');
    $code = fn (array $r) => [$r['status'], $r['body']['error']['code'] ?? null];
    same([404, -32601], $code(ask($t, 'ping')));
    same([400, -32020], $code(ask($t, 'tools/list', [], ['Mcp-Method' => 'tools/call'])));
    same([400, -32020], $code(ask($t, 'tools/call', ['name' => 'get_site_info'], ['Mcp-Name' => 'edit_blocks'])));
    same([400, -32020], $code(ask($t, 'tools/list', [], ['MCP-Protocol-Version' => '2025-11-25'])));
    same([400, -32022], $code($r = ask($t, 'tools/list', [], ['MCP-Protocol-Version' => '2099-01-01'], ['io.modelcontextprotocol/protocolVersion' => '2099-01-01'])));
    same(MODERN, $r['body']['error']['data']['supported'][0]);
    same([400, -32602], $code(http(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Authorization' => 'Bearer ' . $t, 'MCP-Protocol-Version' => MODERN, 'Mcp-Method' => 'tools/list'])));
    same(200, ask($t, 'tools/call', ['name' => 'get_site_info', 'arguments' => []], ['Mcp-Name' => '=?base64?' . base64_encode('get_site_info') . '?='])['status']);
    same(-32602, ask($t, 'tools/call', ['name' => 'delete_resource'])['body']['error']['code']);
});
test('MCP: Werkzeuge sind gültig beschrieben, keines löscht', function () {
    $tools = ask(token('redakteur'), 'tools/list')['body']['result']['tools'];
    same(13, count($tools));
    foreach ($tools as $tool) {
        ok(preg_match('/^[a-z_]{1,64}$/', $tool['name']) && $tool['description'] && $tool['inputSchema']['type'] === 'object', $tool['name']);
        ok(!preg_match('/delete|remove/', $tool['name']), 'löscht: ' . $tool['name']);
        same(!in_array($tool['name'], ['create_resource', 'update_resource', 'edit_blocks', 'set_published', 'request_image_upload'], true), $tool['annotations']['readOnlyHint'], $tool['name']);
    }
});
test('MCP: kompletter Ablauf als Redakteur', function () {
    $t = token('redakteur');
    $info = tool($t, 'get_site_info');
    same('redakteur', $info['user']);
    same(true, $info['permissions']['edit']);
    $fields = array_column(tool($t, 'list_blocks', ['template' => 2, 'parent' => 902])['fields'], null, 'id');
    ok(isset($fields[900]['crops']['breit']), 'Katalog mit Zuschnitten');
    $image = array_values(array_filter(tool($t, 'list_media', ['folder' => 'bilder'])['images'], fn ($i) => $i['name'] === 'gross.jpg'))[0]['url'];
    $title = 'MCP ' . uniqid();
    $p = tool($t, 'create_resource', ['pagetitle' => $title, 'parent' => 902, 'template' => 2, 'blocks' => [['layout' => 900, 'columns' => ['links' => [['field' => 911, 'value' => '<p>Größe</p><script>x</script>'], ['field' => 900, 'value' => ['url' => $image, 'title' => 'Alt']]]]]]]);
    same(false, $p['published']);
    same([$p['id']], array_column(tool($t, 'search_resources', ['query' => $title])['resources'], 'id'));
    $page = tool($t, 'get_resource', ['id' => $p['id']]);
    $links = $page['blocks'][0]['columns']['links'];
    same('<p>Größe</p>', $links[0]['value']);
    ok(is_file(MODX_BASE_PATH . ltrim($links[1]['value']['crops']['breit'], '/')), 'Zuschnitt erzeugt');
    $r = tool($t, 'edit_blocks', ['id' => $p['id'], 'revision' => $page['revision'], 'operations' => [['op' => 'update', 'ref' => $links[0]['ref'], 'value' => '<p>Neu</p>']]]);
    same('conflict', tool($t, 'update_resource', ['id' => $p['id'], 'revision' => $page['revision'], 'longtitle' => 'x'], true)['error']);
    $r = tool($t, 'set_published', ['id' => $p['id'], 'revision' => $r['revision'], 'published' => true]);
    same('confirmation_required', tool($t, 'update_resource', ['id' => $p['id'], 'revision' => $r['revision'], 'longtitle' => 'x'], true)['error']);
    $r = tool($t, 'update_resource', ['id' => $p['id'], 'revision' => $r['revision'], 'longtitle' => 'x', 'confirm_live' => true]);
    same(true, $r['published']);

    $log = [];
    foreach (as_user('quadro')->modx->getCollection(LogEntry::class, ['resource_id' => $p['id']]) as $entry) {
        same(2, $entry->get('user_id'));
        $log[] = $entry->get('tool') . ':' . $entry->get('status');
        ok(!str_contains((string) $entry->get('summary'), '<p>'), 'keine Inhalte im Protokoll');
    }
    same(['create_resource:ok', 'get_resource:ok', 'edit_blocks:ok', 'update_resource:conflict', 'set_published:ok', 'update_resource:confirmation_required', 'update_resource:ok'], $log);
});
test('MCP: Rechte gelten auch über HTTP, Fehler verraten nichts', function () {
    $t = token('redakteur');
    foreach ([900, 901] as $id) {
        same('not_found', tool($t, 'get_resource', ['id' => $id], true)['error']);
    }
    same([], tool($t, 'search_resources', ['query' => 'geheimwort'])['resources']);
    same(2, count(tool(token('quadro'), 'search_resources', ['query' => 'geheimwort'])['resources']));
    same('invalid_input', tool($t, 'get_resource', ['id' => 902, 'quatsch' => 1], true)['error']);
});
test('MCP: gleichzeitige Änderungen gehen nicht verloren', function () {
    $t = token('redakteur');
    $p = tool($t, 'create_resource', ['pagetitle' => 'Parallel ' . uniqid(), 'parent' => 902, 'template' => 2]);
    $multi = curl_multi_init();
    $calls = [];
    foreach (range(1, 4) as $i) {
        $calls[] = $c = modern($t, 'tools/call', ['name' => 'update_resource', 'arguments' => ['id' => $p['id'], 'revision' => $p['revision'], 'longtitle' => "Nummer $i"]]);
        curl_multi_add_handle($multi, $c);
    }
    do { curl_multi_exec($multi, $running); curl_multi_select($multi); } while ($running);
    $errors = array_map(fn ($c) => answer($c, curl_multi_getcontent($c))['body']['result']['isError'], $calls);
    sort($errors);
    same([false, true, true, true], $errors, 'genau eine Änderung gewinnt');
});
test('Eingaben: Schema prüft und wandelt eindeutige Fehler um', function () {
    $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['id'], 'properties' => ['id' => ['type' => 'integer', 'minimum' => 1], 'b' => ['type' => 'boolean'], 'o' => ['type' => 'object'], 'l' => ['type' => 'array', 'maxItems' => 2, 'items' => ['type' => 'object', 'required' => ['op'], 'properties' => ['op' => ['type' => 'string', 'enum' => ['a']], 'v' => []]]]]];
    same(['id' => 5, 'b' => true, 'o' => ['x' => 1], 'l' => [['op' => 'a', 'v' => '[1]']]], Schema::check($schema, ['id' => '5', 'b' => 'true', 'o' => '{"x":1}', 'l' => '[{"op":"a","v":"[1]"}]']));
    foreach ([[], ['id' => 0], ['id' => 'x'], ['id' => 1.5], ['id' => 1, 'z' => 1], ['id' => 1, 'l' => [['op' => 'b']]], ['id' => 1, 'l' => [[]]], ['id' => 1, 'l' => [['op' => 'a'], ['op' => 'a'], ['op' => 'a']]], ['id' => 1, 'o' => [1]], ['id' => null]] as $bad) {
        fails(ContentAgent\AgentException::INVALID, fn () => Schema::check($schema, $bad));
    }
});
