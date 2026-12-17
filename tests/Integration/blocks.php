<?php
use ContentAgent\AgentException as E;
use ContentAgent\ContentBlocks\Document;

const IMG = '/assets/uploads/bilder/gross.jpg';
function page(ContentAgent\Service $s, array $blocks, array $more = []): array
{
    return $s->resources()->create($more + ['pagetitle' => 'Test ' . uniqid(), 'parent' => 902, 'template' => 2, 'blocks' => $blocks]);
}
function zwei(array $links, array $rechts = [], array $more = []): array { return $more + ['layout' => 900, 'columns' => ['links' => $links, 'rechts' => $rechts]]; }
function filesize_of(string $url): array { return getimagesize(MODX_BASE_PATH . ltrim($url, '/')); }

test('Blöcke: vorhandene Seiten bleiben beim Einlesen und Ausgeben bytegleich', function () {
    $s = as_user('quadro');
    $count = 0;
    foreach ($s->modx->getIterator(MODX\Revolution\modResource::class) as $r) {
        $json = (string) $r->getProperty('content', 'contentblocks', '');
        if ($json === '') { continue; }
        same($json, (new Document($s->catalog(), $s->values(), $r, $json))->toJson(), 'Seite ' . $r->get('id'));
        $count++;
    }
    ok($count > 3, 'Seiten geprüft');
    $odd = '[{"layout":900,"content":{"links":[{"url":"x","crops":{},"field":900,"settings":{}},{"rows":[{"bild":{"url":"","crops":{},"fieldId":"f1"},"fremd":{"value":1.0}}],"field":902,"settings":[]},{"value":"ä/\\"","field":99999,"settings":{}},{"child_layouts":[{"layout":900,"content":{"links":[]},"settings":{},"parent":906}],"field":906,"settings":{}}],"rechts":[]},"settings":{"farbe":"hell"},"parent":0,"title":""}]';
    same($odd, (new Document($s->catalog(), $s->values(), raw($s, 902), $odd))->toJson());
});
test('Blöcke: anlegen speichert JSON und erzeugt HTML', function () {
    $s = as_user('redakteur');
    $p = page($s, [['layout' => 11, 'columns' => ['main' => [['field' => 38, 'value' => 'Hallo & Welt', 'settings' => ['level' => 'h3']], ['field' => 39, 'value' => '<p>Text</p>']]]]]);
    $r = raw($s, $p['id']);
    ok(str_contains($r->get('content'), 'Hallo & Welt') && str_contains($r->get('content'), '<p>Text</p>'), 'HTML erzeugt');
    ok(str_contains($r->get('content'), '<h3'), 'Einstellung wirkt');
    same(true, $r->getProperty('_isContentBlocks', 'contentblocks'));
    same(['38' => 1, '39' => 1], (array) $r->getProperty('fieldcounts', 'contentblocks'));
    same(false, (bool) $r->get('published'));
    same('h3', $s->resources()->get($p['id'])['blocks'][0]['columns']->main[0]['settings']->level);
});
test('Blöcke: Änderung lässt alle Nachbarn unverändert', function () {
    $s = as_user('redakteur');
    $p = page($s, [zwei([['field' => 911, 'value' => '<p>eins</p>'], ['field' => 911, 'value' => '<p>zwei</p>']], [['field' => 900, 'value' => ['url' => IMG, 'title' => 'Alt']]]), zwei([['field' => 911, 'value' => '<p>drei</p>']])]);
    $before = json_decode(cbjson($s, $p['id']), true);
    $s->resources()->editBlocks($p['id'], [['op' => 'update', 'ref' => '0.links.1', 'value' => '<p>neu</p>']], $p['revision']);
    $after = json_decode(cbjson($s, $p['id']), true);
    same('<p>neu</p>', $after[0]['content']['links'][1]['value']);
    $after[0]['content']['links'][1]['value'] = '<p>zwei</p>';
    same($before, $after);
});
test('Blöcke: mehrere Operationen beziehen sich auf den gelesenen Stand', function () {
    $s = as_user('redakteur');
    $f = fn ($t) => ['field' => 911, 'value' => "<p>$t</p>"];
    $p = page($s, [zwei([$f('a'), $f('b'), $f('c')]), zwei([$f('d')])]);
    $s->resources()->editBlocks($p['id'], [
        ['op' => 'remove', 'ref' => '0.links.0'],
        ['op' => 'move', 'ref' => '0.links.2', 'before' => '0.links.1'],
        ['op' => 'insert', 'field' => $f('x'), 'after' => '0.links.1'],
        ['op' => 'move', 'ref' => '1', 'before' => '0'],
        ['op' => 'insert', 'field' => $f('y'), 'into' => '0.rechts'],
    ], $p['revision']);
    $values = fn ($l) => array_map(fn ($c) => strip_tags(implode('', array_column($c, 'value'))), $l['content']);
    same([['links' => 'd', 'rechts' => ''], ['links' => 'cbx', 'rechts' => 'y']], array_map($values, json_decode(cbjson($s, $p['id']), true)));
});
test('Blöcke: Repeater-Zeilen einzeln ändern, einfügen, entfernen', function () {
    $s = as_user('redakteur');
    $row = fn ($t) => ['bild' => ['url' => IMG], 'text' => $t, 'ziel' => '1'];
    $p = page($s, [zwei([['field' => 902, 'value' => ['rows' => [$row('a'), $row('b')]]]])]);
    $crop = json_decode(cbjson($s, $p['id']), true)[0]['content']['links'][0]['rows'][0]['bild']['crops'];
    $p = $s->resources()->editBlocks($p['id'], [
        ['op' => 'update', 'ref' => '0.links.0#0.text', 'value' => 'A'],
        ['op' => 'insert', 'row' => ['text' => 'neu'], 'before' => '0.links.0#1'],
        ['op' => 'remove', 'ref' => '0.links.0#1'],
    ], $p['revision']);
    $rows = json_decode(cbjson($s, $p['id']), true)[0]['content']['links'][0]['rows'];
    same(['A', 'neu'], array_map(fn ($r) => $r['text']['value'], $rows));
    same($crop, $rows[0]['bild']['crops'], 'Zuschnitt der Zeile unverändert');
    same('resource', $rows[0]['ziel']['linkType']);
    fails(E::INVALID, fn () => $s->resources()->editBlocks($p['id'], [['op' => 'update', 'ref' => '0.links.0', 'value' => ['rows' => array_fill(0, 4, ['text' => 'x'])]]], $p['revision']));
    // so wie gelesen zurückgeschrieben: Zuschnitte bleiben
    $read = json_decode(json_encode($s->resources()->get($p['id'])), true);
    $s->resources()->editBlocks($p['id'], [['op' => 'update', 'ref' => '0.links.0', 'value' => $read['blocks'][0]['columns']['links'][0]['value']]], $p['revision']);
    same($crop, json_decode(cbjson($s, $p['id']), true)[0]['content']['links'][0]['rows'][0]['bild']['crops']);
});
test('Blöcke: verschachtelte Layouts', function () {
    $s = as_user('redakteur');
    $p = page($s, [zwei([['field' => 906, 'value' => ['layouts' => [zwei([['field' => 911, 'value' => '<p>innen</p>']])]]]])]);
    ok(str_contains(raw($s, $p['id'])->get('content'), '<p>innen</p>'), 'inneres Layout gerendert');
    $s->resources()->editBlocks($p['id'], [['op' => 'update', 'ref' => '0.links.0/0.links.0', 'value' => '<p>geändert</p>']], $p['revision']);
    ok(str_contains(raw($s, $p['id'])->get('content'), '<p>geändert</p>'), 'inneres Feld geändert');
    $p = $s->resources()->get($p['id']);
    fails(E::INVALID, fn () => $s->resources()->editBlocks($p['id'], [['op' => 'move', 'ref' => '0', 'into' => '0.links.0']], $p['revision']));
});
test('Blöcke: Liste, Tabelle und Auswahl', function () {
    $s = as_user('redakteur');
    $p = page($s, [zwei([['field' => 908, 'value' => ['items' => ['eins', ['value' => 'zwei', 'items' => ['innen']]]]], ['field' => 909, 'value' => ['rows' => [['a', 'b'], ['c']]]], ['field' => 907, 'value' => 'b']])]);
    $html = raw($s, $p['id'])->get('content');
    ok(str_contains($html, 'eins') && str_contains($html, 'innen'), 'Liste: ' . $html);
    ok(str_contains($html, '<td>c</td>'), 'Tabelle: ' . $html);
    ok(str_contains($html, 'b:Zweitens'), 'Auswahl: ' . $html);
});
test('Blöcke: Regeln der Website gelten', function () {
    $s = as_user('redakteur');
    $bad = fn (array $blocks) => fails(E::INVALID, fn () => page($s, $blocks));
    $bad([['layout' => 901]]); // nur für Template 1
    $bad([['layout' => 12345]]);
    $bad([zwei([['field' => 38, 'value' => 'x']])]); // gehört in Layout 11
    $bad([['layout' => 900, 'columns' => ['mitte' => []]]]);
    $bad([zwei([], [], ['settings' => ['farbe' => 'bunt']])]);
    $bad([zwei([['field' => 907, 'value' => 'z']])]);
    $bad([zwei([]), zwei([]), zwei([])]); // times_per_page 2
    fails(E::DENIED, fn () => page($s, [zwei([['field' => 910, 'value' => '<?php']])]));
});
test('Blöcke: Katalog zeigt nur Verfügbares und warnt bei fehlendem Zuschnitt', function () {
    $s = as_user('redakteur');
    $c = json_decode(json_encode($s->resources()->blocks(null, 2, 902)), true);
    $ids = array_column($c['layouts'], 'id');
    ok(in_array(900, $ids, true) && in_array(11, $ids, true) && !in_array(901, $ids, true), 'Layouts: ' . implode(',', $ids));
    $fields = array_column($c['fields'], null, 'id');
    same(['breit' => ['width' => 400, 'aspect' => 2]], $fields[900]['crops']);
    ok(str_contains(json_encode($fields[56], 256), 'standard'), 'Warnung zu Feld 57');
    same('Hallo', array_column($c['templates'], 'name', 'id')[8] === 'Inhalt' ? 'Hallo' : 'fehlt');
});
test('Zuschnitte: jedes Feld bekommt seine eigenen, in richtiger Größe und unverzerrt', function () {
    $s = as_user('redakteur');
    $p = page($s, [zwei([['field' => 900, 'value' => ['url' => IMG, 'title' => 'Alt']], ['field' => 901, 'value' => ['url' => IMG]], ['field' => 902, 'value' => ['rows' => [['bild' => ['url' => IMG]]]]]])]);
    [$wide, $tall, $cards] = json_decode(cbjson($s, $p['id']))[0]->content->links;
    same(['breit'], array_keys((array) $wide->crops));
    same(['hoch', 'klein'], array_keys((array) $tall->crops));
    same(['quadrat'], array_keys((array) $cards->rows[0]->bild->crops));
    foreach ([[$wide->crops->breit, 400, 200], [$tall->crops->hoch, 100, 300], [$tall->crops->klein, 75, 50], [$cards->rows[0]->bild->crops->quadrat, 80, 80]] as [$crop, $w, $h]) {
        same([$w, $h], array_slice(filesize_of($crop->url), 0, 2), $crop->url);
        same([$w, $h], [$crop->targetWidth, $crop->targetHeight]);
        ok(abs($crop->width / $crop->height - $w / $h) < 0.02, 'nicht verzerrt');
    }
    ok(str_contains(raw($s, $p['id'])->get('content'), $wide->crops->breit->url), 'Zuschnitt im HTML');
});
test('Zuschnitte: Fokuspunkt verschiebt den Ausschnitt', function () {
    $s = as_user('redakteur');
    $color = function (float $x) use ($s) {
        $p = page($s, [zwei([['field' => 901, 'value' => ['url' => IMG, 'focus' => ['x' => $x, 'y' => 0.5]]]])]);
        $img = imagecreatefromjpeg(MODX_BASE_PATH . ltrim(json_decode(cbjson($s, $p['id']))[0]->content->links[0]->crops->hoch->url, '/'));
        $rgb = imagecolorsforindex($img, imagecolorat($img, 50, 150));
        return $rgb['red'] > $rgb['blue'] ? 'rot' : 'blau';
    };
    same(['rot', 'blau'], [$color(0.1), $color(0.9)]);
    fails(E::INVALID, fn () => page($s, [zwei([['field' => 901, 'value' => ['url' => IMG, 'focus' => ['x' => 2, 'y' => 0]]]])]));
});
test('Zuschnitte: Berechnung', function () {
    $r = fn (array $d, int $w, int $h) => array_values(ContentAgent\ContentBlocks\Crops::rectangle($d, $w, $h));
    same([0, 100, 1200, 600, 400, 200], $r(['width' => 400, 'aspect' => 2], 1200, 800));
    same([200, 0, 800, 800, 300, 300], $r(['width' => 300, 'height' => 300], 1200, 800));
    same([0, 0, 1200, 800, 1200, 800], $r([], 1200, 800));
    same([0, 0, 1200, 800, 600, 400], $r(['height' => 400], 1200, 800));
});
test('Zuschnitte: zu kleines Bild wird gemeldet', function () {
    $s = as_user('redakteur');
    $p = page($s, [zwei([['field' => 900, 'value' => ['url' => '/assets/uploads/bilder/winzig.jpg']]])]);
    ok(str_contains(implode(' ', $p['warnings'] ?? []), 'zu klein'), 'Warnung');
});
test('Bilder: nur echte Bilder aus der Media Source', function () {
    $s = as_user('redakteur');
    $img = fn (string $url) => fn () => page($s, [zwei([['field' => 900, 'value' => ['url' => $url]]])]);
    fails(E::NOT_FOUND, $img('/assets/uploads/bilder/kein-bild.jpg'));
    fails(E::NOT_FOUND, $img('/assets/uploads/bilder/fehlt.jpg'));
    fails(E::INVALID, $img('https://example.com/bild.jpg'));
    fails(E::INVALID, $img('/assets/uploads/../../core/config/config.inc.php'));
    fails(E::INVALID, $img('/assets/uploads/%2e%2e/x.jpg'));
    $list = $s->library()->images('bilder', null, 50, 0);
    ok(in_array('/assets/uploads/bilder/gross.jpg', array_column($list['images'], 'url'), true), json_encode($list));
});
