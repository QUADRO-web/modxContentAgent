<?php
/** Testdaten für die Docker-Testinstallation. Nur dort ausführen. */
require dirname(__DIR__) . '/bootstrap.php';

use MODX\Revolution as M;

$modx = agentModx();
$modx->actAs(1);
$modx->getService('contentblocks', 'ContentBlocks', MODX_CORE_PATH . 'components/contentblocks/model/contentblocks/');

/** Objekt anlegen oder aktualisieren */
$put = static function (string $class, array $key, array $values = []) use ($modx) {
    $object = $modx->getObject($class, $key) ?: $modx->newObject($class);
    $object->fromArray($key + $values, '', true, true);
    $object->save() or exit("Konnte $class nicht speichern\n");

    return $object;
};

// keine Testbilder an externe Dienste, keine Mails
$put(M\modSystemSetting::class, ['key' => 'imageoptimonupload.username'], ['value' => '', 'namespace' => 'imageoptimonupload', 'xtype' => 'textfield']);
$modx->getObject(M\modPlugin::class, ['name' => 'imageOptimOnUpload'])?->set('disabled', true);
if ($plugin = $modx->getObject(M\modPlugin::class, ['name' => 'imageOptimOnUpload'])) {
    $plugin->set('disabled', true);
    $plugin->save();
}
$put(M\modNamespace::class, ['name' => 'contentagent'], ['path' => '{core_path}components/contentagent/', 'assets_path' => '{assets_path}components/contentagent/']);

// Tabellen und Rechte wie bei der Installation des Pakets; Redakteure bekommen Zugriff, „autor“ nicht
$config = json_decode(file_get_contents(dirname(__DIR__, 2) . '/_build/config.json'), true);
foreach ($config['package']['systemSettings'] as $item) {
    $put(M\modSystemSetting::class, ['key' => 'contentagent.' . $item['key']], ['value' => $item['value'], 'namespace' => 'contentagent', 'area' => $item['area'], 'xtype' => $item['xtype'] ?? 'textfield']);
}
foreach ($config['package']['menus'] as $item) {
    $put(M\modMenu::class, ['text' => $item['text']], $item + ['namespace' => 'contentagent']);
}
$object = (object) ['xpdo' => $modx];
$options = [xPDO\Transport\xPDOTransport::PACKAGE_ACTION => xPDO\Transport\xPDOTransport::ACTION_INSTALL];
foreach (['tables', 'permissions'] as $resolver) {
    (static function () use ($object, $options, $resolver) { require dirname(__DIR__, 2) . '/_build/resolvers/resolve.' . $resolver . '.php'; })();
}
$policy = $modx->getObject(M\modAccessPolicy::class, ['name' => 'ContentAgent']);
$put(M\modAccessContext::class, ['target' => 'mgr', 'principal_class' => M\modUserGroup::class, 'principal' => 2, 'policy' => $policy->get('id')], ['authority' => 9999]);
$modx->getObject(M\modUser::class, ['username' => 'redakteur'])->changePassword('test-redakteur-1', '', false);

