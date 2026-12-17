<?php
use ContentAgent\AgentException as E;
use MODX\Revolution\modUser;

test('Rechte: ohne Benutzer ist nichts erlaubt', function () {
    $modx = agentModx();
    foreach (['frames', 'save_document', 'new_document', 'publish_document', 'file_upload'] as $permission) {
        same(false, $modx->hasPermission($permission), $permission);
    }
});
test('Rechte: keine Sitzung in der Datenbank, keine PHP-Sitzung', function () {
    $s = as_user('redakteur');
    $before = $s->modx->query('SELECT COUNT(*) FROM modx_session')->fetchColumn();
    $s->resources()->search('');
    same(PHP_SESSION_NONE, session_status());
    same($before, $s->modx->query('SELECT COUNT(*) FROM modx_session')->fetchColumn());
});
test('Rechte: inaktive Benutzer werden abgewiesen', function () {
    $modx = agentModx();
    $id = $modx->getObject(modUser::class, ['active' => false])->get('id');
    try { $modx->actAs($id); } catch (RuntimeException) {
        same(0, (int) $modx->user->get('id'));
        same(false, $modx->hasPermission('frames'));
        return;
    }
    throw new Exception('inaktiver Benutzer wurde akzeptiert');
});
test('Rechte: gesperrter Kontext und geschützte Seite sind unsichtbar', function () {
    $s = as_user('redakteur');
    same([], $s->resources()->search('geheimwort')['resources']);
    foreach ([900, 901] as $id) {
        fails(E::NOT_FOUND, fn () => $s->resources()->get($id));
        fails(E::NOT_FOUND, fn () => $s->resources()->update($id, ['pagetitle' => 'x'], 'x', true));
        fails(E::NOT_FOUND, fn () => $s->resources()->tree($id));
        fails(E::NOT_FOUND, fn () => $s->resources()->create(['pagetitle' => 'x', 'parent' => $id]));
    }
    same(false, isset($s->resources()->contexts()['intern']), 'Kontext sichtbar');
    fails(E::DENIED, fn () => $s->resources()->create(['pagetitle' => 'x', 'context' => 'intern']));
    ok(!str_contains(json_encode($s->resources()->tree(0, null, 3)), 'geheimwort'), 'Baum ohne geschützte Seiten');
});
test('Rechte: Admin sieht beide', function () {
    same(2, count(as_user('quadro')->resources()->search('geheimwort')['resources']));
});
test('Rechte: ohne Publizieren-Recht bleibt die Seite unveröffentlicht', function () {
    $s = as_user('autor');
    $page = $s->resources()->create(['pagetitle' => 'Autor ' . uniqid(), 'parent' => 902, 'template' => 2, 'published' => true]);
    same(false, $page['published']);
    fails(E::DENIED, fn () => $s->resources()->setPublished($page['id'], true, $page['revision']));
});
test('Sperre: fremde und eigene offene Seite blockieren', function () {
    $s = as_user('redakteur');
    $page = $s->resources()->create(['pagetitle' => 'Sperre ' . uniqid(), 'parent' => 902, 'template' => 2]);
    raw($s, $page['id'])->addLock(1);
    $s = as_user('redakteur');
    $e = fails(E::LOCKED, fn () => $s->resources()->update($page['id'], ['pagetitle' => 'x'], $page['revision']));
    ok(str_contains($e->getMessage(), 'quadro'), 'Name in der Meldung');
    same(1, raw($s, $page['id'])->getLock(), 'fremde Sperre bleibt');
    raw($s, $page['id'])->removeLock(1);
    raw($s, $page['id'])->addLock(2); // redakteur selbst hat die Seite im Manager offen
    $e = fails(E::LOCKED, fn () => $s->resources()->update($page['id'], ['pagetitle' => 'x'], $page['revision']));
    ok(str_contains($e->getMessage(), 'im Manager geöffnet'), 'Hinweis auf eigenes Fenster');
    same(2, raw($s, $page['id'])->getLock());
});
