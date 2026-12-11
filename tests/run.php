<?php

/**
 * Тесты плагина catalog: php tests/run.php [path/to/core]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$pluginRoot = dirname(__DIR__);
$corePath = $argv[1] ?? getenv('MOTORCHK_CORE') ?: '';
if ($corePath === '') {
    $guess = dirname($pluginRoot, 3) . '/core';
    $corePath = is_dir($guess) ? $guess : '';
}
$corePath = rtrim((string) $corePath, '/');
if ($corePath === '' || !is_file($corePath . '/includes/PluginManager.php')) {
    fwrite(STDERR, "Укажите путь к ядру: php tests/run.php /path/to/core\n");
    exit(1);
}
if (!is_file($corePath . '/vendor/autoload.php')) {
    fwrite(STDERR, "В ядре нет vendor/autoload.php (composer install)\n");
    exit(1);
}

require_once $corePath . '/vendor/autoload.php';
spl_autoload_register(static function (string $class) use ($corePath): void {
    $file = $corePath . '/includes/' . $class . '.php';
    if (is_file($file)) {
        require $file;
    }
});

ob_start();
Env::set('APP_SECRET', 'catalog-test-secret');
$failures = 0;
$passed = 0;

function out(string $t): void { fwrite(STDOUT, $t); }
function check(bool $ok, string $name, string $details = ''): void
{
    global $failures, $passed;
    if ($ok) { $passed++; out("  ok   {$name}\n"); return; }
    $failures++; out("  FAIL {$name}" . ($details !== '' ? " — {$details}" : '') . "\n");
}

function rm(string $path): void
{
    if (is_link($path) || is_file($path)) { unlink($path); return; }
    if (!is_dir($path)) return;
    foreach (scandir($path) ?: [] as $item) {
        if ($item !== '.' && $item !== '..') rm($path . '/' . $item);
    }
    rmdir($path);
}

function copyTree(string $src, string $dst): void
{
    if (!is_dir($dst)) mkdir($dst, 0775, true);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $item) {
        $target = $dst . '/' . $it->getSubPathName();
        if ($item->isDir()) {
            if (!is_dir($target)) mkdir($target, 0775, true);
        } else {
            $parent = dirname($target);
            if (!is_dir($parent)) mkdir($parent, 0775, true);
            copy($item->getPathname(), $target);
        }
    }
}

/**
 * @return array{0:int,1:string}
 */
function capture(callable $fn, string $method = 'GET', array $post = [], array $files = []): array
{
    $_SERVER['REQUEST_METHOD'] = strtoupper($method);
    $_SERVER['HTTP_HOST'] = 'catalog.test';
    $_SERVER['HTTP_ACCEPT'] = $GLOBALS['test_accept'] ?? 'application/json';
    $_POST = $post;
    $_GET = [];
    $_FILES = $files;
    http_response_code(200);
    ob_start();
    try { $fn(); } finally { $body = (string) ob_get_clean(); }
    return [http_response_code(), $body];
}

out("catalog tests (core " . Version::current() . ")\n");

if (version_compare(Version::current(), '0.8.5', '<')) {
    fwrite(STDERR, "Нужно ядро >= 0.8.5\n");
    exit(1);
}

$site = sys_get_temp_dir() . '/motorchk-catalog-' . bin2hex(random_bytes(4));
rm($site);
mkdir($site, 0775, true);

