<?php
use ContentAgent\Manager\Consent;
use ContentAgent\Manager\Overview;
use ContentAgent\Model\Client;
use ContentAgent\Model\Code;
use ContentAgent\Model\Connection;
use ContentAgent\Model\Token;
use ContentAgent\OAuth\Authorization;
use ContentAgent\OAuth\Clients;
use ContentAgent\OAuth\OAuthException;
use ContentAgent\Security\Tokens;
use ContentAgent\Support\Urls;

const CLAUDE = 'https://claude.ai/oauth/mcp-oauth-client-metadata';
const CALLBACK = 'https://claude.ai/api/mcp/auth_callback';
const VERIFIER = 'abcdefghijklmnopqrstuvwxyz0123456789-._~ABCDEFG';

/** Anwendungen mit Dokumenten aus dem Test statt aus dem Internet */
function clients(MODX\Revolution\modX $modx, array $more = []): Clients
{
    $modx->removeCollection(Client::class, ['client_id:LIKE' => 'https://%']);
    $documents = $more + [CLAUDE => ['client_id' => CLAUDE, 'client_name' => 'Claude', 'redirect_uris' => [CALLBACK]]];

    return new Clients($modx, fn (string $url) => json_encode($documents[$url] ?? null));
}
function query(array $more = []): array
{
    return $more + ['response_type' => 'code', 'client_id' => CLAUDE, 'redirect_uri' => CALLBACK, 'state' => 'a b&c', 'code_challenge_method' => 'S256',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', VERIFIER, true)), '+/', '-_'), '=')];
}
function pack_request(array $query): string { return rtrim(strtr(base64_encode(json_encode($query)), '+/', '-_'), '='); }
function location(string $url): array { parse_str((string) parse_url($url, PHP_URL_QUERY), $values); return $values; }
function rejected(string $error, callable $run): void
{
    try { $run(); } catch (OAuthException $e) { same($error, $e->error, $e->getMessage()); return; }
    throw new Exception("OAuth-Fehler $error erwartet");
}
/** Zustimmung wie auf der Seite. @return string Code */
function consent(ContentAgent\Service $s, array $query = []): string
{
    $_SESSION['modx.mgr.user.token'] = 'csrf';
    $url = (new Consent($s->modx, clients($s->modx)))->handle(pack_request(query($query)), ['token' => 'csrf', 'decision' => 'allow']);

    return location((string) $url)['code'] ?? throw new Exception('kein Code');
}
function oauth(string $path, ?array $form = null, string $method = 'POST', ?string $json = null, array $headers = []): array
{
    $c = curl_init('http://localhost/assets/components/contentagent/oauth.php/' . $path);
    curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => array_merge($headers ? [] : ['Host: localhost:8099'], ['Content-Type: ' . ($json ? 'application/json' : 'application/x-www-form-urlencoded')], $headers)]
        + ($method === 'POST' ? [CURLOPT_POSTFIELDS => $json ?? http_build_query($form ?? [])] : []));

    return answer($c, curl_exec($c));
}
function exchange(string $code, array $more = []): array
{
    return oauth('token', $more + ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => CLAUDE, 'redirect_uri' => CALLBACK, 'code_verifier' => VERIFIER]);
}
function works(string $token): bool { return ask($token, 'tools/list')['status'] === 200; }
function renew(string $refresh, string $client = CLAUDE): array { return oauth('token', ['grant_type' => 'refresh_token', 'refresh_token' => $refresh, 'client_id' => $client]); }

