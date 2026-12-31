<?php

namespace Catalog;

use PluginContext;

/**
 * Регистрирует настраиваемые поля разделов в редакторе страницы ядра.
 * Один ключ поля может встречаться в нескольких разделах — условия section объединяются.
 */
final class FieldsRegistrar
{
    public function __construct(
        private PluginContext $plugin,
        private Settings $settings,
    ) {
    }

    public function register(): void
    {
        /** @var array<string, array<string, mixed>> $byKey */
        $byKey = [];
        foreach ($this->settings->sections() as $sectionSlug => $section) {
            foreach ($section['fields'] as $field) {
                $key = $field['key'];
                if (!isset($byKey[$key])) {
                    $byKey[$key] = [
                        'type' => $field['type'],
                        'label' => $field['label'],
                        'options' => $field['options'],
                        'sections' => [],
                    ];
                } elseif ($byKey[$key]['type'] !== $field['type']) {
                    throw new \LogicException('Поле «' . $key . '» объявлено с разными типами в настройках каталога');
                }
                $byKey[$key]['sections'][] = $sectionSlug;
                if (($field['picker'] ?? null) === Settings::PICKER_CONFIGURATORS) {
                    $byKey[$key]['picker'] = true;
                }
            }
        }

        $picker = new ConfiguratorPicker($this->plugin);
        $serviceOptions = null;
        $serviceFields = [];
        $serviceLoaded = false;

        foreach ($byKey as $key => $field) {
            if (!$serviceLoaded) {
                $serviceOptions = $picker->serviceOptions();
                $serviceFields = $serviceOptions === null ? [] : $this->serviceFields();
                $serviceLoaded = true;
            }
            $isPicker = !empty($field['picker']) || in_array((string) $key, $serviceFields, true);
            if ($isPicker) {
                if ($serviceOptions === null) {
                    // службы нет: поле не показываем, сохранённое значение при сохранении страницы не меняется
                    continue;
                }
                $sections = array_values(array_unique($field['sections']));
                $this->plugin->registerPageField((string) $key, [
                    'type' => 'select',
                    'label' => $field['label'],
                    'translatable' => false,
                    'placement' => 'aside',
                    'show_when' => ['section' => $sections],
                    'options' => $picker->options((string) $key, $serviceOptions, $sections),
                    'validate' => static fn(mixed $value, array $page): ?string => $picker->validate((string) $key, $value, $page, $serviceOptions, $field['label']),
                ]);
                continue;
            }
            $spec = [
                'type' => $field['type'],
                'label' => $field['label'],
                // с 0.3.0: текст переводится, остальные типы (ссылки, выбор, числа, флажки) — общие с оригиналом
                'translatable' => in_array($field['type'], ['text', 'textarea'], true),
                'placement' => 'aside',
                'show_when' => [
                    'section' => array_values(array_unique($field['sections'])),
                ],
            ];
            if ($field['type'] === 'select' && $field['options'] !== []) {
                $spec['options'] = $field['options'];
            }
            $this->plugin->registerPageField($key, $spec);
        }
    }

    /**
     * Ключи полей, которые служба configurators называет своими (configuratorFields()), — чтобы поле стало
     * списком без правки настроек каталога.
     *
     * @return list<string>
     */
    private function serviceFields(): array
    {
        try {
            $service = $this->plugin->service('configurators');
            if ($service === null || !method_exists($service, 'configuratorFields')) {
                return [];
            }
            $keys = $service->configuratorFields();
        } catch (\Throwable) {
            return [];
        }

        return is_array($keys) ? array_values(array_filter($keys, 'is_string')) : [];
    }
}
