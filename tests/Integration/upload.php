<?php
use ContentAgent\Model\LogEntry;
use ContentAgent\Model\Upload;

/** Bild als Datei: $type jpg, png, gif, webp */
function picture(int $w, int $h, string $type = 'jpg', bool $noise = false): string
{
    $path = tempnam(sys_get_temp_dir(), 'pic');
    $img = imagecreatetruecolor($w, $h);
    imagefilledrectangle($img, 0, 0, $w, $h, imagecolorallocate($img, 30, 120, 60));
    for ($i = 0; $noise && $i < $w * $h / 3; $i++) { imagesetpixel($img, random_int(0, $w - 1), random_int(0, $h - 1), random_int(0, 0xffffff)); }
    ['jpg' => 'imagejpeg', 'png' => 'imagepng', 'gif' => 'imagegif', 'webp' => 'imagewebp'][$type]($img, $path);

    return $path;
}
/** Anfrage der Upload-Seite. $cookies merkt sich den Browser. */
function page_call(string $link, string $action, ?string $file = null, string $name = 'bild.jpg', ?array &$cookies = null, array $headers = []): array
{
    $cookies ??= [];
    $c = curl_init('http://localhost/assets/components/contentagent/upload.php?action=' . $action);
    curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 90,
        CURLOPT_HTTPHEADER => array_merge(['X-Upload-Token: ' . explode('#', $link)[1]], $headers),
        CURLOPT_COOKIE => implode('; ', array_map(fn ($k, $v) => "$k=$v", array_keys($cookies), $cookies)),
        CURLOPT_POSTFIELDS => $file ? ['file' => new CURLFile($file, 'image/jpeg', $name)] : ['x' => 1]]);
    $r = answer($c, curl_exec($c));
    if (preg_match('/^set-cookie: (\w+)=(\w+)/im', $r['head'], $m)) { $cookies[$m[1]] = $m[2]; }

    return $r;
}

