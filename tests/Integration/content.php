<?php
use ContentAgent\AgentException as E;

test('Inhalt: Skripte und Event-Handler werden entfernt', function () {
    $h = new ContentAgent\Security\Html();
    same('<p>a</p>', $h->rich('<p onclick="x()">a</p><script>alert(1)</script>'));
    ok(!preg_match('/javascript|onerror|<svg|<form|<object/i', $h->rich('<a href="javascript:alert(1)">x</a><img src=x onerror=alert(1)><svg onload=alert(1)></svg><form action=x></form><object data=x></object>')), 'gefährliches HTML');
    $keep = '<h2 class="h3">T</h2><p><strong>a</strong> <a href="https://example.com/?a=1&amp;b=2" class="button">b</a></p><ul><li>c</li></ul><figure><img src="/a.jpg" alt="A" /><figcaption>d</figcaption></figure>';
    same($keep, $h->rich($keep));
    same('Müller & Söhne "GmbH"', $h->text('Müller & Söhne "GmbH"'));
});
test('Inhalt: MODX-Tags nur als Link oder wenn schon vorhanden', function () {
    $h = new ContentAgent\Security\Html();
    same('<p><a href="[[~12]]">x</a></p>', $h->rich('<p><a href="[[~12]]">x</a></p>'));
    foreach (['[[!evil]]', 'a [[++site_name]]', '[[~12? &x=`[[evil]]`]]', '[[ [[+x]]', '[[$chunk]]'] as $tag) {
        fails(E::INVALID, fn () => $h->rich('<p>' . $tag . '</p>'));
        fails(E::INVALID, fn () => $h->text($tag));
        fails(E::INVALID, fn () => $h->plain($tag));
    }
    same('<p>neu [[$telefon? &a=`[[+b]]`]]</p>', $h->rich('<p>neu [[$telefon? &a=`[[+b]]`]]</p>', '<p>alt [[$telefon? &a=`[[+b]]`]]</p>'));
    foreach (['@SNIPPET x', ' @eval return 1;', '@FILE /etc/passwd'] as $binding) {
        fails(E::INVALID, fn () => $h->text($binding));
    }
    foreach (['javascript:alert(1)', "java\nscript:x", 'data:text/html,x', '" onclick="x'] as $link) {
        fails(E::INVALID, fn () => $h->link($link));
    }
    same(['12', 'a@example.com', '#anker', '/pfad', 'tel:+49123'], array_map(fn ($l) => $h->link($l), ['[[~12]]', 'mailto:a@example.com', '#anker', '/pfad', 'tel:+49123']));
});
test('Seite: nur übergebene Felder ändern sich', function () {
    $s = as_user('redakteur');
    $p = $s->resources()->create(['pagetitle' => 'Felder ' . uniqid(), 'parent' => 902, 'template' => 2, 'longtitle' => 'Lang', 'introtext' => 'Teaser', 'hidemenu' => true, 'menuindex' => 7, 'alias' => 'felder-' . uniqid(), 'blocks' => [['layout' => 11, 'columns' => ['main' => [['field' => 38, 'value' => 'Bleibt']]]]], 'tvs' => ['testText' => 'eigener', 'testUrl' => 'https://example.com/a', 'testHaken' => 'nein', 'testMigx' => [['t' => 'ä']]]]);
    $before = raw($s, $p['id'])->toArray();
    $r = $s->resources()->update($p['id'], ['introtext' => 'Neuer Teaser'], $p['revision']);
    $after = raw($s, $p['id'])->toArray();
    foreach (['editedon', 'editedby', 'introtext'] as $key) { unset($before[$key], $after[$key]); }
    same($before, $after);
    same('Neuer Teaser', raw($s, $p['id'])->get('introtext'));
    ok(str_contains(implode(' ', $r['changes']), 'Teaser'), 'Änderungsübersicht');
});
test('TVs: eine Änderung setzt die anderen nicht zurück', function () {
    $s = as_user('redakteur');
    $tvs = fn (int $id) => array_column($s->resources()->get($id)['tvs'], 'value', 'name');
    $p = $s->resources()->create(['pagetitle' => 'TV ' . uniqid(), 'parent' => 902, 'template' => 2, 'tvs' => ['testText' => 'eigener', 'testUrl' => 'https://example.com/a', 'testHaken' => ['nein'], 'testMigx' => [['t' => 'ä"b']]]]);
    $want = ['testText' => 'eigener', 'testUrl' => 'https://example.com/a', 'testHaken' => 'nein', 'testMigx' => '[{"t":"ä\"b"}]'];
    same($want, array_intersect_key($tvs($p['id']), $want));
    $p = $s->resources()->update($p['id'], ['tvs' => ['testText' => 'neu']], $p['revision']);
    same(['testText' => 'neu'] + $want, array_intersect_key($tvs($p['id']), $want));
    fails(E::INVALID, fn () => $s->resources()->update($p['id'], ['tvs' => ['gibtsnicht' => 1]], $p['revision']));
    fails(E::INVALID, fn () => $s->resources()->update($p['id'], ['tvs' => ['testText' => '@SNIPPET x']], $p['revision']));
    fails(E::INVALID, fn () => $s->resources()->update($p['id'], ['tvs' => ['testMigx' => [['t' => '[[!evil]]']]]], $p['revision']));
});
test('SEO Suite: Sitemap, Canonical und noindex überstehen das Speichern', function () {
    $s = as_user('redakteur');
    $p = $s->resources()->create(['pagetitle' => 'SEO ' . uniqid(), 'parent' => 902, 'template' => 2]);
    $s->modx->exec("UPDATE modx_seosuite_resource SET sitemap = 0, index_type = 0, canonical = 1, canonical_uri = 'https://example.com/' WHERE resource_id = " . $p['id']);
    $row = fn () => $s->modx->query('SELECT sitemap, index_type, canonical, canonical_uri FROM modx_seosuite_resource WHERE resource_id = ' . $p['id'])->fetch(PDO::FETCH_ASSOC);
    $before = $row();
    ok($before, 'SEO-Daten vorhanden');
    $s->modx->getCacheManager()->refresh();
    $s = as_user('redakteur');
    $s->resources()->update($p['id'], ['longtitle' => 'x'], $s->resources()->get($p['id'])['revision']);
    same($before, $row());
    same([], $_POST);
});
test('Stand: veraltete revision und veröffentlichte Seiten', function () {
    $s = as_user('redakteur');
    $p = $s->resources()->create(['pagetitle' => 'Stand ' . uniqid(), 'parent' => 902, 'template' => 2]);
    $p2 = $s->resources()->update($p['id'], ['longtitle' => 'eins'], $p['revision']);
    fails(E::CONFLICT, fn () => $s->resources()->update($p['id'], ['longtitle' => 'zwei'], $p['revision']));
    same($p2['revision'], $s->resources()->get($p['id'])['revision'], 'revision stimmt nach dem Speichern');
    $live = $s->resources()->setPublished($p['id'], true, $p2['revision']);
    same(true, $live['published']);
    fails(E::CONFIRM, fn () => $s->resources()->update($p['id'], ['longtitle' => 'x'], $live['revision']));
    $r = $s->resources()->update($p['id'], ['longtitle' => 'x'], $live['revision'], true);
    same(true, $r['published'], 'bleibt veröffentlicht');
    same(false, $s->resources()->setPublished($p['id'], false, $r['revision'])['published']);
    same(0, raw($s, $p['id'])->getLock(), 'keine Sperre übrig');
});
test('Versionen: VersionX legt einen Stand an', function () {
    $s = as_user('redakteur');
    $count = fn () => (int) $s->modx->query('SELECT COUNT(*) FROM modx_versionx_delta')->fetchColumn();
    $before = $count();
    $s->resources()->create(['pagetitle' => 'Version ' . uniqid(), 'parent' => 902, 'template' => 2]);
    ok($count() > $before, 'neuer Eintrag');
});
