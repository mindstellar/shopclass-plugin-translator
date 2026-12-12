<?php
/*
 * This file is part of the Translator plugin for Shopclass.
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

use mindstellar\translator\admin\Screen;

if (!defined('ABS_PATH') || osc_is_moderator()) {
    exit;
}

$trFields = static function () use ($trHidden): void {
    foreach ($trHidden as $key => $value) { ?>
        <input type="hidden" name="<?php echo osc_esc_html($key); ?>" value="<?php echo osc_esc_html($value); ?>">
    <?php }
};
$trStored = __('Stored name', 'translator');
$trPack = __('Wikidata name', 'translator');
$trOwn = __('Your name', 'translator');
$trNamed = $trView['sort'] === 'named';
$trSortTitle = $trNamed ? __('Show places without a Wikidata name first', 'translator') : __('Show places with a Wikidata name first', 'translator');
?>
</div>
<div class="osc-toolbar osc-toolbar-between tr-place-files">
    <a class="btn btn-sm btn-dim" id="trDownload" href="<?php echo osc_esc_html($trView['urls']['download']); ?>"><i class="bi bi-download" aria-hidden="true"></i> <?php echo osc_esc_html(__('Download my changes (.po)', 'translator')); ?></a>
    <form method="post" action="<?php echo osc_esc_html($trView['urls']['post']); ?>" enctype="multipart/form-data" class="osc-toolbar-group">
        <?php $trFields(); ?>
        <input type="hidden" name="tr_do" value="upload">
        <input type="file" name="file" accept=".po" required class="form-control form-control-sm" aria-label="<?php echo osc_esc_html(__('Place names file (.po)', 'translator')); ?>">
        <button type="submit" class="btn btn-sm btn-dim"><?php echo osc_esc_html(__('Upload', 'translator')); ?></button>
    </form>
</div>
<p class="tr-note"><?php echo osc_esc_html(__('Search from the start of a stored or displayed name. Downloads include your edits across all countries and place types in this language.', 'translator')); ?></p>
<table class="table tr-table tr-places">
    <thead><tr>
        <th><?php echo osc_esc_html($trStored); ?></th>
        <th class="<?php echo $trNamed ? 'sorting_desc' : 'sorting_asc'; ?>"><a href="<?php echo osc_esc_html($trView['urls']['sort']); ?>" title="<?php echo osc_esc_html($trSortTitle); ?>"><?php echo osc_esc_html($trPack); ?><span class="visually-hidden">. <?php echo osc_esc_html($trSortTitle); ?></span></a></th>
        <th><?php echo osc_esc_html($trOwn); ?></th>
        <th><span class="visually-hidden"><?php echo osc_esc_html(__('Actions', 'translator')); ?></span></th>
    </tr></thead>
    <tbody>
    <?php if (!$trList['rows']) {
        osc_admin_table_empty(4, ['icon' => 'bi-search', 'title' => __('No matching places.', 'translator')]);
    }
    foreach ($trList['rows'] as $trPlace) {
        $trChanged = $trPlace['name'] !== null && $trPlace['name'] !== $trPlace['pack'];
        $trId = (string) $trPlace['id'];
        $trPath = strtoupper($trPlace['country']) . ($trPlace['region_slug'] ? ' / ' . $trPlace['region_slug'] : '');
        ?>
        <tr class="tr-row">
            <td data-col-name="<?php echo osc_esc_html($trStored); ?>"><bdi><?php echo osc_esc_html($trPlace['stored']); ?></bdi><div class="tr-src"><?php echo osc_esc_html($trPath); ?></div></td>
            <td data-col-name="<?php echo osc_esc_html($trPack); ?>"><bdi><?php echo osc_esc_html($trPlace['pack'] ?? '—'); ?></bdi></td>
            <td data-col-name="<?php echo osc_esc_html($trOwn); ?>"><bdi><?php echo osc_esc_html($trChanged ? $trPlace['name'] : '—'); ?></bdi></td>
            <td>
                <details>
                    <summary class="btn btn-sm btn-dim"><?php echo osc_esc_html(__('Edit', 'translator')); ?></summary>
                    <form method="post" action="<?php echo osc_esc_html($trView['urls']['post']); ?>">
                        <?php $trFields(); ?>
                        <input type="hidden" name="place_id" value="<?php echo osc_esc_html($trId); ?>">
                        <label class="tr-label"><?php echo osc_esc_html($trOwn); ?>
                            <input class="form-control form-control-sm" name="place_name" dir="auto" maxlength="100" required value="<?php echo osc_esc_html($trPlace['name'] ?? $trPlace['stored']); ?>">
                        </label>
                        <button class="btn btn-sm btn-primary" type="submit" name="tr_do" value="save"><?php echo osc_esc_html(__('Save', 'translator')); ?></button>
                        <?php if ($trChanged) { ?>
                            <button class="btn btn-sm btn-dim" type="submit" name="tr_do" value="reset" formnovalidate><?php echo osc_esc_html($trPlace['pack'] === null ? __('Use stored name', 'translator') : __('Reset to Wikidata', 'translator')); ?></button>
                        <?php } ?>
                    </form>
                </details>
            </td>
        </tr>
    <?php } ?>
    </tbody>
</table>
<nav class="osc-toolbar osc-toolbar-between" aria-label="<?php echo osc_esc_html(__('Place names', 'translator')); ?>">
    <?php foreach (['previous' => __('Previous', 'translator'), 'next' => __('Next', 'translator')] as $trDir => $trWord) {
        if ($trList[$trDir] !== '') { ?>
            <a class="btn btn-sm btn-dim" rel="<?php echo osc_esc_html($trDir); ?>" href="<?php echo osc_esc_html(Screen::url(['cursor' => $trList[$trDir]] + $trView)); ?>"><?php echo osc_esc_html($trWord); ?></a>
        <?php }
    } ?>
</nav>
</div>
