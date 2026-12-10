<?php

namespace Catalog;

use PluginContext;
use PluginRequest;

final class Admin
{
    public function __construct(
        private PluginContext $plugin,
        private Settings $settings,
        private Gallery $gallery,
        private SectionBoard $board,
    ) {
    }

    public function index(PluginRequest $request): void
    {
        $this->plugin->render('admin', [
            'section' => 'index',
            'sections' => $this->settings->sections(),
            'settings_error' => $this->settings->error(),
            'image_caps' => ImageProcessor::capabilities(),
            'saved' => $request->query('saved') === '1',
        ], [
            'title' => 'Каталог',
            'styles' => [$this->plugin->assetUrl('admin.css')],
            'scripts' => [$this->plugin->assetUrl('admin.js')],
        ]);
    }

    public function settingsGet(PluginRequest $request): void
    {
        $this->plugin->render('admin', [
            'section' => 'settings',
            'settings' => $this->settings->all(),
            'settings_error' => $this->settings->error(),
            'form_error' => null,
            'raw_json' => json_encode($this->exportSettings($this->settings->all()), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'image_caps' => ImageProcessor::capabilities(),
        ], [
            'title' => 'Каталог — настройки',
            'styles' => [$this->plugin->assetUrl('admin.css')],
        ]);
    }

    public function settingsPost(PluginRequest $request): void
    {
        $raw = (string) $request->input('settings_json', '');
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            $this->plugin->render('admin', [
                'section' => 'settings',
                'settings' => $this->settings->all(),
                'settings_error' => $this->settings->error(),
                'form_error' => 'Некорректный JSON',
                'raw_json' => $raw,
                'image_caps' => ImageProcessor::capabilities(),
            ], [
                'title' => 'Каталог — настройки',
                'styles' => [$this->plugin->assetUrl('admin.css')],
                'status' => 422,
            ]);
            return;
        }
        try {
            $this->settings->save($decoded);
        } catch (\InvalidArgumentException $e) {
            $this->plugin->render('admin', [
                'section' => 'settings',
                'settings' => $this->settings->all(),
                'settings_error' => $this->settings->error(),
                'form_error' => $e->getMessage(),
                'raw_json' => $raw,
                'image_caps' => ImageProcessor::capabilities(),
            ], [
                'title' => 'Каталог — настройки',
                'styles' => [$this->plugin->assetUrl('admin.css')],
                'status' => 422,
            ]);
            return;
        }
        $this->plugin->redirect($this->plugin->adminUrl('/settings?saved=1'));
    }

    public function sectionGet(PluginRequest $request): void
    {
        $slug = rawurldecode((string) $request->param('slug'));
        $section = $this->settings->section($slug);
        if ($section === null) {
            $this->plugin->render('admin', [
                'section' => 'missing',
                'message' => 'Раздел не настроен в плагине Каталог',
            ], ['title' => 'Каталог', 'styles' => [$this->plugin->assetUrl('admin.css')], 'status' => 404]);
            return;
        }
        $this->plugin->render('admin', [
            'section' => 'board',
            'section_slug' => $slug,
            'section_meta' => $section,
            'rows' => $this->board->rows($slug),
            'rows_meta' => $this->board->rowsMeta($slug),
            'series_options' => $this->seriesOptions(),
            'languages' => $this->languages($slug),
            'section_page' => $this->plugin->pages()->load($slug) !== null,
            'created' => $request->query('created'),
            'saved' => $request->query('saved') === '1',
        ], [
            'title' => 'Каталог — ' . $this->label($section['label']),
            'styles' => [$this->plugin->assetUrl('admin.css')],
            'scripts' => [$this->plugin->assetUrl('admin.js')],
        ]);
    }

    public function sectionLayout(PluginRequest $request): void
    {
        $slug = rawurldecode((string) $request->param('slug'));
        if ($this->settings->section($slug) === null) {
            $this->plugin->jsonError('Раздел не найден', 404);
            return;
        }
        $layout = $request->input('layout');
        if (is_string($layout)) {
            $layout = json_decode($layout, true);
        }
        if (!is_array($layout)) {
            $this->plugin->jsonError('Некорректная раскладка');
            return;
        }
        $groups = $request->input('groups');
        if (is_string($groups)) {
            $groups = json_decode($groups, true);
        }
        $this->board->applyLayout($slug, $layout, is_array($groups) ? array_values($groups) : null);
        $this->plugin->json(['ok' => true, 'rows' => $this->board->rows($slug)]);
    }