test('Upload: vom Link bis zum Zuschnitt auf der Seite', function () {
    $t = token('redakteur');
    $r = tool($t, 'request_image_upload', ['field' => 900, 'max_files' => 2]);
    ok(preg_match('~^http://localhost(:\d+)?/assets/components/contentagent/upload\.php#[\w-]{43}$~', $r['link']), $r['link']);
    same([400, 200], $r['minimum']);
    same('waiting', tool($t, 'get_upload_result', ['upload_id' => $r['upload_id']])['status']);
    same('Breites Bild', page_call($r['link'], 'status')['body']['field']);
    $name = 'Größe & Weg ' . uniqid() . '.JPG';
    $a = page_call($r['link'], 'file', picture(1200, 900), $name, $me);
    same(200, $a['status'], json_encode($a['body']));
    ok(preg_match('~^/assets/uploads/bilder/groesse[_-]und[_-]weg[_-]\w+\.jpg$~i', $a['body']['url']), $a['body']['url']);
    ok(preg_match('/HttpOnly; SameSite=Strict/', $a['head']), 'Cookie geschützt');
    same('/assets/uploads/bilder/' . str_replace('.jpg', '_1.jpg', $a['body']['name']), page_call($r['link'], 'file', picture(300, 100), $name, $me)['body']['url'], 'gleicher Name überschreibt nicht');
    same(200, page_call($r['link'], 'done', cookies: $me)['status']);

    $c = ask($t, 'tools/call', ['name' => 'get_upload_result', 'arguments' => ['upload_id' => $r['upload_id']]])['body']['result']['content'];
    $result = json_decode($c[0]['text'], true);
    same(['done', 2, 3], [$result['status'], count($result['files']), count($c)]);
    ok(isset($result['files'][1]['warning']) && !isset($result['files'][0]['warning']), 'Hinweis nur beim kleinen Bild');
    same([512, 384], array_slice(getimagesizefromstring(base64_decode($c[1]['data'])), 0, 2));

    $p = tool($t, 'create_resource', ['pagetitle' => 'Upload ' . uniqid(), 'parent' => 902, 'template' => 2, 'blocks' => [['layout' => 900, 'columns' => ['links' => [['field' => 900, 'value' => ['url' => $result['files'][0]['url'], 'title' => 'Weg']]]]]]]);
    $value = tool($t, 'get_resource', ['id' => $p['id']])['blocks'][0]['columns']['links'][0]['value'];
    same([400, 200], array_slice(filesize_of($value['crops']['breit']), 0, 2));
    $modx = as_user('quadro')->modx;
    same(2, $modx->getCount(LogEntry::class, ['tool' => 'upload', 'summary:LIKE' => '%' . pathinfo($a['body']['name'], PATHINFO_FILENAME) . '%']));
    $row = json_encode($modx->getObject(Upload::class, $r['upload_id'])->toArray()) . json_encode(array_map(fn ($l) => $l->toArray(), $modx->getCollection(LogEntry::class)));
    ok(!str_contains($row, explode('#', $r['link'])[1]) && !str_contains($row, array_values($me)[0]), 'Geheimnisse nur als Hash');
});
test('Upload: Link gilt nur einmal, nur im ersten Browser und nur 10 Minuten', function () {
    $t = token('redakteur');
    $link = fn () => tool($t, 'request_image_upload', []);
    $r = $link();
    same(200, page_call($r['link'], 'file', picture(50, 50), cookies: $me)['status']);
    $other = [];
    foreach (['status', 'file', 'done'] as $action) { same(403, page_call($r['link'], $action, picture(50, 50), cookies: $other)['status'], "fremder Browser: $action"); }
    same(1, count(page_call($r['link'], 'status', cookies: $me)['body']['files']), 'Neuladen im selben Browser geht weiter');
    same(200, page_call($r['link'], 'done', cookies: $me)['status']);
    foreach (['status', 'file'] as $action) { same(403, page_call($r['link'], $action, picture(50, 50), cookies: $me)['status'], "wiederverwendet: $action"); }

    $r = $link();
    $modx = as_user('quadro')->modx;
    $row = $modx->getObject(Upload::class, $r['upload_id']);
    ok(abs(strtotime($row->get('expireson')) - time() - 600) < 5, '10 Minuten');
    $row->set('expireson', time() - 1); $row->save();
    $e = page_call($r['link'], 'file', picture(50, 50));
    same([403, true], [$e['status'], $e['body']['closed']]);
    same('expired', tool($t, 'get_upload_result', ['upload_id' => $r['upload_id']])['status']);
    same(403, page_call('x#' . str_repeat('a', 43), 'status')['status']);
    same(403, page_call('x#', 'status')['status']);
});
test('Upload: gleichzeitige Anfragen umgehen weder Bindung noch Anzahl', function () {
    $r = tool(token('redakteur'), 'request_image_upload', ['max_files' => 1]);
    $multi = curl_multi_init();
    $pic = picture(60, 60);
    $calls = [];
    foreach (range(1, 4) as $i) {
        $calls[] = $c = curl_init('http://localhost/assets/components/contentagent/upload.php?action=file');
        curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['X-Upload-Token: ' . explode('#', $r['link'])[1]], CURLOPT_POSTFIELDS => ['file' => new CURLFile($pic, 'image/jpeg', "p$i.jpg")]]);
        curl_multi_add_handle($multi, $c);
    }
    do { curl_multi_exec($multi, $running); curl_multi_select($multi); } while ($running);
    $codes = array_map(fn ($c) => curl_getinfo($c, CURLINFO_RESPONSE_CODE), $calls);
    sort($codes);
    same([200, 403, 403, 403], $codes);
});
test('Upload: falsche, gefährliche und zu große Dateien werden abgelehnt', function () {
    $r = tool(token('redakteur'), 'request_image_upload', []);
    $file = function (string $content) { $p = tempnam(sys_get_temp_dir(), 'bad'); file_put_contents($p, $content); return $p; };
    $before = glob(MODX_ASSETS_PATH . 'uploads/bilder/*');
    $bad = [
        'PHP als JPG' => [$file('<?php echo 1;'), 'a.jpg'], 'SVG' => [$file('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>'), 'a.svg'],
        'HTML' => [$file('<html><script>1</script></html>'), 'a.png'], 'leer' => [$file(''), 'a.jpg'], 'PDF' => [$file("%PDF-1.4\n"), 'a.jpg'],
        'nur GIF-Kopf mit PHP' => [$file('GIF89a<?php echo 1;'), 'a.gif'],
    ];
    foreach ($bad as $what => [$path, $name]) {
        $e = page_call($r['link'], 'file', $path, $name, $me);
        same(422, $e['status'], $what . ': ' . json_encode($e['body'], 256));
    }
    $big = picture(10, 10); file_put_contents($big, str_repeat('x', 11 * 1024 * 1024), FILE_APPEND);
    ok(str_contains(page_call($r['link'], 'file', $big, 'a.jpg', $me)['body']['message'], 'zu groß'), 'zu groß');
    file_put_contents($big, str_repeat('x', 45 * 1024 * 1024));
    same(422, page_call($r['link'], 'file', $big, 'a.jpg', $me)['status'], 'größer als post_max_size');
    same(422, page_call($r['link'], 'file', null, cookies: $me)['status'], 'ohne Datei');
    same($before, glob(MODX_ASSETS_PATH . 'uploads/bilder/*'), 'nichts gespeichert');
    // der Inhalt bestimmt die Endung, Pfade im Namen zählen nicht
    $ok = page_call($r['link'], 'file', picture(20, 20, 'png'), '../../core/evil.php.jpg', $me);
    ok(preg_match('~^/assets/uploads/bilder/evilphp(_\d+)?\.png$~', $ok['body']['url'] ?? ''), json_encode($ok['body']));
});
test('Upload: Versteckter Code in echten Bildern überlebt nicht', function () {
    $r = tool(token('redakteur'), 'request_image_upload', []);
    $p = picture(40, 40); file_put_contents($p, '<?php echo "boese"; ?>', FILE_APPEND);
    $u = page_call($r['link'], 'file', $p)['body']['url'];
    ok(!str_contains(file_get_contents(MODX_BASE_PATH . ltrim($u, '/')), 'boese'), 'angehängter Code entfernt');
});
test('Upload: große Bilder werden verkleinert, Feldregeln gelten', function () {
    $t = token('redakteur');
    $r = tool($t, 'request_image_upload', ['field' => 41]);
    same(['jpg', 'png', 'gif'], $r['types']);
    same([2500, 2500], $r['minimum']);
    $u = page_call($r['link'], 'file', picture(6000, 4000), cookies: $me)['body'];
    same([4096, 2731], [$u['width'] ?? $u, $u['height'] ?? 0], 'Grenze von ContentBlocks');
    same(422, page_call($r['link'], 'file', picture(50, 50, 'webp'), 'a.webp', $me)['status'], 'WebP in diesem Feld nicht erlaubt');
    $r = tool($t, 'request_image_upload', []);
    same(200, page_call($r['link'], 'file', picture(50, 50, 'webp'), 'a.webp', $me2)['status']);
    same(422, page_call($r['link'], 'file', picture(5100, 20, 'webp'), 'a.webp', $me2)['status']);
    $huge = picture(10, 10, 'gif'); // nur der Kopf behauptet 12000 × 9000 px
    file_put_contents($huge, substr_replace(file_get_contents($huge), pack('vv', 12000, 9000), 6, 4));
    $e = page_call($r['link'], 'file', $huge, 'riesig.gif', $me2);
    ok($e['status'] === 422 && str_contains($e['body']['message'], 'Arbeitsspeicher'), json_encode($e));
});
test('Upload: hochkant fotografierte Handybilder stehen richtig', function () {
    $jpg = picture(80, 60);
    // EXIF-Block mit Orientation = 6 (um 90 Grad gedreht) hinter den JPEG-Anfang setzen
    $tiff = "II*\0" . pack('V', 8) . pack('v', 1) . pack('vvVvv', 0x0112, 3, 1, 6, 0) . pack('V', 0);
    $exif = "\xFF\xE1" . pack('n', strlen($tiff) + 8) . "Exif\0\0" . $tiff;
    file_put_contents($jpg, substr_replace(file_get_contents($jpg), $exif, 2, 0));
    $r = tool(token('redakteur'), 'request_image_upload', []);
    $u = page_call($r['link'], 'file', $jpg)['body'];
    same([60, 80], [$u['width'], $u['height']]);
});
test('Upload: Rechte, Ziel und fremde Uploads', function () {
    $t = token('redakteur');
    $bad = fn (array $in, string $error) => same($error, tool($t, 'request_image_upload', $in, true)['error'], json_encode($in));
    $bad(['field' => 911], 'invalid_input');
    $bad(['field' => 12345], 'invalid_input');
    $bad(['folder' => '../core'], 'invalid_input');
    $bad(['folder' => 'gibtsnicht'], 'not_found');
    $bad(['folder' => 'bilder', 'field' => 900], 'invalid_input');
    $bad(['resource' => 901], 'not_found');
    @mkdir(MODX_ASSETS_PATH . 'uploads/bilder/team', 0775);
    $r = tool($t, 'request_image_upload', ['folder' => 'bilder/team']);
    ok(str_starts_with(page_call($r['link'], 'file', picture(30, 30))['body']['url'], '/assets/uploads/bilder/team/'), 'Unterordner');
    same('not_found', tool(token('quadro'), 'get_upload_result', ['upload_id' => $r['upload_id']], true)['error']);
    // Recht nachträglich entzogen: der Link gilt sofort nicht mehr
    $r = tool($t, 'request_image_upload', []);
    $modx = as_user('quadro')->modx;
    $modx->exec("UPDATE modx_users SET active = 0 WHERE username = 'redakteur'");
    try { same(403, page_call($r['link'], 'file', picture(30, 30))['status'], 'inaktiver Benutzer'); } finally { $modx->exec("UPDATE modx_users SET active = 1 WHERE username = 'redakteur'"); }
});
test('Upload: Seite ist abgesichert und verrät nichts', function () {
    $c = curl_init('http://localhost/assets/components/contentagent/upload.php');
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true]);
    $raw = curl_exec($c);
    foreach (["default-src 'none'", "frame-ancestors 'none'", 'no-referrer', 'noindex'] as $header) { ok(str_contains($raw, $header), $header); }
    ok(!preg_match('/^set-cookie/im', $raw) && !str_contains($raw, 'Kickstart'), 'keine Angaben ohne Token');
});
test('Bilder: list_media liefert Vorschauen nur auf Wunsch', function () {
    $t = token('redakteur');
    $call = fn (array $a) => ask($t, 'tools/call', ['name' => 'list_media', 'arguments' => $a])['body']['result']['content'];
    same(1, count($call(['folder' => 'bilder'])));
    $c = $call(['folder' => 'bilder', 'previews' => true]);
    $images = json_decode($c[0]['text'], true)['images'];
    ok(count($images) <= 10 && count($c) - 1 === count(array_filter(array_column($images, 'preview'))), 'Vorschauen zugeordnet');
    same('image/jpeg', $c[1]['mimeType']);
});
