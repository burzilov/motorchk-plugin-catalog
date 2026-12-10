<?php

namespace Catalog;

use PluginContext;
use Slugifier;

/**
 * Доска раздела: группы (group) и порядок (order) дочерних страниц, сведения о рядах (rows в front matter
 * страницы раздела: серия и заголовок ряда), копия изделия.
 */
final class SectionBoard
{
    public function __construct(private PluginContext $plugin)
    {
    }

    /**
     * @return list<array{group: int, pages: list<array<string, mixed>>}>
     */
    public function rows(string $sectionSlug): array
    {
        $children = $this->plugin->pages()->children($sectionSlug);
        $groups = [];
        foreach ($children as $page) {
            $fm = $page['front_matter'];
            $g = (int) ($fm['group'] ?? 0);
            $groups[$g][] = [
                'slug' => (string) ($fm['slug'] ?? ''),
                'title' => (string) ($fm['title'] ?? ''),
                'order' => (int) ($fm['order'] ?? 0),
                'group' => $g,
                'published' => !empty($fm['published']),
                'thumb' => $this->thumb($fm),
            ];
        }
        ksort($groups, SORT_NUMERIC);
        $rows = [];
        foreach ($groups as $group => $pages) {
            usort($pages, static fn(array $a, array $b): int => $a['order'] <=> $b['order'] ?: strcmp($a['title'], $b['title']));
            $rows[] = ['group' => (int) $group, 'pages' => $pages];
        }

        return $rows;
    }

    /**
     * Применить раскладку: список рядов, в каждом — slug'и в порядке; order внутри ряда — 0,10,20…
     *
     * $groups (с 0.2.0) — номер ряда (group) для каждого ряда раскладки, как на доске; «new» или не число —
     * новый ряд (следующий свободный номер). Номера рядов сохраняются, поэтому сведения о рядах (rows) остаются
     * при своих рядах. Без $groups (старый скрипт) ряды нумеруются 0,1,2…, а rows переносятся вслед за рядами
     * (по прежнему номеру первой карточки ряда). Сведения о рядах, оставшихся без карточек, удаляются.
     *
     * @param list<list<string>> $rows
     * @param list<int|string>|null $groups
     */
    public function applyLayout(string $sectionSlug, array $rows, ?array $groups = null): void
    {
        $allowed = [];
        foreach ($this->plugin->pages()->children($sectionSlug) as $page) {
            $slug = (string) ($page['front_matter']['slug'] ?? '');
            if ($slug !== '') {
                $allowed[$slug] = (int) ($page['front_matter']['group'] ?? 0);
            }
        }
        $meta = $this->rowsMeta($sectionSlug);

        // ряды раскладки: только известные страницы, без повторов; пустые ряды пропускаются
        $seen = [];
        $plan = [];
        foreach (array_values($rows) as $i => $row) {
            if (!is_array($row)) {
                continue;
            }
            $slugs = [];
            foreach ($row as $slug) {
                if (is_string($slug) && $slug !== '' && isset($allowed[$slug]) && !isset($seen[$slug])) {
                    $slugs[] = $slug;
                    $seen[$slug] = true;
                }
            }
            if ($slugs === []) {
                continue;
            }
            $wanted = null;
            if ($groups !== null) {
                $g = $groups[$i] ?? null;
                if (is_int($g) || (is_string($g) && ctype_digit($g))) {
                    $wanted = (int) $g;
                }
            }
            $plan[] = ['slugs' => $slugs, 'wanted' => $wanted, 'old' => $allowed[$slugs[0]]];
        }
        $rest = array_values(array_filter(array_keys($allowed), static fn(string $s): bool => !isset($seen[$s])));
        if ($rest !== []) {
            $plan[] = ['slugs' => $rest, 'wanted' => null, 'old' => null];
        }

        // номера рядов
        $used = [];
        $newMeta = [];
        if ($groups !== null) {
            foreach ($plan as $k => $row) {
                if ($row['wanted'] !== null && $row['wanted'] >= 0 && !isset($used[$row['wanted']])) {
                    $plan[$k]['group'] = $row['wanted'];
                    $used[$row['wanted']] = true;
                }
            }
            // новый ряд — после всех известных номеров (и старых рядов, и сведений rows), чтобы не
            // подхватить чужие серию и заголовок
            $known = array_merge(array_keys($used), array_values($allowed), array_keys($meta));
            $next = $known === [] ? 0 : max($known) + 1;
            foreach ($plan as $k => $row) {
                if (!isset($row['group'])) {
                    $plan[$k]['group'] = $next++;
                }
            }
            foreach ($plan as $row) {
                if (isset($meta[$row['group']])) {
                    $newMeta[$row['group']] = $meta[$row['group']];
                }
            }
        } else {
            $taken = [];
            foreach ($plan as $k => $row) {
                $plan[$k]['group'] = $k;
                $old = $row['old'];
                if ($old !== null && isset($meta[$old]) && !isset($taken[$old])) {
                    $newMeta[$k] = $meta[$old];
                    $taken[$old] = true;
                }
            }
        }

        foreach ($plan as $row) {
            $order = 0;
            foreach ($row['slugs'] as $slug) {
                $this->plugin->pages()->updateMeta($slug, [
                    'group' => $row['group'],
                    'order' => $order,
                ]);
                $order += 10;
            }
        }

        ksort($newMeta, SORT_NUMERIC);
        if ($newMeta != $meta) {
            $this->writeRowsMeta($sectionSlug, $newMeta);
        }
    }