    public function sectionCreate(PluginRequest $request): void
    {
        $slug = rawurldecode((string) $request->param('slug'));
        $section = $this->settings->section($slug);
        if ($section === null) {
            $this->plugin->jsonError('Раздел не найден', 404);
            return;
        }
        try {
            $created = $this->board->createPage(
                $slug,
                (string) $request->input('title', ''),
                (string) $request->input('leaf_slug', ''),
                (string) ($section['template'] ?? 'product'),
                (int) $request->input('group', 0),
            );
        } catch (\Throwable $e) {
            $this->plugin->jsonError($e->getMessage());
            return;
        }
        if ($request->wantsJson() || $request->header('HX-Request')) {
            $this->plugin->json(['ok' => true, 'slug' => $created, 'rows' => $this->board->rows($slug)]);
            return;
        }
        $this->plugin->redirect(self::sectionUrl($this->plugin, $slug, '?created=' . rawurlencode($created)));
    }

    /** POST /sections/{slug}/clone — копия изделия (source, title, leaf_slug, title_en). */
    public function sectionClone(PluginRequest $request): void
    {
        $slug = rawurldecode((string) $request->param('slug'));
        if ($this->settings->section($slug) === null) {
            $this->plugin->jsonError('Раздел не найден', 404);
            return;
        }
        try {
            $created = $this->board->clonePage(
                $slug,
                (string) $request->input('source', ''),
                (string) $request->input('title', ''),
                (string) $request->input('leaf_slug', ''),
                (string) $request->input('title_en', ''),
            );
        } catch (\Throwable $e) {
            $this->plugin->jsonError($e->getMessage(), 422);
            return;
        }
        $this->plugin->json([
            'ok' => true,
            'slug' => $created,
            'edit_url' => '/admin-panel/pages/' . implode('/', array_map('rawurlencode', explode('/', $created))),
            'board_url' => self::sectionUrl($this->plugin, $slug, '?created=' . rawurlencode($created)),
        ]);
    }

    /** POST /sections/{slug}/row — серия и заголовок ряда (group, series, title[язык]). */
    public function sectionRow(PluginRequest $request): void
    {
        $slug = rawurldecode((string) $request->param('slug'));
        if ($this->settings->section($slug) === null) {
            $this->plugin->jsonError('Раздел не найден', 404);
            return;
        }
        $group = (string) $request->input('group', '');
        $title = $request->input('title', []);
        try {
            if (!ctype_digit($group)) {
                throw new \InvalidArgumentException('Некорректный номер ряда');
            }
            $rows = $this->board->saveRow($slug, (int) $group, (string) $request->input('series', ''), is_array($title) ? $title : []);
        } catch (\Throwable $e) {
            $this->plugin->jsonError($e->getMessage(), 422);
            return;
        }
        $this->plugin->json(['ok' => true, 'row' => $rows[(int) $group] ?? null]);
    }

    /**
     * Список серий для рядов из необязательной службы «series» другого плагина (метод seriesOptions():
     * список {slug, name}). Нет службы или ошибка — null, тогда на доске текстовое поле.
     *
     * @return list<array{slug: string, name: string}>|null
     */
    private function seriesOptions(): ?array
    {
        try {
            $service = $this->plugin->service('series');
            if ($service === null || !method_exists($service, 'seriesOptions')) {
                return null;
            }
            $list = $service->seriesOptions();
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($list)) {
            return null;
        }
        $out = [];
        foreach ($list as $item) {
            $s = is_array($item) ? (string) ($item['slug'] ?? '') : '';
            if ($s === '' || !\Slugifier::isValidLeaf($s)) {
                continue;
            }
            $name = trim((string) ($item['name'] ?? ''));
            $out[] = ['slug' => $s, 'name' => $name !== '' ? $name : $s];
        }

        return $out;
    }

