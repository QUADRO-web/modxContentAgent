<?php
/**
 * ContentAgent – Upload-Seite für Einmal-Links aus request_image_upload.
 *
 * GET liefert nur die leere Seite. Das Token steht in der Adresse nach dem # und erreicht den Server
 * erst per Header, wenn die Seite den Link prüft oder eine Datei sendet.
 */

use ContentAgent\Http\Kernel;
use ContentAgent\Http\UploadEndpoint;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_once dirname(__DIR__, 3) . '/config.core.php';
    require_once MODX_CORE_PATH . 'vendor/autoload.php';
    \MODX\Revolution\modX::getLoader()->addPsr4('ContentAgent\\', MODX_CORE_PATH . 'components/contentagent/src/');
    Kernel::run(static fn ($modx, array $headers) => (new UploadEndpoint($modx))->handle(
        $headers,
        (string) ($_GET['action'] ?? ''),
        is_array($_FILES['file'] ?? null) ? $_FILES['file'] : [],
        $_COOKIE
    ));
    exit;
}

header('Content-Type: text/html; charset=utf-8');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src blob:; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
$version = static fn (string $file) => $file . '?v=' . filemtime(__DIR__ . '/' . $file);
?>
<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Bilder hochladen</title>
    <link rel="stylesheet" href="<?= $version('page.css') ?>">
    <link rel="stylesheet" href="<?= $version('upload/upload.css') ?>">
    <script src="<?= $version('upload/upload.js') ?>" defer></script>
</head>
<body>
<main>
    <header>
        <p class="site" id="site"></p>
        <h1>Bilder hochladen</h1>
        <p id="target" hidden></p>
    </header>

    <p class="notice" id="notice" role="status">Link wird geprüft …</p>

    <section id="form" hidden>
        <label class="drop" id="drop">
            <input type="file" id="input" multiple>
            <strong>Bilder hierher ziehen</strong>
            <span>oder <u>vom Gerät auswählen</u></span>
            <small id="limits"></small>
        </label>
        <ul id="list" aria-live="polite"></ul>
        <footer>
            <span id="count"></span>
            <button type="button" id="done" disabled>Fertig</button>
        </footer>
    </section>
</main>
<noscript><p>Bitte JavaScript einschalten, um Bilder hochzuladen.</p></noscript>
</body>
</html>