    public function setPublished(string $slug, bool $published): void
    {
        $this->plugin->pages()->updateMeta($slug, ['published' => $published]);
    }

    public function createPage(string $sectionSlug, string $title, string $leafSlug, string $template, int $group = 0): string
    {
        $title = trim($title);
        $leafSlug = trim($leafSlug);
        if ($title === '') {
            throw new \InvalidArgumentException('Укажите заголовок');
        }
        if (!Slugifier::isValidLeaf($leafSlug)) {
            throw new \InvalidArgumentException('Некорректный адрес');
        }
        $full = $this->plugin->pages()->create($title, $leafSlug, $sectionSlug, $template);
        $this->plugin->pages()->updateMeta($full, [
            'group' => $group,
            'order' => $this->nextOrder($sectionSlug, $group, $full),
            'published' => false,
        ]);

        return $full;
    }

    /**
     * Ключи front matter с картинками оригинала, которые у копии убираются: галерея, картинка карточки,
     * картинка для соцсетей. Фото у копии не копируются никогда — их загружают в галерею копии.
     */
    public const CLONE_DROP_KEYS = ['images', 'image', 'og_image'];

    /**
     * Копия изделия раздела под новым адресом (motorchk >= 0.8.11, PluginPages::duplicate): текст и поля
     * копируются, перевод — всегда, если есть ($titleEn — его заголовок, пусто — как у оригинала).
     * Копия — черновик в конце ряда оригинала, без фото (CLONE_DROP_KEYS).
     */
    public function clonePage(string $sectionSlug, string $sourceSlug, string $title, string $leafSlug, string $titleEn = ''): string
    {
        $source = $this->plugin->pages()->load($sourceSlug);
        if ($source === null || ($source['front_matter']['parent'] ?? null) !== $sectionSlug || str_contains(Slugifier::leafFromSlug($sourceSlug), '.')) {
            throw new \InvalidArgumentException('Страница не из этого раздела');
        }
        $group = (int) ($source['front_matter']['group'] ?? 0);
        $meta = array_fill_keys(self::CLONE_DROP_KEYS, null);
        $meta['group'] = $group;
        $meta['order'] = $this->nextOrder($sectionSlug, $group);
        $titleEn = trim($titleEn);

        return $this->plugin->pages()->duplicate($sourceSlug, $title, trim($leafSlug), [
            'titles' => $titleEn !== '' ? ['en' => $titleEn] : [],
            'meta' => $meta,
        ]);
    }

    /** Следующий order в конце ряда: максимум в ряду + 10 (пустой ряд — 0). */
    private function nextOrder(string $sectionSlug, int $group, ?string $except = null): int
    {
        $max = -10;
        foreach ($this->plugin->pages()->children($sectionSlug) as $page) {
            $fm = $page['front_matter'];
            if ((int) ($fm['group'] ?? 0) === $group && ($fm['slug'] ?? null) !== $except) {
                $max = max($max, (int) ($fm['order'] ?? 0));
            }
        }

        return $max + 10;
    }

    public const ROW_TITLE_MAX = 120;

    /**
     * Сведения о рядах из front matter страницы раздела: номер ряда → series (slug серии) и title (по языкам).
     *
     * @return array<int, array{series: string, title: array<string, string>}>
     */
    public function rowsMeta(string $sectionSlug): array
    {
        $page = $this->plugin->pages()->load($sectionSlug);

        return self::normalizeRows($page['front_matter']['rows'] ?? null);
    }