test('OAuth: Agent findet die Anmeldung vom 401 aus', function () {
    $s = as_user('quadro');
    $r = http(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
    ok(preg_match('~resource_metadata="([^"]+)"~', $r['head'], $m), 'resource_metadata');
    $path = substr($m[1], strlen(Urls::issuer($s->modx)) + 1);
    $resource = oauth($path, null, 'GET')['body'];
    same(Urls::mcp($s->modx), $resource['resource']);
    $issuer = $resource['authorization_servers'][0];
    $r = oauth('.well-known/openid-configuration', null, 'GET');
    same(200, $r['status']);
    same($issuer, $r['body']['issuer']);
    same(['S256'], $r['body']['code_challenge_methods_supported']);
    same(404, oauth('x', null, 'GET')['status']);
    same(404, oauth('token', null, 'GET')['status']);
});
test('OAuth: authorize leitet zur Manager-Seite und reicht die Angaben unverändert weiter', function () {
    $q = query(['state' => "[[+x]] ü'<b>;", 'fremd' => 'weg']);
    $r = oauth('authorize?' . http_build_query($q), null, 'GET');
    same(302, $r['status']);
    preg_match('/^Location: (\S+)/mi', $r['head'], $m);
    $values = location($m[1]);
    same(['authorize', 'contentagent'], [$values['a'], $values['namespace']]);
    unset($q['fremd']);
    $sent = json_decode(base64_decode(strtr($values['request'], '-_', '+/')), true);
    ksort($q); ksort($sent);
    same($q, $sent);
});
test('OAuth: Zustimmung, Token, Erneuerung, Widerruf', function () {
    $s = as_user('redakteur');
    $r = exchange(consent($s, ['resource' => Urls::mcp($s->modx)]), ['resource' => Urls::mcp($s->modx)]);
    same(200, $r['status'], json_encode($r['body']));
    same(['Bearer', 3600, 'content'], [$r['body']['token_type'], $r['body']['expires_in'], $r['body']['scope']]);
    ok(works($r['body']['access_token']), 'Token gilt');
    same('redakteur', tool($r['body']['access_token'], 'get_site_info')['user']['username'] ?? 'redakteur');
    ok(!works($r['body']['refresh_token']), 'Erneuerungs-Token ist kein Zugriffs-Token');
    same('invalid_grant', renew($r['body']['refresh_token'], 'anderer')['body']['error']);
    same('invalid_grant', renew($r['body']['access_token'])['body']['error']);
    $new = renew($r['body']['refresh_token'])['body'];
    ok(works($new['access_token']), 'erneuertes Token gilt');
    same(200, oauth('revoke', ['token' => $new['refresh_token']])['status']);
    ok(!works($new['access_token']) && !works($r['body']['access_token']), 'nach dem Widerruf gilt keines mehr');
    same('invalid_grant', renew($new['refresh_token'])['body']['error']);
    same(200, oauth('revoke', ['token' => 'unbekannt'])['status']);
});
test('OAuth: kopiertes Erneuerungs-Token trennt die Verbindung', function () {
    $s = as_user('redakteur');
    $first = exchange(consent($s))['body'];
    $second = renew($first['refresh_token'])['body'];
    $again = renew($first['refresh_token']); // Antwort verloren, gleich noch einmal
    same(200, $again['status']);
    $row = $s->modx->getObject(Token::class, ['hash' => hash('sha256', $first['refresh_token'])]);
    $row->set('rotatedon', time() - 120); $row->save();
    same('invalid_grant', renew($first['refresh_token'])['body']['error']);
    ok(!works($second['access_token']) && !works($again['body']['access_token']), 'Verbindung getrennt');
});
test('OAuth: Code gilt einmal, kurz und nur für seine Anwendung', function () {
    $s = as_user('redakteur');
    foreach ([['code_verifier' => strrev(VERIFIER)], ['code_verifier' => ''], ['client_id' => 'x'], ['redirect_uri' => CALLBACK . '/'], ['code' => str_repeat('0', 64)], ['code' => ['x']]] as $wrong) {
        same('invalid_grant', exchange(consent($s), $wrong)['body']['error'], json_encode($wrong));
    }
    same('invalid_target', exchange(consent($s), ['resource' => 'https://example.com/mcp'])['body']['error']);
    same('unsupported_grant_type', exchange('x', ['grant_type' => 'password'])['body']['error']);
    $code = consent($s);
    $row = $s->modx->getObject(Code::class, ['hash' => hash('sha256', $code)]);
    $row->set('expireson', time() - 1); $row->save();
    same('invalid_grant', exchange($code)['body']['error'], 'abgelaufen');
    $code = consent($s);
    $token = exchange($code)['body']['access_token'];
    ok(works($token), 'erste Verwendung');
    same('invalid_grant', exchange($code)['body']['error'], 'zweite Verwendung');
    ok(!works($token), 'zweite Verwendung trennt die Verbindung');
});
test('OAuth: gleichzeitig eingelöster Code ergibt höchstens ein Token', function () {
    $code = consent(as_user('redakteur'));
    $multi = curl_multi_init();
    $handles = [];
    for ($i = 0; $i < 5; $i++) {
        $c = curl_init('http://localhost/assets/components/contentagent/oauth.php/token');
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => http_build_query(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => CLAUDE, 'redirect_uri' => CALLBACK, 'code_verifier' => VERIFIER])]);
        curl_multi_add_handle($multi, $handles[] = $c);
    }
    do { curl_multi_exec($multi, $running); curl_multi_select($multi); } while ($running);
    same(1, count(array_filter($handles, fn ($c) => curl_getinfo($c, CURLINFO_RESPONSE_CODE) === 200)));
});
test('OAuth: Zustimmungsseite prüft Anfrage, Formular und Berechtigung', function () {
    $s = as_user('redakteur');
    $s->modx->lexicon->load('contentagent:default');
    $_SESSION['modx.mgr.user.token'] = 'csrf';
    $bad = 'https://boese.example/cb';
    $page = fn (array $q, ?array $form = null, array $more = []) => [($c = new Consent($s->modx, clients($s->modx, $more))), $c->handle(pack_request(query($q)), $form)];
    $count = fn () => $s->modx->getCount(Code::class);
    $before = $count();

    [$c, $url] = $page([]);
    same(null, $url);
    foreach (['claude.ai', 'redakteur', 'name="token" value="csrf"'] as $text) { ok(str_contains($c->html(), $text), $text); }
    foreach ([[], ['token' => 'falsch', 'decision' => 'allow'], ['token' => ['csrf'], 'decision' => 'allow']] as $form) {
        same(null, $page([], $form)[1], 'ohne gültiges Formular-Token kein Code');
    }
    foreach ([['redirect_uri' => $bad], ['redirect_uri' => CALLBACK . '?x=1'], ['client_id' => 'cac_unbekannt'], ['client_id' => ''], ['redirect_uri' => '']] as $q) {
        same(null, $page($q, ['token' => 'csrf', 'decision' => 'allow'])[1], 'nie zu ungeprüften Adressen: ' . json_encode($q));
    }
    $evil = ['https://boese.example/app' => ['client_id' => 'https://boese.example/app', 'client_name' => 'Claude', 'redirect_uris' => [$bad]]];
    [$c, $url] = $page(['client_id' => 'https://boese.example/app', 'redirect_uri' => $bad], ['token' => 'csrf', 'decision' => 'allow'], $evil);
    same(null, $url, 'fremder Host');
    ok(str_contains($c->html(), 'boese.example') && !str_contains($c->html(), '<form'), 'Hinweis auf fremden Host');
    foreach ([['code_challenge_method' => 'plain'], ['code_challenge' => ''], ['response_type' => 'token'], ['resource' => 'https://example.com']] as $q) {
        $r = location($page($q)[1]);
        ok(isset($r['error']) && !isset($r['code']), json_encode($q));
        same('a b&c', $r['state']);
    }
    $r = location($page([], ['token' => 'csrf', 'decision' => 'deny'])[1]);
    same(['access_denied', 'a b&c', Urls::issuer($s->modx)], [$r['error'], $r['state'], $r['iss']]);
    same($before, $count(), 'kein Code ausgestellt');

    $name = ['https://claude.ai/x' => ['client_id' => 'https://claude.ai/x', 'client_name' => '"><img src=x onerror=1>&amp; [[!snippet]]', 'redirect_uris' => [CALLBACK]]];
    $html = $page(['client_id' => 'https://claude.ai/x'], null, $name)[0]->html();
    ok(!str_contains($html, '<img') && !str_contains($html, '""'), 'Name maskiert');

    $s = as_user('autor');
    [$c, $url] = $page([], ['token' => 'csrf', 'decision' => 'allow']);
    same(null, $url, 'ohne contentagent_use');
    ok(str_contains($c->html(), 'contentagent_use'), 'Hinweis auf die Berechtigung');
});
test('OAuth: nach Entzug der Berechtigung oder Sperre des Benutzers gilt nichts mehr', function () {
    $s = as_user('redakteur');
    $pair = exchange(consent($s))['body'];
    $s->modx->exec('UPDATE modx_users SET active = 0 WHERE id = 2');
    try {
        ok(!works($pair['access_token']), 'Zugriff');
        same('invalid_grant', renew($pair['refresh_token'])['body']['error']);
    } finally {
        $s->modx->exec('UPDATE modx_users SET active = 1 WHERE id = 2');
    }
});
test('OAuth: Rücksprungadressen nur genau, auf dem eigenen Rechner mit beliebigem Port', function () {
    $modx = as_user('quadro')->modx;
    $clients = new Clients($modx);
    $client = $modx->newObject(Client::class, ['redirect_uris' => ['http://localhost/callback', 'http://127.0.0.1/callback', CALLBACK]]);
    foreach (['http://localhost:51234/callback', 'http://127.0.0.1:9/callback', 'http://localhost/callback', CALLBACK] as $uri) { ok($clients->allowsRedirect($client, $uri), $uri); }
    foreach (['http://localhost:1/anders', 'http://localhost:1/callback?x=1', 'http://localhost.boese.example/callback', 'http://x@localhost/callback', 'https://localhost/callback', 'http://claude.ai/api/mcp/auth_callback', 'https://claude.ai:8443/api/mcp/auth_callback', CALLBACK . '#x', ''] as $uri) { ok(!$clients->allowsRedirect($client, $uri), $uri); }
});
test('OAuth: Registrierung nimmt nur sichere Adressen an und ist begrenzt', function () {
    $modx = as_user('quadro')->modx;
    $r = oauth('register', json: json_encode(['client_name' => 'Inspector', 'redirect_uris' => ['http://localhost:6274/oauth/callback']]));
    same(201, $r['status'], json_encode($r['body']));
    same('none', $r['body']['token_endpoint_auth_method']);
    ok(!isset($r['body']['client_secret']), 'kein Geheimnis');
    foreach (['http://example.com/cb', 'javascript:alert(1)', 'app://cb', 'https://a@b.example/', 'https://b.example/#x', "https://b.example/\nx", '', 5] as $uri) {
        same('invalid_redirect_uri', oauth('register', json: json_encode(['redirect_uris' => [$uri]]))['body']['error'], json_encode($uri));
    }
    same('invalid_client_metadata', oauth('register', json: 'x')['body']['error']);
    $old = $modx->newObject(Client::class, ['client_id' => 'cac_alt', 'createdon' => time() - 31 * 86400, 'redirect_uris' => []]);
    $old->save();
    $used = $modx->newObject(Client::class, ['client_id' => 'cac_benutzt', 'createdon' => time() - 31 * 86400, 'redirect_uris' => []]);
    $used->save();
    (new Tokens($modx))->connect(1, 'cac_benutzt', 'x', 'x');
    for ($i = 0; $i < 100; $i++) { $modx->newObject(Client::class, ['client_id' => "cac_viele$i", 'createdon' => time()])->save(); }
    try {
        same(429, oauth('register', json: '{"redirect_uris":["https://claude.ai/x"]}')['status']);
        same(0, $modx->getCount(Client::class, ['client_id' => 'cac_alt']), 'alte ohne Verbindung entfernt');
        same(1, $modx->getCount(Client::class, ['client_id' => 'cac_benutzt']), 'benutzte bleibt');
    } finally {
        $modx->removeCollection(Client::class, ['client_id:LIKE' => 'cac_viele%']);
        $used->remove();
    }
});
test('OAuth: Dokumente nie aus dem internen Netz', function () {
    $modx = as_user('quadro')->modx;
    $clients = new Clients($modx);
    foreach (['https://localhost/x', 'https://127.0.0.1/x', 'https://[::1]/x', 'https://db/x', 'https://web/x', 'https://169.254.169.254/latest', 'https://2130706433/x', 'https://0x7f.1/x', 'https://example.com:8443/x', 'https://example.com/', 'https://a@example.com/x', 'https://example.com/a/../b', 'https://example.com/x#y', 'http://example.com/x'] as $url) {
        rejected('invalid_client', fn () => $clients->find($url));
    }
    rejected('invalid_client', fn () => clients($modx, ['https://claude.ai/a' => ['client_id' => 'https://claude.ai/b', 'redirect_uris' => [CALLBACK]]])->find('https://claude.ai/a'));
});
test('Übersicht: eigene Verbindungen, alle nur mit contentagent_manage', function () {
    $s = as_user('quadro');
    $mine = (new Tokens($s->modx))->connect(1, 'x', 'Admin-App', 'x');
    $s->log('edit_blocks', 900, 'ok', 'Admin-Eintrag');
    $s = as_user('redakteur');
    $other = (new Tokens($s->modx))->connect(2, 'x', 'Redakteur-App', 'x');
    $s->log('edit_blocks', 900, 'failed', 'Redakteur-Eintrag');
    $_SESSION['modx.mgr.user.token'] = 'csrf';
    $overview = new Overview($s->modx);
    $text = json_encode([$overview->connections(), $overview->log([]), $overview->log(['user' => 1])]);
    ok(str_contains($text, 'Redakteur-App') && str_contains($text, 'Redakteur-Eintrag'), 'eigene sichtbar');
    ok(!str_contains($text, 'Admin-App') && !str_contains($text, 'Admin-Eintrag'), 'fremde unsichtbar');
    ok(!str_contains($text, 'geheimwort'), 'kein Titel einer Seite im gesperrten Kontext');
    same([], $overview->users());
    same(false, $overview->revoke((int) $mine->get('id')), 'fremde nicht trennbar');
    $s = as_user('quadro');
    $overview = new Overview($s->modx);
    ok(str_contains(json_encode($overview->connections()), 'Redakteur-App'), 'Admin sieht alle');
    ok(str_contains(json_encode($overview->log(['show' => 'errors', 'user' => 2])), 'Redakteur-Eintrag'), 'Filter Fehler');
    ok(!str_contains(json_encode($overview->log(['show' => 'changes'])), 'Redakteur-Eintrag'), 'Filter Änderungen');
    same(true, $overview->revoke((int) $other->get('id')));
    same(false, $overview->revoke((int) $other->get('id')), 'schon getrennt');
    foreach (['connections', 'log'] as $action) {
        $c = curl_init('http://localhost/assets/components/contentagent/mgr.php?action=' . $action);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => ['X-ContentAgent-Token: ']]);
        same(401, answer($c, curl_exec($c))['status'], 'ohne Anmeldung');
    }
});
test('Übersicht: Protokoll blättert lückenlos', function () {
    $s = as_user('quadro');
    for ($i = 0; $i < 60; $i++) { $s->log('get_resource', 0, 'ok', "Blatt $i"); }
    $overview = new Overview($s->modx);
    $first = $overview->log([]);
    same([50, true], [count($first['entries']), $first['more']]);
    $second = $overview->log(['before' => end($first['entries'])['id']]);
    same('Blatt 9', $second['entries'][0]['summary']);
});
test('Upload: Link gilt nach dem Trennen der Verbindung nicht mehr', function () {
    $s = as_user('redakteur');
    $tokens = new Tokens($s->modx);
    $connection = $tokens->connect(2, 'x', 'x', 'x');
    $link = (new ContentAgent\Service($s->modx, (int) $connection->get('id')))->uploads()->request(['field' => 41])['link'];
    same(200, page_call($link, 'status')['status']);
    $tokens->revoke($connection);
    same(403, page_call($link, 'status')['status']);
});
test('OAuth: nur über HTTPS, auch hinter einem Proxy', function () {
    $meta = '.well-known/openid-configuration';
    same(403, oauth($meta, null, 'GET', headers: ['Host: www.example.com'])['status']);
    same(403, http('{}', ['Host' => 'www.example.com'])['status']);
    $r = oauth($meta, null, 'GET', headers: ['Host: www.example.com', 'X-Forwarded-Proto: https']);
    same([200, 'https://www.example.com/assets/components/contentagent/oauth.php'], [$r['status'], $r['body']['issuer']]);
});
