<?php
/** @var PluginContext $plugin */
/** @var string $slug */
/** @var string $sectionSlug */
/** @var string $mediaDir */
/** @var list<array{path: string, url: string, thumb_url: string}> $items */
/** @var array{driver: string, webp: bool}|null $caps */
?>
<div
    class="cat-gallery"
    data-catalog-gallery
    data-slug="<?= PluginContext::e($slug) ?>"
    data-upload-url="<?= PluginContext::e($plugin->adminUrl('/gallery/' . $slug . '/upload')) ?>"
    data-reorder-url="<?= PluginContext::e($plugin->adminUrl('/gallery/' . $slug . '/reorder')) ?>"
    data-delete-url="<?= PluginContext::e($plugin->adminUrl('/gallery/' . $slug . '/delete')) ?>"
    data-csrf="<?= PluginContext::e($plugin->csrfToken()) ?>"
>
    <?php if ($caps === null): ?>
        <p class="mc-note"><?= PluginContext::e(\Catalog\ImageProcessor::unavailableMessage()) ?></p>
    <?php else: ?>
        <p class="mc-hint">Раздел <?= PluginContext::e($sectionSlug) ?>, медиа <?= PluginContext::e($mediaDir) ?>. Первое фото — главное (карточка на сайте), порядок — перетаскиванием. Для удаления отметьте фото флажками. Обработчик: <?= PluginContext::e($caps['driver']) ?>.</p>
        <div class="cat-gallery__toolbar">
            <label class="mc-btn">
                Загрузить
                <input type="file" accept="image/jpeg,image/png,image/webp,image/gif" hidden data-catalog-upload multiple>
            </label>
            <?php if (!empty($cloneUrl)): ?>
                <button type="button" class="mc-btn mc-btn--quiet" data-catalog-clone-page data-clone-url="<?= PluginContext::e($cloneUrl) ?>" data-title="<?= PluginContext::e($pageTitle) ?>">Клонировать…</button>
            <?php endif; ?>
            <span class="mc-muted" data-catalog-status role="status"></span>
        </div>
    <?php endif; ?>

    <div class="cat-gallery__bulk" data-catalog-bulk<?= $items === [] ? ' hidden' : '' ?>>
        <span data-catalog-count>Выбрано: 0</span>
        <button type="button" class="mc-btn mc-btn--quiet mc-btn--danger-text" data-catalog-delete-selected disabled>Удалить выбранные (0)</button>
        <button type="button" class="mc-btn mc-btn--quiet" data-catalog-clear disabled>Снять выбор</button>
    </div>

    <ul class="cat-gallery__list" data-catalog-list>
        <?php foreach ($items as $i => $item): ?>
            <li class="cat-gallery__item<?= $i === 0 ? ' is-primary' : '' ?>" draggable="true" data-path="<?= PluginContext::e($item['path']) ?>">
                <img src="<?= PluginContext::e($item['thumb_url']) ?>" alt="" width="96" height="96" loading="lazy" draggable="false">
                <label class="cat-gallery__pick" title="Выбрать">
                    <input type="checkbox" data-catalog-pick aria-label="Выбрать фото <?= $i + 1 ?>">
                </label>
            </li>
        <?php endforeach; ?>
    </ul>
    <p class="mc-muted" data-catalog-empty<?= $items === [] ? '' : ' hidden' ?>>Пока нет изображений. Загрузите фото или впишите пути вручную в images:.</p>
</div>
<script src="<?= PluginContext::e($plugin->assetUrl('admin.js')) ?>"></script>
<link rel="stylesheet" href="<?= PluginContext::e($plugin->assetUrl('admin.css')) ?>">