// ContentBlocks: eigene IDs ab 900
$field = static fn (int $id, string $input, string $name, array $more = []) => $put('cbField', ['id' => $id], $more + [
    'input' => $input, 'name' => $name, 'description' => '', 'template' => '[[+value]]', 'properties' => '{}', 'availability' => '[]', 'layouts' => '', 'settings' => '[]', 'parent' => 0, 'category' => 1, 'sortorder' => $id,
]);
$image = static fn (string $crops, array $more = []) => json_encode($more + ['source' => '0', 'directory' => 'bilder/', 'crop_directory' => 'crops/', 'crops' => $crops, 'file_types' => 'png,jpg,jpeg,webp']);
$put('cbLayout', ['id' => 900], ['name' => 'Zwei Spalten', 'columns' => '[{"reference":"links","width":"50"},{"reference":"rechts","width":"50"}]', 'template' => '<div class="zwei">[[+links]]<hr>[[+rechts]]</div>', 'availability' => '[]', 'settings' => '[{"reference":"farbe","title":"Farbe","fieldtype":"select","default_value":"hell","fieldoptions":"hell==Hell\ndunkel==Dunkel"}]', 'category' => 1, 'times_per_page' => 2, 'sortorder' => 900]);
$put('cbLayout', ['id' => 901], ['name' => 'Nur Startseite', 'columns' => '[{"reference":"main","width":"100"}]', 'template' => '[[+main]]', 'availability' => '[{"field":"template","value":"1"}]', 'settings' => '[]', 'category' => 1, 'sortorder' => 901]);
$field(900, 'image_with_title', 'Breites Bild', ['layouts' => '900', 'template' => '<img src="[[+crops.breit.url]]" width="[[+crops.breit.targetWidth]]" height="[[+crops.breit.targetHeight]]" alt="[[+title]]">', 'properties' => $image('breit:width=400,aspect=2')]);
$field(901, 'image', 'Hohes Bild', ['layouts' => '900', 'template' => '<img src="[[+crops.hoch.url]]"><img src="[[+crops.klein.url]]">', 'properties' => $image('hoch:width=100,height=300|klein:height=50')]);
$field(902, 'repeater', 'Karten', ['layouts' => '900', 'template' => '<li>[[+bild]]|[[+text]]|[[+ziel]]</li>', 'properties' => '{"wrapper_template":"<ul>[[+rows]]</ul>","max_items":"3","min_items":"0"}']);
$field(903, 'image', 'Kartenbild', ['parent' => 902, 'parent_properties' => '{"key":"bild"}', 'template' => '[[+crops.quadrat.url]]', 'properties' => $image('quadrat:width=80,aspect=1')]);
$field(904, 'textfield', 'Kartentext', ['parent' => 902, 'parent_properties' => '{"key":"text"}']);
$field(905, 'link', 'Kartenziel', ['parent' => 902, 'parent_properties' => '{"key":"ziel"}', 'template' => '[[+link]]']);
$field(906, 'layout', 'Unterlayout', ['layouts' => '900']);
$field(907, 'dropdown', 'Auswahl', ['layouts' => '900', 'template' => '[[+value]]:[[+display]]', 'properties' => '{"options":"a==Erstens\nb==Zweitens"}']);
$field(908, 'list', 'Liste', ['layouts' => '900', 'template' => '<li>[[+value]][[+items]]</li>', 'properties' => '{"wrapper_template":"<ul>[[+items]]</ul>"}']);
$field(909, 'table', 'Tabelle', ['layouts' => '900', 'template' => '<td>[[+cell]]</td>', 'properties' => '{"row_template":"<tr>[[+row]]</tr>","wrapper_template":"<table>[[+body]]</table>"}']);
$field(910, 'code', 'Code', ['layouts' => '900']);
$field(911, 'redactor', 'Text', ['layouts' => '900']);
$field(912, 'gallery', 'Galerie', ['layouts' => '900', 'template' => '<figure><img src="[[+url]]" alt="[[+title]]"><a href="[[+link]]">[[+description]]</a></figure>', 'properties' => $image('', ['wrapper_template' => '<div class="galerie">[[+images]]</div>'])]);
$field(913, 'quote', 'Zitat', ['layouts' => '900', 'template' => '<blockquote>[[+value]]<cite>[[+cite]]</cite></blockquote>']);
$field(914, 'video', 'Video', ['layouts' => '900', 'template' => '<iframe src="https://www.youtube-nocookie.com/embed/[[+value]]"></iframe>']);
$field(915, 'checkbox', 'Haken', ['layouts' => '900', 'template' => '[haken:[[+value]]:[[+checked]]]']);
$field(916, 'multi_select', 'Mehrfachauswahl', ['layouts' => '900', 'template' => '<i>[[+value]]</i>', 'properties' => '{"wrapper_template":"<b>[[+values]]</b>","options":"a==Erstens\\nb==Zweitens\\nc==Drittens"}']);
$field(917, 'heading', 'Überschrift', ['layouts' => '900', 'template' => '<[[+level]]>[[+value]]</[[+level]]>', 'properties' => '{"default_level":"h2"}']);
$field(918, 'hr', 'Linie', ['layouts' => '900', 'template' => '<hr class="linie">']);
$field(919, 'ordered_list', 'Nummeriert', ['layouts' => '900', 'template' => '<li>[[+value]][[+items]]</li>', 'properties' => '{"wrapper_template":"<ol>[[+items]]</ol>"}']);
$field(920, 'file', 'Dateien', ['layouts' => '900', 'template' => '<a href="[[+url]]">[[+title]]</a>', 'properties' => '{"wrapper_template":"[[+files]]"}']);
$field(921, 'color_picker', 'Farbe', ['layouts' => '900', 'template' => '<s style="color:[[+value]]"></s>']);
$chunk = $put(M\modChunk::class, ['name' => 'testHinweis'], ['snippet' => '<aside>[[+titel]]</aside>', 'properties' => ['titel' => ['name' => 'titel', 'desc' => '', 'type' => 'textfield', 'options' => '', 'value' => 'Vorgabe', 'lexicon' => '', 'area' => '']]]);
$field(922, 'chunk', 'Hinweis', ['layouts' => '900', 'template' => '', 'properties' => json_encode(['chunk' => $chunk->get('id')])]);
$modx->getCacheManager()->delete('', ['cache_key' => 'contentblocks']);

