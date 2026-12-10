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

} finally {
    rm($site);
}

out("\n{$passed} passed, {$failures} failed\n");
exit($failures > 0 ? 1 : 0);