    /**
     * @return array<int, array{series: string, title: array<string, string>}>
     */
    public static function normalizeRows(mixed $raw): array
    {
        $out = [];
        if (!is_array($raw)) {
            return $out;
        }
        foreach ($raw as $group => $row) {
            if (!is_int($group) && !(is_string($group) && ctype_digit($group))) {
                continue;
            }
            if (!is_array($row)) {
                continue;
            }
            $series = is_string($row['series'] ?? null) && Slugifier::isValidLeaf($row['series']) ? $row['series'] : '';
            $title = [];
            foreach ((array) ($row['title'] ?? []) as $lang => $text) {
                if (is_string($lang) && preg_match('/^[a-z]{2,3}$/', $lang) && is_string($text) && trim($text) !== '') {
                    $title[$lang] = trim($text);
                }
            }
            if ($series !== '' || $title !== []) {
                $out[(int) $group] = ['series' => $series, 'title' => $title];
            }
        }
        ksort($out, SORT_NUMERIC);

        return $out;
    }

    /**
     * Сохранить сведения о ряде (пустая серия и заголовки — убрать). Пишется в страницу раздела и все её переводы.
     *
     * @param array<string, mixed> $title язык → заголовок ряда
     * @return array<int, array{series: string, title: array<string, string>}>
     */
    public function saveRow(string $sectionSlug, int $group, string $series, array $title): array
    {
        if ($group < 0) {
            throw new \InvalidArgumentException('Некорректный номер ряда');
        }
        $series = trim($series);
        if ($series !== '' && (strlen($series) > 64 || !Slugifier::isValidLeaf($series))) {
            throw new \InvalidArgumentException('Некорректный адрес (slug) серии: ' . Slugifier::LEAF_HINT);
        }
        $clean = [];
        foreach ($title as $lang => $text) {
            if (!is_string($lang) || !preg_match('/^[a-z]{2,3}$/', $lang) || !is_string($text)) {
                continue;
            }
            $text = trim($text);
            if (mb_strlen($text) > self::ROW_TITLE_MAX) {
                throw new \InvalidArgumentException('Заголовок ряда — до ' . self::ROW_TITLE_MAX . ' символов');
            }
            if ($text !== '') {
                $clean[$lang] = $text;
            }
        }
        if ($this->plugin->pages()->load($sectionSlug) === null) {
            throw new \InvalidArgumentException('Нет страницы раздела');
        }
        $rows = $this->rowsMeta($sectionSlug);
        if ($series === '' && $clean === []) {
            unset($rows[$group]);
        } else {
            $rows[$group] = ['series' => $series, 'title' => $clean];
        }
        ksort($rows, SORT_NUMERIC);
        $this->writeRowsMeta($sectionSlug, $rows);

        return $rows;
    }

    /**
     * rows в страницу раздела и её переводы; пустые поля не пишутся. Если ряды идут подряд с 0, YAML
     * запишет их списком («- series: …») — это тот же номер ряда по порядку, читается одинаково.
     *
     * @param array<int, array{series: string, title: array<string, string>}> $rows
     */
    private function writeRowsMeta(string $sectionSlug, array $rows): void
    {
        $value = [];
        foreach ($rows as $group => $row) {
            $item = [];
            if ($row['series'] !== '') {
                $item['series'] = $row['series'];
            }
            if ($row['title'] !== []) {
                $item['title'] = $row['title'];
            }
            $value[$group] = $item;
        }
        $value = $value === [] ? null : $value;
        $pages = $this->plugin->pages();
        $pages->updateMeta($sectionSlug, ['rows' => $value]);
        foreach ($pages->translations($sectionSlug) as $locale) {
            $pages->updateMeta($sectionSlug, ['rows' => $value], $locale);
        }
    }

    /**
     * @param array<string, mixed> $fm
     */
    private function thumb(array $fm): ?string
    {
        $image = (string) ($fm['image'] ?? '');
        if ($image !== '') {
            $rel = Gallery::normalizeStoredPath($image);

            return $rel !== null ? \Media::url($rel) : null;
        }
        $images = Gallery::imagesFrom($fm);
        if ($images === []) {
            return null;
        }

        return \Media::url(Gallery::thumbPath($images[0]));
    }
}