// gesperrter Kontext und geschützte Seite: nur für Administratoren
$put(M\modContext::class, ['key' => 'intern'], ['name' => 'Intern']);
$admin = ['principal_class' => M\modUserGroup::class, 'principal' => 1, 'authority' => 9999, 'policy' => 2];
$put(M\modAccessContext::class, ['target' => 'intern', 'principal_class' => M\modUserGroup::class, 'principal' => 1], $admin);
$page = static fn (int $id, array $values) => $put(M\modDocument::class, ['id' => $id], $values + ['context_key' => 'web', 'template' => 2, 'parent' => 0, 'published' => 1, 'alias' => 'test-' . $id, 'uri' => 'test-' . $id . '/', 'class_key' => M\modDocument::class]);
$page(900, ['pagetitle' => 'Seite im gesperrten Kontext geheimwort', 'context_key' => 'intern']);
$page(901, ['pagetitle' => 'Geschützte Seite geheimwort']);
$group = $put(M\modResourceGroup::class, ['name' => 'Nur Admins Test']);
$put(M\modResourceGroupResource::class, ['document_group' => $group->get('id'), 'document' => 901]);
$put(M\modAccessResourceGroup::class, ['target' => $group->get('id'), 'principal_class' => M\modUserGroup::class, 'principal' => 1, 'context_key' => 'mgr'], ['authority' => 9999, 'policy' => 1]);
$page(902, ['pagetitle' => 'Bereich', 'isfolder' => 1]);

// TVs am Template „Standard“ (2)
foreach ([['testText', 'text', 'Vorgabe', ''], ['testUrl', 'url', '', ''], ['testHaken', 'checkbox', 'ja', 'Ja==ja||Nein==nein'], ['testMigx', 'migx', '', '']] as $i => [$name, $type, $default, $elements]) {
    $tv = $put(M\modTemplateVar::class, ['name' => $name], ['caption' => $name, 'type' => $type, 'default_text' => $default, 'elements' => $elements, 'display' => 'default']);
    $put(M\modTemplateVarTemplate::class, ['tmplvarid' => $tv->get('id'), 'templateid' => 2], ['rank' => $i]);
}

// Redakteur ohne Recht zum Veröffentlichen
$policy = $modx->getObject(M\modAccessPolicy::class, ['name' => 'Redakteur']);
$limited = $put(M\modAccessPolicy::class, ['name' => 'Test ohne Publizieren'], ['template' => $policy->get('template'), 'parent' => 0, 'class' => '']);
$limited->set('data', array_merge((array) $policy->get('data'), ['publish_document' => false, 'unpublish_document' => false]));
$limited->save();
$autoren = $put(M\modUserGroup::class, ['name' => 'Test Autoren']);
foreach (['mgr', 'web'] as $context) {
    $put(M\modAccessContext::class, ['target' => $context, 'principal_class' => M\modUserGroup::class, 'principal' => $autoren->get('id')], ['authority' => 9999, 'policy' => $limited->get('id')]);
}
if (!$user = $modx->getObject(M\modUser::class, ['username' => 'autor'])) {
    $user = $modx->newObject(M\modUser::class, ['username' => 'autor', 'active' => true]);
    $user->set('password', bin2hex(random_bytes(12)));
    $user->addOne($modx->newObject(M\modUserProfile::class, ['fullname' => 'Test Autor', 'email' => 'autor@example.com']));
    $user->save();
    $user->joinGroup($autoren->get('id'), 1);
}

// Testbilder
$dir = MODX_ASSETS_PATH . 'uploads/bilder/';
is_dir($dir) || mkdir($dir, 0775, true);
foreach (['gross.jpg' => [1200, 800], 'hoch.png' => [400, 900], 'winzig.jpg' => [60, 40]] as $name => [$w, $h]) {
    $img = imagecreatetruecolor($w, $h);
    imagefill($img, 0, 0, imagecolorallocate($img, 200, 30, 30));
    imagefilledrectangle($img, intdiv($w, 2), 0, $w, $h, imagecolorallocate($img, 30, 30, 200)); // links rot, rechts blau
    str_ends_with($name, 'png') ? imagepng($img, $dir . $name) : imagejpeg($img, $dir . $name, 95);
}
file_put_contents($dir . 'kein-bild.jpg', 'Text');
passthru('chown -R www-data:www-data ' . escapeshellarg(MODX_ASSETS_PATH . 'uploads') . ' ' . escapeshellarg(MODX_CORE_PATH . 'cache'));
$modx->getCacheManager()->refresh();
echo "Testdaten angelegt.\n";
