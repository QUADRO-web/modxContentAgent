<?php
use ContentAgent\AgentException as E;
use MODX\Revolution\modPlugin;

/** Block schreiben, gespeicherte Daten und HTML zurückgeben */
function stored(int $field, mixed $value): array
{
    $s = as_user('redakteur');
    $p = page($s, [zwei([['field' => $field, 'value' => $value]])]);

    return [json_decode(cbjson($s, $p['id']), true)[0]['content']['links'][0], raw($s, $p['id'])->get('content'), $p, $s];
}

test('Feldtypen: Überschrift, Zitat, Linie, Farbe, Haken', function () {
    [$data, $html] = stored(917, ['value' => 'Titel', 'level' => 'h3']);
    same(['h3', true], [$data['level'], str_contains($html, '<h3>Titel</h3>')]);
    ok(str_contains(stored(917, 'Titel')[1], '<h2>Titel</h2>'), 'Standard-Ebene');
    [$data, $html] = stored(913, ['value' => 'Sinngemäß', 'cite' => 'Jemand']);
    ok(str_contains($html, '<blockquote>Sinngemäß<cite>Jemand</cite>'), $html);
    ok(str_contains(stored(918, null)[1], '<hr class="linie">'), 'Linie');
    ok(str_contains(stored(921, '#ff0000')[1], 'color:#ff0000'), 'Farbe');
    [$data, $html] = stored(915, true);
    same(['1', 'checked="checked"'], [$data['value'], $data['checked']]);
    same('', stored(915, false)[0]['value']);
});
test('Feldtypen: Mehrfachauswahl und nummerierte Liste', function () {
    [$data, $html] = stored(916, ['a', 'c']);
    same(['a', 'c'], $data['value']);
    ok(str_contains($html, '<b><i>a</i><i>c</i></b>'), $html);
    fails(E::INVALID, fn () => stored(916, ['a', 'x']));
    [, $html] = stored(919, ['items' => ['eins', ['value' => 'zwei', 'items' => ['zwei-a']]]]);
    ok(str_contains($html, '<ol><li>eins') && str_contains($html, 'zwei-a'), $html);
});
test('Feldtypen: Video nimmt Adressen an und speichert die ID', function () {
    foreach (['dQw4w9WgXcQ', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=3', 'https://youtube.com/watch?app=x&v=dQw4w9WgXcQ', 'https://youtu.be/dQw4w9WgXcQ?si=abc', 'https://www.youtube.com/shorts/dQw4w9WgXcQ', 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ'] as $url) {
        [$data, $html] = stored(914, $url);
        same('dQw4w9WgXcQ', $data['value'], $url);
    }
    ok(str_contains($html, 'embed/dQw4w9WgXcQ"'), 'Ausgabe');
    foreach (['https://vimeo.com/123456', 'https://boese.example/watch?v=dQw4w9WgXcQ', 'https://youtu.be/dQw4w9WgXcQxx', '"><script>'] as $url) { fails(E::INVALID, fn () => stored(914, $url)); }
});
test('Feldtypen: Galerie anlegen, umsortieren, ergänzen', function () {
    [$data, $html, $p, $s] = stored(912, ['images' => [['url' => IMG, 'title' => 'Eins', 'description' => 'Text', 'link' => '12'], ['url' => '/assets/uploads/bilder/hoch.png', 'title' => 'Zwei']]]);
    same(['1200', '800', 'jpg', 'resource'], [$data['images'][0]['width'], $data['images'][0]['height'], $data['images'][0]['extension'], $data['images'][0]['linkType']]);
    ok(str_contains($html, '<div class="galerie"><figure><img src="' . IMG . '" alt="Eins">'), $html);
    $s->resources()->editBlocks($p['id'], [['op' => 'update', 'ref' => '0.links.0', 'value' => ['images' => [['url' => '/assets/uploads/bilder/hoch.png'], ['url' => IMG, 'title' => 'Neu']]]]], $p['revision']);
    $images = json_decode(cbjson($s, $p['id']), true)[0]['content']['links'][0]['images'];
    same([['Zwei', ''], ['Neu', 'Text']], array_map(fn ($i) => [$i['title'], $i['description']], $images), 'nicht genannte Angaben bleiben');
});
test('Feldtypen: Chunk mit Eigenschaften, Dateien nur vorhandene', function () {
    [$data, $html] = stored(922, ['titel' => 'Achtung']);
    same(['titel' => 'Achtung'], $data['chunk_properties']);
    ok(str_contains($html, '[[$testHinweis') && str_contains($html, '&titel=`Achtung`'), $html);
    fails(E::INVALID, fn () => stored(922, ['titel' => '` &x=`[[!snippet]]']));
    fails(E::INVALID, fn () => stored(920, ['files' => [['url' => '/core/config/config.inc.php', 'title' => 'x']]]));
});
test('Seiten ohne ContentBlocks: Inhalt lesen und ändern', function () {
    $s = as_user('redakteur');
    $p = $s->resources()->create(['pagetitle' => 'Ohne ' . uniqid(), 'parent' => 902, 'template' => 2]);
    $r = raw($s, $p['id']);
    $r->setProperty('_isContentBlocks', false, 'contentblocks');
    $r->set('content', '<p>alt</p>');
    $r->save();
    $page = $s->resources()->get($p['id']);
    same('<p>alt</p>', $page['content'] ?? null);
    $s->resources()->update($p['id'], ['content' => '<p>neu</p><script>x</script>'], $page['revision']);
    same('<p>neu</p>', raw($s, $p['id'])->get('content'));
    same(false, (bool) raw($s, $p['id'])->getProperty('_isContentBlocks', 'contentblocks'), 'bleibt ohne ContentBlocks');
});

// --- Bildoptimierung, Limits, Aufräumen ------------------------------------------------------------

function optimizer(ContentAgent\Service $s, callable $send, bool $enabled = true): ContentAgent\Media\Optimizer
{
    $s->modx->setOption('imageoptimonupload.username', 'test konto');
    $s->modx->setOption('imageoptimonupload.filetypes', 'jpeg,png');
    $plugin = $s->modx->getObject(modPlugin::class, ['name' => 'imageOptimOnUpload']);
    $plugin->set('disabled', !$enabled);
    $plugin->save();
    $optimizer = new ContentAgent\Media\Optimizer($s->modx, $send);
    $parts = new ReflectionProperty($s, 'parts');
    $parts->setValue($s, ['optimizer' => $optimizer]);

    return $optimizer;
}
function plugin_off(): void { agentModx()->exec("UPDATE modx_site_plugins SET disabled = 1 WHERE name = 'imageOptimOnUpload'"); }
test('Optimierung: Zuschnitte werden verkleinert, nur brauchbare Antworten übernommen', function () {
    $s = as_user('quadro');
    $calls = [];
    try {
        $shrink = function (string $url, array $files) use (&$calls) {
            $calls[] = [$url, count($files)];

            return array_map(function ($f) { ob_start(); imagejpeg(imagecreatefromjpeg($f), null, 20); return ob_get_clean(); }, $files);
        };
        optimizer($s, $shrink);
        $s->modx->setOption('imageoptimonupload.options', '3000,quality=medium');
        $p = page($s, [zwei([['field' => 901, 'value' => ['url' => IMG]]])]);
        same([['https://im2.io/test%20konto/3000,quality=medium', 2]], $calls, 'beide Zuschnitte in einem Durchgang');
        $crop = json_decode(cbjson($s, $p['id']), true)[0]['content']['links'][0]['crops']['hoch'];
        same([100, 300], array_slice(filesize_of($crop['url']), 0, 2));
        $file = MODX_BASE_PATH . ltrim($crop['url'], '/');
        $small = filesize($file);
        ok(!glob($file . '.*'), 'keine Reste');
        foreach (['Fehlertext', '', file_get_contents(MODX_ASSETS_PATH . 'uploads/bilder/winzig.jpg'), file_get_contents(MODX_ASSETS_PATH . 'uploads/bilder/hoch.png')] as $bad) {
            $hash = md5_file($file);
            optimizer($s, fn () => [$bad])->optimize([$file]);
            same($hash, md5_file($file), 'ungeeignete Antwort verworfen');
        }
        ok($small > 0, 'Datei da');
    } finally {
        plugin_off();
    }
});
test('Optimierung: aus, wenn das Plugin aus ist, abgeschaltet wurde oder der Dateityp fehlt', function () {
    $s = as_user('quadro');
    $never = fn () => throw new Exception('darf nicht senden');
    $file = MODX_ASSETS_PATH . 'uploads/bilder/gross.jpg';
    try {
        optimizer($s, $never, false)->optimize([$file]);
        $o = optimizer($s, $never);
        $s->modx->setOption('imageoptimonupload.filetypes', 'png');
        $o->optimize([$file]);
        $s->modx->setOption('contentagent.optimize_crops', '0');
        optimizer($s, $never)->optimize([$file]);
        $s->modx->setOption('contentagent.optimize_crops', '1');
        $o = optimizer($s, $never);
        $s->modx->setOption('imageoptimonupload.username', '');
        $o->optimize([$file]);
    } finally {
        plugin_off();
    }
});
test('Limit: zu viele Aufrufe eines Benutzers werden gebremst, andere nicht', function () {
    $s = as_user('quadro');
    $set = fn (string $v) => [$s->modx->exec("UPDATE modx_system_settings SET value = '$v' WHERE `key` = 'contentagent.calls_per_minute'"), $s->modx->getCacheManager()->refresh(['system_settings' => []])];
    $t = token('redakteur');
    $s->modx->exec('DELETE FROM modx_contentagent_log WHERE createdon > NOW() - INTERVAL 1 DAY');
    $set('3');
    try {
        for ($i = 0; $i < 3; $i++) { tool($t, 'get_site_info'); }
        same('too_many_calls', tool($t, 'get_site_info', [], true)['error']);
        tool(token('quadro'), 'search_resources', ['query' => 'nichts'], false);
        $s->modx->exec("UPDATE modx_contentagent_log SET createdon = createdon - INTERVAL 61 SECOND WHERE user_id = 2");
        tool($t, 'get_site_info');
    } finally {
        $set('120');
    }
});
test('Aufräumen: Altes verschwindet, Aktuelles bleibt', function () {
    $s = as_user('quadro');
    $m = $s->modx;
    $add = function (string $class, array $values) use ($m) { $o = $m->newObject($class); $o->fromArray($values); $o->save(); return (int) $o->get('id'); };
    $day = 86400;
    $M = 'ContentAgent\Model\\';
    $old = [
        $M . 'LogEntry' => $add($M . 'LogEntry', ['createdon' => time() - 181 * $day, 'tool' => 'x']),
        $M . 'Connection' => $add($M . 'Connection', ['expireson' => time() - 181 * $day]),
        $M . 'Token' => $add($M . 'Token', ['hash' => bin2hex(random_bytes(32)), 'expireson' => time() - 5]),
        $M . 'Code' => $add($M . 'Code', ['hash' => bin2hex(random_bytes(32)), 'createdon' => time() - 2 * $day]),
        $M . 'Upload' => $add($M . 'Upload', ['hash' => bin2hex(random_bytes(32)), 'expireson' => time() - 31 * $day]),
    ];
    $new = [
        $M . 'LogEntry' => $add($M . 'LogEntry', ['createdon' => time() - 179 * $day, 'tool' => 'x']),
        $M . 'Connection' => $add($M . 'Connection', ['expireson' => time() - 5 * $day]),
        $M . 'Token' => $add($M . 'Token', ['hash' => bin2hex(random_bytes(32)), 'expireson' => time() + 60]),
        $M . 'Code' => $add($M . 'Code', ['hash' => bin2hex(random_bytes(32)), 'createdon' => time() - 60]),
        $M . 'Upload' => $add($M . 'Upload', ['hash' => bin2hex(random_bytes(32)), 'expireson' => time() - 5 * $day]),
    ];
    $m->getCacheManager()->delete('cleanup', [xPDO\xPDO::OPT_CACHE_KEY => 'contentagent']);
    $s->log('get_site_info', 0, 'ok', '');
    foreach ($old as $class => $id) { same(0, $m->getCount($class, $id), "$class alt"); }
    foreach ($new as $class => $id) { same(1, $m->getCount($class, $id), "$class neu"); }
    $again = $add($M . 'LogEntry', ['createdon' => time() - 181 * $day, 'tool' => 'x']);
    $s->log('get_site_info', 0, 'ok', '');
    same(1, $m->getCount($M . 'LogEntry', $again), 'nur einmal am Tag');
    $m->setOption('contentagent.log_days', '0');
    ContentAgent\Support\Cleanup::run($m);
    same(1, $m->getCount($M . 'LogEntry', $again), '0 = nie löschen');
});

// --- Hinweise aus dem Probelauf mit einem KI-Agenten ------------------------------------------------

test('Agent: Ergebnis nach dem Ändern reicht für die nächste Änderung', function () {
    $s = as_user('redakteur');
    $f = fn ($t) => ['field' => 911, 'value' => "<p>$t</p>"];
    $p = page($s, [zwei([$f('eins'), $f('zwei')], [['field' => 906, 'value' => ['layouts' => [zwei([$f('innen')])]]]])]);
    same(['0 Zwei Spalten', '0.links.0 Text: eins', '0.links.1 Text: zwei'], array_slice($p['refs'], 0, 3));
    ok((bool) preg_grep('/Text: innen$/', $p['refs']), 'verschachtelt: ' . json_encode($p['refs']));
    $r = $s->resources()->editBlocks($p['id'], [['op' => 'insert', 'field' => $f('neu'), 'before' => '0.links.0']], $p['revision']);
    same('0.links.0 Text: neu', $r['refs'][1]);
    $r = $s->resources()->editBlocks($p['id'], [['op' => 'update', 'ref' => '0.links.2', 'value' => '<p>ZWEI</p>']], $r['revision']);
    same('0.links.2 Text: ZWEI', $r['refs'][3]);
    ok(str_starts_with($r['url'], 'http'), 'öffentliche Adresse');
});
test('Agent: nicht erlaubtes Layout nennt die erlaubten', function () {
    $s = as_user('redakteur');
    $p = page($s, [['layout' => 11, 'columns' => ['main' => []]], zwei([['field' => 914, 'value' => 'dQw4w9WgXcQ']])]);
    $e = fails(E::INVALID, fn () => $s->resources()->editBlocks($p['id'], [['op' => 'move', 'ref' => '1.links.0', 'into' => '0.main']], $p['revision']));
    same([['layout' => 900, 'name' => 'Zwei Spalten']], $e->details['allowed_layouts'] ?? null);
    $s->resources()->editBlocks($p['id'], [['op' => 'insert', 'layout' => zwei([['field' => 914, 'value' => 'dQw4w9WgXcQ']]), 'before' => '0'], ['op' => 'remove', 'ref' => '1']], $p['revision']);
});
test('Agent: list_media nennt die echten Maße', function () {
    $images = array_column(as_user('redakteur')->library()->images('bilder', null, 200, 0)['images'], null, 'name');
    same([1200, 800], [$images['gross.jpg']['width'], $images['gross.jpg']['height']]);
    same(false, isset($images['kein-bild.jpg']['width']));
});