try {
    copyTree($corePath . '/skeleton/content', $site . '/content');
    copyTree($corePath . '/skeleton/themes', $site . '/themes');
    if (is_dir($corePath . '/skeleton/config')) {
        copyTree($corePath . '/skeleton/config', $site . '/config');
    }
    mkdir($site . '/cache', 0775, true);
    mkdir($site . '/media', 0775, true);
    mkdir($site . '/plugins', 0775, true);
    mkdir($site . '/plugins-data', 0775, true);
    file_put_contents($site . '/cache/update-check.json', '{"checked_at":"2099-01-01T00:00:00+00:00"}');

    // install plugin copy
    copyTree($pluginRoot, $site . '/plugins/catalog');
    // drop tests from installed copy noise — ok to keep

    $config = [
        'site_path' => $site,
        'core_path' => $corePath,
        'base_path' => $site,
        'content_path' => $site . '/content',
        'cache_path' => $site . '/cache',
        'themes_path' => $site . '/themes',
        'forms_path' => $site . '/content/forms',
        'submissions_path' => $site . '/submissions',
        'admin_templates_path' => $corePath . '/admin-panel/templates',
        'plugins_path' => $site . '/plugins',
        'plugin_data_path' => $site . '/plugins-data',
        'media_path' => $site . '/media',
        'installed' => true,
    ];

    $plugins = new PluginManager($config);
    $info = $plugins->discover()['catalog'] ?? null;
    check(($info['status'] ?? '') === 'ok', 'plugin discovers', json_encode($info['errors'] ?? [], JSON_UNESCAPED_UNICODE));
    check(!empty($info['page_fields']), 'page_fields flag');

    $ctx = $plugins->boot('catalog');
    check($ctx instanceof PluginContext, 'boot catalog');
    check(is_file($site . '/plugins-data/catalog/settings.json'), 'install wrote settings');

    // configure section + customizer field
    $settings = new Catalog\Settings($ctx);
    $settings->save([
        'image' => ['large' => 200, 'small' => 100, 'quality' => 80],
        'sections' => [
            'catalog/widgets' => [
                'label' => ['ru' => 'Виджеты', 'en' => 'Widgets'],
                'template' => 'default',
                'media_dir' => 'products/widgets',
                'fields' => [
                    ['key' => 'product_url', 'type' => 'url', 'label' => ['ru' => 'Ссылка на товар', 'en' => 'Product link']],
                ],
            ],
        ],
    ]);

    // recreate manager so boot re-registers fields from new settings
    $plugins = new PluginManager($config);
    $ctx = $plugins->boot('catalog');
    $fields = $plugins->pageFieldsFor(['template' => 'default', 'parent' => 'catalog/widgets'], 'catalog/widgets/item-a');
    $keys = array_map(static fn($f) => $f['key'], $fields);
    check(in_array('product_url', $keys, true), 'product_url field registered for section child');

    // seed pages with legacy images/group/order
    $writer = $ctx->pages();
    $cache = new Cache($site . '/cache');
    $renderer = new MarkdownRenderer();
    $loader = new PageLoader($config, $cache, $renderer);
    $writer->create('Каталог', 'catalog', null, 'default');
    $writer->create('Виджеты', 'widgets', 'catalog', 'default');

    $itemA = $writer->create('Item A', 'item-a', 'catalog/widgets', 'default');
    $writer->updateMeta($itemA, [
        'images' => ['products/widgets/item-a-1.webp', 'products/widgets/item-a-2.webp'],
        'group' => 1,
        'order' => 20,
        'product_url' => '/products/item-a',
        'published' => true,
    ]);
    $itemB = $writer->create('Item B', 'item-b', 'catalog/widgets', 'default');
    $writer->updateMeta($itemB, [
        'group' => 1,
        'order' => 10,
        'published' => true,
    ]);

    $gallery = new Catalog\Gallery($ctx, $settings);
    $list = $gallery->listForPage($loader->loadBySlug($itemA, false)['front_matter']);
    check(count($list) === 2, 'reads existing images without migration');
    check($list[0]['path'] === 'products/widgets/item-a-1.webp', 'preserves image order');

    $gallery->setPrimary($itemA, 'products/widgets/item-a-2.webp');
    $fm = $loader->loadBySlug($itemA, false)['front_matter'];
    check(($fm['images'][0] ?? '') === 'products/widgets/item-a-2.webp', 'set primary');
    check(!array_key_exists('image', $fm) || $fm['image'] === null, 'clears legacy image key');

    $gallery->reorder($itemA, ['products/widgets/item-a-1.webp', 'products/widgets/item-a-2.webp']);
    $fm = $loader->loadBySlug($itemA, false)['front_matter'];
    check(($fm['images'][0] ?? '') === 'products/widgets/item-a-1.webp', 'reorder');

    // upload via ImageMagick/GD if available
    $caps = Catalog\ImageProcessor::capabilities();
    check($caps !== null, 'image processor available', Catalog\ImageProcessor::unavailableMessage());
    if ($caps !== null) {
        $src = $site . '/tmp-src.png';
        if (extension_loaded('gd') && function_exists('imagepng')) {
            $im = imagecreatetruecolor(64, 64);
            $red = imagecolorallocate($im, 255, 0, 0);
            imagefilledrectangle($im, 0, 0, 63, 63, $red);
            imagepng($im, $src);
        } else {
            $code = 0;
            exec('magick -size 64x64 xc:red ' . escapeshellarg($src) . ' 2>&1', $out, $code);
            if ($code !== 0 || !is_file($src)) {
                exec('convert -size 64x64 xc:red ' . escapeshellarg($src) . ' 2>&1', $out, $code);
            }
        }
        check(is_file($src), 'fixture image created');
        $item = $gallery->upload($itemA, [
            'name' => 't.png',
            'type' => 'image/png',
            'tmp_name' => $src,
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($src),
        ], 'products/widgets');
        check(str_ends_with($item['path'], '.webp'), 'upload writes webp path');
        check(is_file($site . '/media/' . $item['path']), 'large webp exists');
        check(is_file($site . '/media/' . Catalog\Gallery::thumbPath($item['path'])), 'sm webp exists');
    }

    // подгонка под квадрат дополнением прозрачными полями (не обрезкой): 200×100 → квадрат, поля сверху/снизу прозрачные, фото целиком
    if ($caps !== null) {
        $wide = $site . '/tmp-wide.png';
        $mk = imagecreatetruecolor(200, 100);
        imagealphablending($mk, false);
        imagesavealpha($mk, true);
        imagefilledrectangle($mk, 0, 0, 199, 99, imagecolorallocatealpha($mk, 255, 0, 0, 0));
        // прозрачная «дырка» в самом исходнике — должна остаться прозрачной
        imagefilledrectangle($mk, 90, 40, 109, 59, imagecolorallocatealpha($mk, 0, 0, 0, 127));
        imagepng($mk, $wide);
        $padDir = $site . '/pad-out';
        $alphaAt = static function (string $file, float $fx, float $fy): array {
            $im = imagecreatefromwebp($file);
            $c = imagecolorat($im, (int) round($fx * (imagesx($im) - 1)), (int) round($fy * (imagesy($im) - 1)));

            return [imagesx($im), imagesy($im), ($c >> 16) & 255, ($c >> 8) & 255, $c & 255, ($c >> 24) & 127];
        };
        $checkPad = static function (string $label, array $paths) use ($alphaAt): void {
            foreach (['large' => 400, 'small' => 100] as $kind => $size) {
                $corner = $alphaAt($paths[$kind], 0.01, 0.01);
                $topMid = $alphaAt($paths[$kind], 0.5, 0.02);
                $bottomMid = $alphaAt($paths[$kind], 0.5, 0.98);
                $leftEdge = $alphaAt($paths[$kind], 0.01, 0.5);
                $rightEdge = $alphaAt($paths[$kind], 0.99, 0.5);
                $inPic = $alphaAt($paths[$kind], 0.25, 0.5);
                $hole = $alphaAt($paths[$kind], 0.5, 0.5);
                check($corner[0] === $size && $corner[1] === $size, "$label $kind: кадр квадратный {$size}×{$size}", $corner[0] . 'x' . $corner[1]);
                check($corner[5] === 127 && $topMid[5] === 127 && $bottomMid[5] === 127, "$label $kind: поля сверху и снизу полностью прозрачные (alpha 127)", json_encode([$corner, $topMid, $bottomMid]));
                check($leftEdge[5] === 0 && $rightEdge[5] === 0 && $leftEdge[2] > 240 && $rightEdge[2] > 240 && $leftEdge[3] < 15 && $rightEdge[3] < 15,
                    "$label $kind: левый и правый края — само фото (ничего не обрезано)", json_encode([$leftEdge, $rightEdge]));
                check($inPic[5] === 0 && $inPic[2] > 240 && $inPic[3] < 15, "$label $kind: внутри фото непрозрачный красный", json_encode($inPic));
                check($hole[5] >= 120, "$label $kind: прозрачность исходника сохранена", json_encode($hole));
            }
        };
        $checkPad('по умолчанию (' . $caps['driver'] . ')', Catalog\ImageProcessor::convertToWebpPair($wide, $padDir, 'wide', ['large' => 400, 'small' => 100, 'quality' => 90]));
        $magick = null;
        foreach (['magick', 'convert'] as $bin) {
            $o = [];
            $rc = 0;
            exec('command -v ' . $bin . ' 2>/dev/null', $o, $rc);
            if ($rc === 0 && isset($o[0])) {
                $magick = $o[0];
                break;
            }
        }
        if ($magick !== null && $caps['driver'] === 'gd') {
            $m = new ReflectionMethod(Catalog\ImageProcessor::class, 'magickFitSquareWebp');
            if (!is_dir($padDir)) {
                mkdir($padDir, 0775, true);
            }
            $mp = ['large' => $padDir . '/magick.webp', 'small' => $padDir . '/magick-sm.webp'];
            $m->invoke(null, $magick, $wide, $mp['large'], 400, 90);
            $m->invoke(null, $magick, $wide, $mp['small'], 100, 90);
            $checkPad('ImageMagick', $mp);
        }
    }

    // section board layout
    $board = new Catalog\SectionBoard($ctx);
    $rows = $board->rows('catalog/widgets');
    check($rows !== [], 'board rows from group/order');
    $board->applyLayout('catalog/widgets', [
        [$itemB],
        [$itemA],
    ]);
    $fm1 = $loader->loadBySlug($itemA, false)['front_matter'];
    $fm2 = $loader->loadBySlug($itemB, false)['front_matter'];
    check((int) $fm2['group'] === 0 && (int) $fm1['group'] === 1, 'layout moves between rows');

    $created = $board->createPage('catalog/widgets', 'Test Item', 'test-item', 'default', 1);
    check($created === 'catalog/widgets/test-item', 'create page in section');
    $cfm = $loader->loadBySlug($created, false)['front_matter'];
    check(($cfm['parent'] ?? null) === 'catalog/widgets', 'create sets parent');
    check(empty($cfm['published']), 'create unpublished');

    $board->setPublished($created, true);
    check(!empty($loader->loadBySlug($created, false)['front_matter']['published']), 'publish toggle');

    // удаление из галереи: файлы удаляются, только если больше нигде не используются
    if ($caps !== null) {
        $fixture = $site . '/tmp-src.png';
        $up = static function () use ($gallery, $itemA, $fixture): string {
            return $gallery->upload($itemA, [
                'name' => 't.png', 'type' => 'image/png', 'tmp_name' => $fixture,
                'error' => UPLOAD_ERR_OK, 'size' => filesize($fixture),
            ], 'products/widgets')['path'];
        };
        $free = $up();      // нигде больше не упоминается
        $bySm = $up();      // -sm — обложка другой страницы (image:)
        $byBody = $up();    // в тексте перевода (.en.md) как /media/…
        $writer->updateMeta($itemB, ['image' => '/media/' . Catalog\Gallery::thumbPath($bySm)]);
        file_put_contents(
            $site . '/content/catalog/widgets/item-c.en.md',
            "---\ntitle: Item C\n---\n\n![pic](/media/{$byBody}) and media/products/widgets/item-a-999.webp\n"
        );
        $usage = $gallery->usage([$free, $bySm, $byBody]);
        check($usage[$free] === ['catalog/widgets/item-a'], 'usage: пока в галерее — только своя страница', json_encode($usage[$free], JSON_UNESCAPED_UNICODE));
        check(in_array('catalog/widgets/item-b', $usage[$bySm], true), 'usage: -sm в image: другой страницы', json_encode($usage[$bySm], JSON_UNESCAPED_UNICODE));
        check($usage[$byBody] === ['catalog/widgets/item-a', 'catalog/widgets/item-c (en)'], 'usage: /media/… в тексте перевода', json_encode($usage[$byBody], JSON_UNESCAPED_UNICODE));
        check(Catalog\Gallery::pageLabel('a/b.md') === 'a/b' && Catalog\Gallery::pageLabel('a/b.en.md') === 'a/b (en)', 'pageLabel');

        $report = $gallery->remove($itemA, [$free, '/media/' . $bySm, $byBody]);
        $afterPaths = array_column($gallery->listForPage($loader->loadBySlug($itemA, false)['front_matter']), 'path');
        check(!array_intersect([$free, $bySm, $byBody], $afterPaths), 'remove убирает все выбранные из images');
        check($report['removed'] === [$free, $bySm, $byBody], 'remove: removed по порядку, /media/ нормализуется', json_encode($report['removed']));
        check($report['deleted'] === [$free], 'remove: удалён только неиспользуемый', json_encode($report['deleted']));
        check(!is_file($site . '/media/' . $free) && !is_file($site . '/media/' . Catalog\Gallery::thumbPath($free)), 'неиспользуемый: большой и -sm удалены с диска');
        check(is_file($site . '/media/' . $bySm) && is_file($site . '/media/' . Catalog\Gallery::thumbPath($bySm)), 'используемый через -sm: оба файла остались');
        check(is_file($site . '/media/' . $byBody), 'используемый в тексте: файл остался');
        check(($report['kept'][$bySm] ?? []) === ['catalog/widgets/item-b'] && ($report['kept'][$byBody] ?? []) === ['catalog/widgets/item-c (en)'], 'kept: страницы, где файл нужен', json_encode($report['kept'], JSON_UNESCAPED_UNICODE));
        $msg = Catalog\Admin::deleteMessage($report);
        check(str_contains($msg, 'Удалено из галереи: 3 фото') && str_contains($msg, 'catalog/widgets/item-b') && str_contains($msg, 'item-c (en)'), 'сообщение называет страницы', $msg);

        $threw = false;
        try { $gallery->remove($itemA, ['products/widgets/nope.webp']); } catch (InvalidArgumentException) { $threw = true; }
        check($threw, 'remove: путь не из галереи → ошибка');
        $threw = false;
        try { $gallery->remove($itemA, ['../etc/passwd']); } catch (InvalidArgumentException) { $threw = true; }
        check($threw, 'remove: небезопасный путь → ошибка');
        $threw = false;
        try { $gallery->remove($itemA, []); } catch (InvalidArgumentException) { $threw = true; }
        check($threw, 'remove: пустой выбор → ошибка');
        $routeFree = $up();
        $routeKeep = $up();
        $writer->updateMeta($itemB, ['images' => [$routeKeep]]);
    }

    // панель галереи: флажки и массовое удаление, без кнопки «Сделать главным»
    $panelHtml = (new Catalog\Admin($ctx, $settings, $gallery, new Catalog\SectionBoard($ctx)))->galleryPanel($loader->loadBySlug($itemA, false));
    check(str_contains($panelHtml, 'data-catalog-pick') && str_contains($panelHtml, 'Удалить выбранные') && str_contains($panelHtml, 'Снять выбор'), 'панель: флажки и «Удалить выбранные»');
    check(!str_contains($panelHtml, 'data-catalog-primary') && !str_contains($panelHtml, 'Сделать главным') && !str_contains($panelHtml, 'data-catalog-delete"'), 'панель: без ★ и × на фото');
    $adminJs = (string) preg_replace('#^\s*//.*$#m', '', (string) file_get_contents($pluginRoot . '/assets/admin.js'));
    check(!preg_match('/(?<![\w.])confirm\(/', $adminJs) && str_contains($adminJs, 'Motorchk.confirm'), 'admin.js: подтверждение через Motorchk.confirm с откатом');

    // admin route smoke
    if (session_status() !== PHP_SESSION_ACTIVE) {
        @session_start();
    }
    $_SESSION['admin_authenticated'] = true;
    $token = Csrf::token();
    [$st, $body] = capture(static function () use ($config): void {
        (new AdminRouter($config))->dispatchAdmin('/admin-panel/plugins/catalog/');
    });
    check($st === 200, 'admin index', (string) $st);
    check(str_contains($body, 'catalog/widgets') || str_contains($body, 'Виджеты'), 'admin lists section');

    [$st] = capture(static function () use ($config): void {
        (new AdminRouter($config))->dispatchAdmin('/admin-panel/plugins/catalog/sections/catalog/widgets');
    });
    check($st === 200, 'admin section board');

    // CSRF on mutating route
    [$st, $body] = capture(static function () use ($config): void {
        (new AdminRouter($config))->dispatchAdmin('/admin-panel/plugins/catalog/sections/catalog/widgets/layout');
    }, 'POST', ['layout' => json_encode([[$itemA]])]);
    check($st === 403, 'layout without csrf → 403');

    [$st, $body] = capture(static function () use ($config): void {
        (new AdminRouter($config))->dispatchAdmin('/admin-panel/plugins/catalog/sections/catalog/widgets/layout');
    }, 'POST', ['_csrf' => $token, 'layout' => json_encode([[$itemA], [$itemB]])]);
    check($st === 200, 'layout with csrf');
    $json = json_decode($body, true);
    check(!empty($json['ok']), 'layout json ok');

    // массовое удаление через маршрут: paths[]
    if ($caps !== null) {
        $deleteUrl = '/admin-panel/plugins/catalog/gallery/' . $itemA . '/delete';
        [$st] = capture(static function () use ($config, $deleteUrl): void {
            (new AdminRouter($config))->dispatchAdmin($deleteUrl);
        }, 'POST', ['paths' => [$routeFree]]);
        check($st === 403, 'gallery delete без csrf → 403');
        [$st, $body] = capture(static function () use ($config, $deleteUrl): void {
            (new AdminRouter($config))->dispatchAdmin($deleteUrl);
        }, 'POST', ['_csrf' => $token, 'paths' => [$routeFree, $routeKeep]]);
        $json = json_decode($body, true);
        check($st === 200 && !empty($json['ok']), 'gallery delete paths[] → 200', $body);
        check(($json['deleted'] ?? null) === [$routeFree], 'маршрут: удалён свободный файл', $body);
        check(isset($json['kept'][$routeKeep]) && str_contains((string) ($json['message'] ?? ''), 'item-b'), 'маршрут: используемый оставлен, страница в message', $body);
        check(!is_file($site . '/media/' . $routeFree) && is_file($site . '/media/' . $routeKeep), 'маршрут: файлы на диске');
        check(!in_array($routeFree, array_column($json['images'] ?? [], 'path'), true), 'маршрут: images без удалённых');
    }

    // создание страницы в разделе: адрес возврата без %2F (Apache отвечает на него 404)
    $backUrl = Catalog\Admin::sectionUrl($ctx, 'catalog/widgets', '?created=' . rawurlencode('catalog/widgets/via-form'));
    check(
        $backUrl === '/admin-panel/plugins/catalog/sections/catalog/widgets?created=catalog%2Fwidgets%2Fvia-form',
        'создание: адрес возврата — «/» в пути раздела не кодируется',
        $backUrl
    );
    check(!str_contains(explode('?', $backUrl)[0], '%2F'), 'создание: в пути нет %2F');
    check(
        Catalog\Admin::sectionUrl($ctx, '/catalog/a b/') === '/admin-panel/plugins/catalog/sections/catalog/a%20b',
        'sectionUrl: сегменты кодируются по отдельности, края обрезаются'
    );
    $GLOBALS['test_accept'] = 'text/html';
    [$st] = capture(static function () use ($config): void {
        (new AdminRouter($config))->dispatchAdmin('/admin-panel/plugins/catalog/sections/catalog/widgets/create');
    }, 'POST', ['_csrf' => $token, 'title' => 'Via Form', 'leaf_slug' => 'via-form', 'group' => '0']);
    unset($GLOBALS['test_accept']);
    check($st === 302, 'создание через форму → редирект 302', (string) $st);
    check(is_file($site . '/content/catalog/widgets/via-form.md'), 'создание через форму: страница создана');
    [$st, $body] = capture(static function () use ($config): void {
        $_GET = ['created' => 'catalog/widgets/via-form'];
        (new AdminRouter($config))->dispatchAdmin('/admin-panel/plugins/catalog/sections/catalog/widgets');
    });
    check($st === 200, 'доска после создания → 200');

    // ---- 0.2.0: адрес (slug), копия изделия, серии и заголовки рядов ----
    $html = (string) file_get_contents($pluginRoot . '/templates/admin.php');
    check(str_contains($html, 'Адрес (slug)') && !str_contains($html, 'Часть адреса') && str_contains($html, 'Slugifier::LEAF_HINT'), 'форма создания: «Адрес (slug)» и подсказка ядра');
    $err = '';
    try { $board->createPage('catalog/widgets', 'X', 'bad_slug', 'default', 0); } catch (\Throwable $e) { $err = $e->getMessage(); }
    check($err === 'Некорректный адрес', 'создание: «Некорректный адрес»', $err);

    // страница раздела с переводом — для rows
    file_put_contents($site . '/content/catalog/widgets.en.md', "---\ntitle: Widgets\n---\n\nEN\n");
    $w = $site . '/content/catalog/widgets';
    // оригинал для копии: фото, картинка карточки, og, поле, перевод
    $src = $writer->create('Pad P6', 'p6', 'catalog/widgets', 'default');
    $writer->updateMeta($src, ['images' => ['products/widgets/p6-1.webp'], 'image' => '/media/products/widgets/p6-1-sm.webp', 'og_image' => '/media/x.webp', 'customizer' => '/customizer/pads/blix', 'product_url' => '/p6', 'group' => 0, 'order' => 0, 'published' => true]);
    file_put_contents($w . '/p6.en.md', "---\ntitle: Pad P6 EN\nimages:\n  - products/widgets/p6-1.webp\n---\n\nEnglish body\n");
    $before = $board->rows('catalog/widgets');
    $max0 = -10;
    foreach ($before as $r) { if ((int) $r['group'] === 0) { foreach ($r['pages'] as $pg) { $max0 = max($max0, (int) ($loader->loadBySlug($pg['slug'], false)['front_matter']['order'] ?? 0)); } } }
    $clone = $board->clonePage('catalog/widgets', $src, 'Pad P7', 'p7', 'Pad P7 EN');
    check($clone === 'catalog/widgets/p7', 'копия: адрес', $clone);
    $cf = $loader->loadBySlug($clone, false)['front_matter'];
    check(empty($cf['published']) && ($cf['title'] ?? '') === 'Pad P7', 'копия: черновик с новым заголовком');
    check(!array_key_exists('images', $cf) && !array_key_exists('image', $cf) && !array_key_exists('og_image', $cf), 'копия: фото, image и og_image не копируются', json_encode($cf, JSON_UNESCAPED_UNICODE));
    check(($cf['customizer'] ?? '') === '/customizer/pads/blix' && ($cf['product_url'] ?? '') === '/p6', 'копия: поля (customizer) копируются');
    check((int) $cf['group'] === 0 && (int) $cf['order'] === $max0 + 10, 'копия: в конце ряда оригинала', ($cf['order'] ?? '') . ' / ' . $max0);
    $cenRaw = (string) file_get_contents($w . '/p7.en.md');
    $cen = $renderer->parse($cenRaw)['front_matter'];
    check(($cen['title'] ?? '') === 'Pad P7 EN' && !array_key_exists('images', $cen) && str_contains($cenRaw, 'English body'), 'копия: перевод с заголовком EN, без фото, с текстом');
    $err = '';
    try { $board->clonePage('catalog/widgets', $src, 'Again', 'p7', ''); } catch (\Throwable $e) { $err = $e->getMessage(); }
    check($err === 'Адрес уже занят', 'копия: занятый адрес', $err);
    file_put_contents($w . '/only-en.en.md', "---\ntitle: Only EN\n---\n");
    $err = '';
    try { $board->clonePage('catalog/widgets', $src, 'X', 'only-en', ''); } catch (\Throwable $e) { $err = $e->getMessage(); }
    check($err === 'Адрес уже занят' && !is_file($w . '/only-en.md'), 'копия: адрес занят и только переводом', $err);
    $err = '';
    try { $board->clonePage('catalog/widgets', 'catalog', 'X', 'zz', ''); } catch (\Throwable $e) { $err = $e->getMessage(); }
    check($err === 'Страница не из этого раздела', 'копия: только изделия раздела', $err);

    // маршрут копии
    [$st, $body] = capture(static function () use ($config): void {
        (new AdminRouter($config))->dispatchAdmin('/admin-panel/plugins/catalog/sections/catalog/widgets/clone');
    }, 'POST', ['source' => $src, 'title' => 'P8', 'leaf_slug' => 'p8']);
    check($st === 403, 'копия без csrf → 403');
    [$st, $body] = capture(static function () use ($config): void {
        (new AdminRouter($config))->dispatchAdmin('/admin-panel/plugins/catalog/sections/catalog/widgets/clone');
    }, 'POST', ['_csrf' => $token, 'source' => $src, 'title' => 'P8', 'leaf_slug' => 'p8', 'title_en' => '']);
    $json = json_decode($body, true);
    check($st === 200 && ($json['slug'] ?? '') === 'catalog/widgets/p8' && ($json['edit_url'] ?? '') === '/admin-panel/pages/catalog/widgets/p8'
        && ($json['board_url'] ?? '') === '/admin-panel/plugins/catalog/sections/catalog/widgets?created=catalog%2Fwidgets%2Fp8', 'маршрут копии → JSON с адресами', $body);
    check(($renderer->parse((string) file_get_contents($w . '/p8.en.md'))['front_matter']['title'] ?? '') === 'Pad P6 EN', 'маршрут копии: пустой EN — заголовок перевода как у оригинала');
    [$st, $body] = capture(static function () use ($config): void {
        (new AdminRouter($config))->dispatchAdmin('/admin-panel/plugins/catalog/sections/catalog/widgets/clone');
    }, 'POST', ['_csrf' => $token, 'source' => $src, 'title' => 'P8', 'leaf_slug' => 'p8']);
    $json = json_decode($body, true);
    check($st === 422 && ($json['error'] ?? '') === 'Адрес уже занят', 'маршрут копии: ошибка в JSON для окна', $st . ' ' . $body);

    // серия и заголовок ряда: страница раздела и перевод
    $fmOf = static fn(string $file): array => $renderer->parse((string) file_get_contents($file))['front_matter'];
    $board->saveRow('catalog/widgets', 0, 'blix', []);
    $board->saveRow('catalog/widgets', 1, '', ['ru' => ' Защита шеи ', 'en' => 'Neck guards', 'xx1' => 'bad']);
    $ru = $fmOf($site . '/content/catalog/widgets.md')['rows'] ?? null;
    $en = $fmOf($site . '/content/catalog/widgets.en.md');
    check(($ru[0]['series'] ?? '') === 'blix' && ($ru[1]['title']['ru'] ?? '') === 'Защита шеи' && !isset($ru[1]['series']) && !isset($ru[1]['title']['xx1']), 'ряды: записаны в страницу раздела', json_encode($ru, JSON_UNESCAPED_UNICODE));
    check(($en['rows'] ?? null) == $ru && !array_key_exists('slug', $en) && ($en['title'] ?? '') === 'Widgets', 'ряды: те же в переводе раздела, slug в перевод не пишется');
    check($board->rowsMeta('catalog/widgets') === [0 => ['series' => 'blix', 'title' => []], 1 => ['series' => '', 'title' => ['ru' => 'Защита шеи', 'en' => 'Neck guards']]], 'ряды: rowsMeta');
    $err = '';
    try { $board->saveRow('catalog/widgets', 0, 'Bad Slug', []); } catch (\Throwable $e) { $err = $e->getMessage(); }
    check(str_starts_with($err, 'Некорректный адрес (slug) серии'), 'ряды: проверка адреса серии', $err);

    // раскладка с номерами рядов: номера и rows на месте; новый ряд — следующий номер
    $g = static function (string $slug) use ($loader): int { return (int) ($loader->loadBySlug($slug, false)['front_matter']['group'] ?? -1); };
    $byGroup = [];
    foreach ($board->rows('catalog/widgets') as $row) { $byGroup[(int) $row['group']] = array_column($row['pages'], 'slug'); }
    check(isset($byGroup[0], $byGroup[1]) && count($byGroup[0]) >= 2, 'раскладка: есть ряды 0 и 1', json_encode($byGroup));
    $row0 = $byGroup[0];
    $moved = array_pop($row0);
    $board->applyLayout('catalog/widgets', [$byGroup[1], $row0, [$moved]], ['1', '0', 'new']);
    $newGroup = max(array_keys($byGroup)) + 1;
    check($g($moved) === $newGroup && $g($row0[0]) === 0 && $g($byGroup[1][0]) === 1, 'раскладка: номера рядов сохраняются, новый ряд — следующий', (string) $g($moved));
    check(($board->rowsMeta('catalog/widgets')[0]['series'] ?? '') === 'blix' && isset($board->rowsMeta('catalog/widgets')[1]), 'раскладка: серии остались при рядах');
    // старый скрипт без groups: ряды перенумеровываются 0,1,2…, rows следуют за рядами
    $rowsNow = array_reverse($board->rows('catalog/widgets'));
    $board->applyLayout('catalog/widgets', array_map(static fn($row) => array_column($row['pages'], 'slug'), $rowsNow));
    $meta = $board->rowsMeta('catalog/widgets');
    check(($meta[$g($byGroup[0][0])]['series'] ?? '') === 'blix' && $g($byGroup[0][0]) !== 0, 'раскладка без groups: серия переехала вместе с рядом', json_encode($meta, JSON_UNESCAPED_UNICODE));
    // ряд опустел — его сведения удаляются
    $all = [];
    foreach ($board->rows('catalog/widgets') as $row) { $all = array_merge($all, array_column($row['pages'], 'slug')); }
    $keep = $g($byGroup[0][0]);
    $board->applyLayout('catalog/widgets', [$all], [$keep]);
    check(array_keys($board->rowsMeta('catalog/widgets')) === [$keep], 'раскладка: сведения пустых рядов удалены', json_encode($board->rowsMeta('catalog/widgets'), JSON_UNESCAPED_UNICODE));

    // маршрут ряда
    [$st, $body] = capture(static function () use ($config): void {
        (new AdminRouter($config))->dispatchAdmin('/admin-panel/plugins/catalog/sections/catalog/widgets/row');
    }, 'POST', ['_csrf' => $token, 'group' => '0', 'series' => '', 'title' => ['ru' => 'Ряд', 'en' => 'Row']]);
    $json = json_decode($body, true);
    check($st === 200 && ($json['row']['title']['en'] ?? '') === 'Row', 'маршрут ряда → 200', $body);
    [$st] = capture(static function () use ($config): void {
        (new AdminRouter($config))->dispatchAdmin('/admin-panel/plugins/catalog/sections/catalog/widgets/row');
    }, 'POST', ['_csrf' => $token, 'group' => 'x']);
    check($st === 422, 'маршрут ряда: неверный номер → 422');

    // доска без службы серий — текстовое поле; со службой «series» — список
    [$st, $body] = capture(static function () use ($config): void {
        (new AdminRouter($config))->dispatchAdmin('/admin-panel/plugins/catalog/sections/catalog/widgets');
    });
    check($st === 200 && str_contains($body, 'placeholder="адрес (slug) серии"') && str_contains($body, 'Заголовок ряда (если нет серии)') && str_contains($body, 'name="title[en]"'), 'доска: без службы — текстовое поле серии и заголовки RU/EN');
    check(str_contains($body, 'data-catalog-clone') && str_contains($body, 'data-clone-url="/admin-panel/plugins/catalog/sections/catalog/widgets/clone"'), 'доска: кнопка «Клонировать»');
    $demo = $site . '/plugins/series-demo';
    mkdir($demo, 0775, true);
    file_put_contents($demo . '/plugin.json', json_encode(['id' => 'series-demo', 'name' => 'Series demo', 'version' => '1.0.0', 'core' => '>=0.8.0', 'entry' => 'plugin.php', 'provides' => ['series']]));
    file_put_contents($demo . '/plugin.php', "<?php\nreturn static function (PluginContext \$p): void {\n    \$p->provide('series', new class {\n        public function seriesOptions(): array { return [['slug' => 'blix', 'name' => 'BLIX PRO'], ['slug' => 'Bad', 'name' => 'x'], ['slug' => 'ultra', 'name' => '']]; }\n    });\n};\n");
    $board->saveRow('catalog/widgets', $keep, 'gone', []);
    $dinfo = (new PluginManager($config))->discover()['series-demo'] ?? [];
    check(($dinfo['status'] ?? '') === 'ok', 'демо-плагин службы series', json_encode($dinfo, JSON_UNESCAPED_UNICODE));
    [$st, $body] = capture(static function () use ($config): void {
        (new AdminRouter($config))->dispatchAdmin('/admin-panel/plugins/catalog/sections/catalog/widgets');
    });
    check($st === 200 && str_contains($body, '<option value="blix">BLIX PRO</option>') && str_contains($body, '<option value="ultra">ultra</option>') && str_contains($body, '— без серии —') && !str_contains($body, 'value="Bad"'), 'доска: служба series — выпадающий список', (string) $st);
    check(str_contains($body, '<option value="gone" selected>gone (нет в списке)</option>'), 'доска: серия не из списка не теряется');

    // панель «Галерея»: кнопка копии только у изделий раздела
    $admin = new Catalog\Admin($ctx, $settings, $gallery, $board);
    $panel = $admin->galleryPanel($loader->loadBySlug($src, false));
    check(str_contains($panel, 'data-catalog-clone-page') && str_contains($panel, 'data-title="Pad P6"'), 'панель: кнопка «Клонировать…» у изделия');
    $panelEn = $admin->galleryPanel(['front_matter' => ['slug' => $src . '.en', 'parent' => 'catalog/widgets', 'title' => 'EN']]);
    check(!str_contains($panelEn, 'data-catalog-clone-page'), 'панель: у перевода кнопки нет');

    // ---- 0.2.1: поле «Ссылка на конструктор» — выпадающий список из службы configurators ----
    $cz = $site . '/plugins/cz-demo';
    mkdir($cz, 0775, true);
    file_put_contents($cz . '/plugin.json', json_encode(['id' => 'cz-demo', 'name' => 'CZ demo', 'version' => '1.0.0', 'core' => '>=0.8.0', 'entry' => 'plugin.php', 'provides' => ['configurators']]));
    file_put_contents($cz . '/plugin.php', "<?php\nreturn static function (PluginContext \$p): void {\n    \$p->provide('configurators', new class {\n        public function configuratorOptions(): array { return [['value' => '/cz/ultra/pads', 'name' => 'ULTRA PRO — Щитки'], ['value' => '/cz/blix/pads', 'name' => 'BLIX PRO — Щитки'], ['value' => '', 'name' => 'bad']]; }\n        public function configuratorFields(): array { return ['customizer']; }\n    });\n};\n");
    $sj = json_decode((string) file_get_contents($site . '/plugins-data/catalog/settings.json'), true);
    $sj['sections']['catalog/widgets']['fields'][] = ['key' => 'customizer', 'type' => 'url', 'label' => 'Ссылка на конструктор'];
    file_put_contents($site . '/plugins-data/catalog/settings.json', json_encode($sj, JSON_UNESCAPED_UNICODE));
    $writer->updateMeta($src, ['customizer' => '/cz/ultra/pads']);
    $writer->updateMeta($itemB, ['customizer' => '/cz/old/legacy']);
    file_put_contents($w . '/item-b.en.md', "---\ntitle: Item B EN\ncustomizer: '/cz/en-only'\n---\n");
    $editor = static function (string $slug) use ($config): string {
        [, $body] = capture(static function () use ($config, $slug): void {
            (new AdminRouter($config))->dispatchAdmin('/admin-panel/pages/' . $slug);
        });
        return $body;
    };
    $html = $editor($src);
    check(str_contains($html, '<select id="page_field_customizer"') && !str_contains($html, 'id="page_field_customizer" name="page_field[customizer]" type="url"'), 'конструктор: поле — select, не input type=url');
    check(preg_match('~<option value=""[^>]*>Без конструктора</option>~u', $html) === 1, 'конструктор: первый пункт «Без конструктора»');
    check(str_contains($html, '<option value="/cz/ultra/pads" selected>ULTRA PRO — Щитки</option>') && str_contains($html, '<option value="/cz/blix/pads">BLIX PRO — Щитки</option>'), 'конструктор: варианты службы, сохранённое значение выбрано');
    check(str_contains($html, '<option value="/cz/old/legacy">/cz/old/legacy (нет в списке)</option>') && str_contains($html, '<option value="/cz/en-only">/cz/en-only (нет в списке)</option>'), 'конструктор: сохранённые значения не из списка показаны отдельными пунктами');
    check(!str_contains($html, 'bad</option>'), 'конструктор: пустое значение службы пропущено');
    $htmlB = $editor($itemB);
    check(str_contains($htmlB, '<option value="/cz/old/legacy" selected>/cz/old/legacy (нет в списке)</option>'), 'конструктор: старое значение не из списка выбрано');
    $htmlA = $editor($itemA);
    check(preg_match('~<option value="" selected[^>]*>Без конструктора</option>~u', $htmlA) === 1, 'конструктор: без значения выбрано «Без конструктора»');

    // сохранение страницы
    @session_start();
    $_SESSION['admin_authenticated'] = true;
    $token = Csrf::token();
    $save = static function (string $slug, ?string $value) use ($config, $token, $loader): array {
        $fm = $loader->loadBySlug($slug, false)['front_matter'];
        $post = ['_csrf' => $token, 'title' => (string) $fm['title'], 'slug' => Slugifier::leafFromSlug($slug), 'parent' => (string) ($fm['parent'] ?? ''), 'template' => (string) ($fm['template'] ?? 'default'), 'published' => !empty($fm['published']) ? '1' : ''];
        if ($value !== null) { $post['page_field'] = ['customizer' => $value]; }
        $_SERVER['HTTP_HX_REQUEST'] = 'true'; // ответ тостом без exit (redirect в CLI завершает процесс)
        try {
            return capture(static function () use ($config, $slug): void {
                (new AdminRouter($config))->dispatchAdmin('/admin-panel/pages/' . $slug);
            }, 'POST', $post);
        } finally {
            unset($_SERVER['HTTP_HX_REQUEST']);
        }
    };
    $val = static fn(string $slug): mixed => $loader->loadBySlug($slug, false)['front_matter']['customizer'] ?? null;
    [$st, $body] = $save($itemA, '/cz/blix/pads');
    check($val($itemA) === '/cz/blix/pads', 'сохранение: значение из списка записано', $st . ' ' . substr(strip_tags($body), 0, 200));
    [$st] = $save($itemA, '');
    check($val($itemA) === '', 'сохранение: «Без конструктора» — пустое значение');
    [$st, $body] = $save($itemA, '/cz/hack/x');
    check($val($itemA) === '' && $st !== 302, 'сохранение: чужое значение отклонено', $st . ' ' . substr(strip_tags($body), 0, 200));
    [$st] = $save($itemB, '/cz/old/legacy');
    check($val($itemB) === '/cz/old/legacy', 'сохранение: неизменённое старое значение не из списка сохраняется');
    [$st] = $save($itemB, '/cz/en-only');
    check($val($itemB) === '/cz/old/legacy', 'сохранение: значение не из списка с другой страницы не принимается', (string) $val($itemB));
    [$st] = $save($itemB, '/cz/ultra/pads');
    check($val($itemB) === '/cz/ultra/pads', 'сохранение: старое значение можно заменить значением из списка');

    // службы нет, но поле помечено picker в настройках: поля нет, значение не трогается
    rename($cz, $cz . '-off');
    $sj['sections']['catalog/widgets']['fields'][count($sj['sections']['catalog/widgets']['fields']) - 1]['picker'] = 'configurators';
    file_put_contents($site . '/plugins-data/catalog/settings.json', json_encode($sj, JSON_UNESCAPED_UNICODE));
    $html = $editor($src);
    check(!str_contains($html, 'page_field_customizer'), 'без службы (picker в настройках): поле не показано');
    [$st] = $save($src, null);
    check($val($src) === '/cz/ultra/pads', 'без службы: сохранение страницы не стирает значение', (string) $val($src));
    $sj['sections']['catalog/widgets']['fields'][count($sj['sections']['catalog/widgets']['fields']) - 1]['picker'] = 'other';
    [$clean, $errors] = Catalog\Settings::validate($sj);
    check(in_array('поле «customizer»: неизвестный picker', $errors, true), 'настройки: неизвестный picker — ошибка');

    // службы нет и picker не указан: поле как раньше (url)
    unset($sj['sections']['catalog/widgets']['fields'][count($sj['sections']['catalog/widgets']['fields']) - 1]['picker']);
    file_put_contents($site . '/plugins-data/catalog/settings.json', json_encode($sj, JSON_UNESCAPED_UNICODE));
    $html = $editor($src);
    check(str_contains($html, 'id="page_field_customizer"') && str_contains($html, 'type="url"'), 'без службы и без picker: поле остаётся ссылкой');

} finally {
    rm($site);
}

out("\n{$passed} passed, {$failures} failed\n");
exit($failures > 0 ? 1 : 0);