    /**
     * Языки заголовков рядов: язык по умолчанию, языки сайта, переводы страницы раздела и уже записанные.
     *
     * @return list<string>
     */
    private function languages(string $sectionSlug): array
    {
        $list = [$this->plugin->defaultLocale()];
        foreach ($this->plugin->locales() as $code) {
            $list[] = (string) $code;
        }
        foreach ($this->plugin->pages()->translations($sectionSlug) as $code) {
            $list[] = $code;
        }
        foreach ($this->board->rowsMeta($sectionSlug) as $row) {
            foreach (array_keys($row['title']) as $code) {
                $list[] = $code;
            }
        }

        return array_values(array_unique(array_filter($list, static fn(string $c): bool => (bool) preg_match('/^[a-z]{2,3}$/', $c))));
    }

    /**
     * Адрес доски раздела в админке. Slug раздела вложенный («equipment/accessories»), поэтому кодируется
     * каждый сегмент отдельно: «/» остаётся «/». Целиком через rawurlencode получилось бы «%2F», а Apache
     * отвечает на такой путь 404 ещё до PHP (AllowEncodedSlashes выключен).
     */
    public static function sectionUrl(PluginContext $plugin, string $slug, string $suffix = ''): string
    {
        $path = implode('/', array_map('rawurlencode', explode('/', trim($slug, '/'))));

        return $plugin->adminUrl('/sections/' . $path) . $suffix;
    }

    public function sectionPublish(PluginRequest $request): void
    {
        $slug = rawurldecode((string) $request->param('slug'));
        $pageSlug = (string) $request->input('page', '');
        $published = !empty($request->input('published'));
        $page = $this->plugin->pages()->load($pageSlug);
        if ($page === null || (($page['front_matter']['parent'] ?? null) !== $slug)) {
            $this->plugin->jsonError('Страница не из этого раздела', 404);
            return;
        }
        $this->board->setPublished($pageSlug, $published);
        $this->plugin->json(['ok' => true, 'published' => $published]);
    }

    public function galleryPanel(array $page): string
    {
        $fm = $page['front_matter'] ?? [];
        $slug = (string) ($fm['slug'] ?? '');
        $parent = isset($fm['parent']) && is_string($fm['parent']) ? $fm['parent'] : null;
        $section = $this->settings->sectionForPage($slug, $parent);
        if ($section === null) {
            return '<p class="mc-hint">Страница не входит в настроенный раздел каталога.</p>';
        }
        $items = $this->gallery->listForPage($fm);
        $caps = ImageProcessor::capabilities();
        ob_start();
        $plugin = $this->plugin;
        $sectionSlug = (string) $section['_slug'];
        $mediaDir = (string) $section['media_dir'];
        $cloneUrl = ($parent === $sectionSlug && !str_contains(\Slugifier::leafFromSlug($slug), '.'))
            ? self::sectionUrl($this->plugin, $sectionSlug, '/clone') : null;
        $pageTitle = (string) ($fm['title'] ?? '');
        require $this->plugin->dir() . '/templates/gallery-panel.php';

        return (string) ob_get_clean();
    }

    public function galleryList(PluginRequest $request): void
    {
        $slug = rawurldecode((string) $request->param('slug'));
        $page = $this->plugin->pages()->load($slug);
        if ($page === null) {
            $this->plugin->jsonError('Страница не найдена', 404);
            return;
        }
        $this->plugin->json(['ok' => true, 'images' => $this->gallery->listForPage($page['front_matter'])]);
    }

