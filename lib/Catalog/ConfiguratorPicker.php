<?php

namespace Catalog;

use PluginContext;

/**
 * Поле раздела с "picker": "configurators" (с 0.2.1): вместо поля ссылки — выпадающий список конструкторов
 * из необязательной службы «configurators» другого плагина (метод configuratorOptions(): список
 * {value, name}). Значение — то, что хранится в front matter (адрес конструктора), поэтому старые страницы
 * работают без переноса. Пустое значение — «Без конструктора».
 *
 * Список один на все страницы, поэтому сохранённое значение, которого в списке нет, не теряется: такие
 * значения собираются со всех страниц разделов (все языки) и добавляются пунктами «… (нет в списке)».
 * Нет службы — поле не регистрируется: в редакторе его нет, сохранённое значение при сохранении не меняется.
 */
final class ConfiguratorPicker
{
    public const NONE_LABEL = 'Без конструктора';
    public const MISSING_SUFFIX = ' (нет в списке)';

    public function __construct(private PluginContext $plugin)
    {
    }

    /**
     * Варианты службы: value → name. null — службы нет или она ответила ошибкой.
     *
     * @return array<string, string>|null
     */
    public function serviceOptions(): ?array
    {
        try {
            $service = $this->plugin->service('configurators');
            if ($service === null || !method_exists($service, 'configuratorOptions')) {
                return null;
            }
            $list = $service->configuratorOptions();
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($list)) {
            return null;
        }
        $out = [];
        foreach ($list as $item) {
            $value = is_array($item) ? ($item['value'] ?? null) : null;
            if (!is_string($value) || trim($value) === '' || isset($out[trim($value)])) {
                continue;
            }
            $value = trim($value);
            $name = is_string($item['name'] ?? null) ? trim($item['name']) : '';
            $out[$value] = $name !== '' ? $name : $value;
        }

        return $out;
    }

    /**
     * options для select ядра: «Без конструктора», конструкторы службы, затем сохранённые значения не из списка.
     *
     * @param array<string, string> $serviceOptions
     * @param list<string> $sectionSlugs разделы, где есть это поле
     * @return array<string, string>
     */
    public function options(string $key, array $serviceOptions, array $sectionSlugs): array
    {
        $options = ['' => self::NONE_LABEL];
        foreach ($serviceOptions as $value => $name) {
            $options[(string) $value] = self::shorten($name);
        }
        foreach ($this->storedValues($key, $sectionSlugs) as $value) {
            if (!array_key_exists($value, $options)) {
                $options[$value] = self::shorten($value . self::MISSING_SUFFIX);
            }
        }

        return $options;
    }

    /**
     * Проверка при сохранении: пусто, значение из списка службы или неизменённое сохранённое значение.
     *
     * @param array<string, string> $serviceOptions
     */
    public function validate(string $key, mixed $value, array $page, array $serviceOptions, mixed $label): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';
        if ($value === '' || array_key_exists($value, $serviceOptions)) {
            return null;
        }
        $stored = $page['front_matter'][$key] ?? null;
        if (is_scalar($stored) && trim((string) $stored) === $value) {
            return null;
        }

        return 'Поле «' . \PageFields::labelText($label) . '»: выберите конструктор из списка';
    }

    /**
     * Значения ключа, сохранённые на страницах разделов и их переводах.
     *
     * @param list<string> $sectionSlugs
     * @return list<string>
     */
    public function storedValues(string $key, array $sectionSlugs): array
    {
        $root = $this->plugin->path('content_path');
        $found = [];
        foreach ($sectionSlugs as $section) {
            $dir = $root . '/' . trim($section, '/');
            if ($root === '' || !is_dir($dir)) {
                continue;
            }
            foreach (glob($dir . '/*.md') ?: [] as $file) {
                $value = self::frontMatterValue((string) @file_get_contents($file), $key);
                if ($value !== null && $value !== '') {
                    $found[$value] = true;
                }
            }
        }
        $values = array_map('strval', array_keys($found));
        sort($values, SORT_STRING);

        return $values;
    }

    /** Значение ключа во front matter: строка в кавычках или без, пустая строка — ''. null — ключа нет. */
    public static function frontMatterValue(string $text, string $key): ?string
    {
        if (!preg_match('/\A\x{FEFF}?---\r?\n(.*?)\r?\n---/su', $text, $m)) {
            return null;
        }
        if (!preg_match('/^' . preg_quote($key, '/') . ':[ \t]*(.*)$/m', $m[1], $k)) {
            return null;
        }
        $raw = trim($k[1]);
        if ($raw === '' || $raw === '~' || strcasecmp($raw, 'null') === 0) {
            return '';
        }
        if (preg_match("/^'(.*)'$/su", $raw, $q)) {
            return trim(str_replace("''", "'", $q[1]));
        }
        if (preg_match('/^"(.*)"$/su', $raw, $q)) {
            return trim(stripcslashes($q[1]));
        }
        $raw = preg_replace('/\s+#.*$/', '', $raw) ?? $raw;

        return trim($raw);
    }

    /** Подпись пункта select ядра — до 120 символов. */
    private static function shorten(string $text): string
    {
        return mb_strlen($text) > 120 ? mb_substr($text, 0, 119) . '…' : $text;
    }
}