    public function galleryUpload(PluginRequest $request): void
    {
        $slug = rawurldecode((string) $request->param('slug'));
        $page = $this->plugin->pages()->load($slug);
        if ($page === null) {
            $this->plugin->jsonError('Страница не найдена', 404);
            return;
        }
        $fm = $page['front_matter'];
        $parent = isset($fm['parent']) && is_string($fm['parent']) ? $fm['parent'] : null;
        $section = $this->settings->sectionForPage($slug, $parent);
        if ($section === null) {
            $this->plugin->jsonError('Страница вне раздела каталога');
            return;
        }
        $file = $request->file('file');
        if ($file === null) {
            $this->plugin->jsonError('Файл не передан');
            return;
        }
        try {
            $item = $this->gallery->upload($slug, $file, (string) $section['media_dir']);
        } catch (\Throwable $e) {
            $this->plugin->jsonError($e->getMessage());
            return;
        }
        $page = $this->plugin->pages()->load($slug);
        $this->plugin->json([
            'ok' => true,
            'item' => $item,
            'images' => $this->gallery->listForPage($page['front_matter'] ?? []),
        ]);
    }

    public function galleryReorder(PluginRequest $request): void
    {
        $slug = rawurldecode((string) $request->param('slug'));
        $order = $request->input('order');
        if (is_string($order)) {
            $order = json_decode($order, true);
        }
        if (!is_array($order)) {
            $this->plugin->jsonError('Некорректный порядок');
            return;
        }
        try {
            $this->gallery->reorder($slug, $order);
        } catch (\Throwable $e) {
            $this->plugin->jsonError($e->getMessage());
            return;
        }
        $page = $this->plugin->pages()->load($slug);
        $this->plugin->json(['ok' => true, 'images' => $this->gallery->listForPage($page['front_matter'] ?? [])]);
    }

    public function galleryPrimary(PluginRequest $request): void
    {
        $slug = rawurldecode((string) $request->param('slug'));
        try {
            $this->gallery->setPrimary($slug, (string) $request->input('path', ''));
        } catch (\Throwable $e) {
            $this->plugin->jsonError($e->getMessage());
            return;
        }
        $page = $this->plugin->pages()->load($slug);
        $this->plugin->json(['ok' => true, 'images' => $this->gallery->listForPage($page['front_matter'] ?? [])]);
    }

    /**
     * POST paths[] (или один path): убрать кадры из галереи; файлы удаляются, только если
     * больше нигде не используются (см. Gallery::remove). В ответе — message для статуса и тоста.
     */
    public function galleryDelete(PluginRequest $request): void
    {
        $slug = rawurldecode((string) $request->param('slug'));
        $paths = $request->input('paths');
        if (!is_array($paths)) {
            $one = $request->input('path');
            $paths = is_string($one) && $one !== '' ? [$one] : [];
        }
        try {
            $report = $this->gallery->remove($slug, array_values($paths));
        } catch (\Throwable $e) {
            $this->plugin->jsonError($e->getMessage());
            return;
        }
        $page = $this->plugin->pages()->load($slug);
        $this->plugin->json([
            'ok' => true,
            'removed' => $report['removed'],
            'deleted' => $report['deleted'],
            'kept' => $report['kept'] === [] ? new \stdClass() : $report['kept'],
            'message' => self::deleteMessage($report),
            'images' => $this->gallery->listForPage($page['front_matter'] ?? []),
        ]);
    }

    /**
     * @param array{removed: list<string>, deleted: list<string>, kept: array<string, list<string>>} $report
     */
    public static function deleteMessage(array $report): string
    {
        $n = count($report['removed']);
        $parts = [$n === 1 ? 'Фото удалено из галереи.' : 'Удалено из галереи: ' . $n . ' фото.'];
        if ($report['deleted'] !== []) {
            $parts[] = count($report['deleted']) === $n
                ? 'Файлы удалены с диска.'
                : 'Файлы удалены с диска: ' . count($report['deleted']) . '.';
        }
        foreach ($report['kept'] as $rel => $pages) {
            $parts[] = 'Файл ' . basename($rel) . ' оставлен — он нужен на страницах: ' . implode(', ', $pages) . '.';
        }

        return implode(' ', $parts);
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private function exportSettings(array $settings): array
    {
        return [
            'image' => $settings['image'],
            'sections' => $settings['sections'] === [] ? new \stdClass() : $settings['sections'],
        ];
    }

    private function label(mixed $label): string
    {
        if (is_string($label)) {
            return $label;
        }
        if (is_array($label)) {
            return (string) $this->plugin->localized($label);
        }

        return 'Раздел';
    }
}
