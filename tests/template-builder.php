<?php
/*
 * This file is part of the Translator plugin for Shopclass.
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';

use Gettext\Translations;
use mindstellar\translator\TemplateBuilder;

$fixture = realpath(__DIR__ . '/fixtures/template');

harness_section('scan');
$t     = TemplateBuilder::scan($fixture, 'tplfix');
$texts = [];
foreach ($t as $entry) {
    $texts[] = $entry->getOriginal();
}
sort($texts);
pin('only literal texts with the domain are kept', [
    '%d item',
    'Fully qualified',
    'Hello',
    "It's \"quoted\" and a \\ backslash",
    "Line one\nLine two\t\"tab\"",
    'Post',
], $texts);
check('another domain is skipped', $t->find('', 'Other domain') === false);
check('a call with no domain is core, so skipped', $t->find('', 'Core text') === false);
check('a joined text is skipped', $t->find('', 'Joined ') === false);
check('a variable domain is skipped', $t->find('', 'Domain is a variable') === false);
check('methods and static calls are skipped', $t->find('', 'Method call') === false && $t->find('', 'Static call') === false);
check('vendor/ and tests/ are skipped', $t->find('', 'From vendor') === false && $t->find('', 'From tests') === false);
pin('_n keeps the plural', '%d items', $t->find('', '%d item') ? $t->find('', '%d item')->getPlural() : null);
pin('_x keeps the context', 'Post', $t->find('verb', 'Post') ? $t->find('verb', 'Post')->getOriginal() : null);
$refs = $t->find('', 'Hello') ? $t->find('', 'Hello')->getReferences() : [];
pin('references are relative file and line', [['inc/escapes.php', 4], ['index.php', 5]], array_values($refs));
pin('another domain gives nothing', 0, count(TemplateBuilder::scan($fixture, 'nothing-here')));
pin('a missing folder gives nothing', 0, count(TemplateBuilder::scan($fixture . '/no-such-dir', 'tplfix')));
pin('an empty folder path is not the working folder', 0, count(TemplateBuilder::scan('', 'translator')));

harness_section('files');
pin('PHP files only, skip folders left out', ['inc/escapes.php', 'index.php'], TemplateBuilder::files($fixture));
$outside = tmpdir();
file_put_contents($outside . '/secret.php', "<?php echo __('Outside', 'tplfix');");
mkdir($outside . '/dir');
file_put_contents($outside . '/dir/more.php', "<?php echo __('Outside dir', 'tplfix');");
$linked = tmpdir();
copy($fixture . '/index.php', $linked . '/index.php');
symlink($outside . '/secret.php', $linked . '/secret.php');
symlink($outside . '/dir', $linked . '/dir');
pin('symlinks leaving the folder are not read', ['index.php'], TemplateBuilder::files($linked));
check('their texts are not in the template', TemplateBuilder::scan($linked, 'tplfix')->find('', 'Outside') === false);

harness_section('build');
$target = tmpdir() . '/templates/plugin-tplfix.pot';
pin('build returns the count', 6, TemplateBuilder::build($fixture, 'tplfix', $target));
$pot = (string) file_get_contents($target);
check('the header says UTF-8', strpos($pot, '"Content-Type: text/plain; charset=UTF-8\n"') !== false);
check('quotes and backslashes are escaped', strpos($pot, 'msgid "It\'s \"quoted\" and a \\\\ backslash"') !== false, $pot);
check('a newline is escaped', strpos($pot, '"Line one\n"') !== false && strpos($pot, '"Line two\t\"tab\""') !== false, $pot);
check('the plural has msgid_plural', strpos($pot, 'msgid_plural "%d items"') !== false);
check('references are written', strpos($pot, '#: inc/escapes.php:4') !== false);
$back = Translations::fromPoFile($target);
pin('the file reads back with every text', 6, count($back));
pin('escapes survive a read back', "Line one\nLine two\t\"tab\"", $back->find('', "Line one\nLine two\t\"tab\"") ? $back->find('', "Line one\nLine two\t\"tab\"")->getOriginal() : null);
$none = dirname($target) . '/plugin-none.pot';
pin('no texts gives 0', 0, TemplateBuilder::build($fixture, 'nothing-here', $none));
check('and writes no file', !is_file($none));

harness_section('caps');
$big = tmpdir();
file_put_contents($big . '/big.php', "<?php echo __('Big', 'tplfix');\n" . str_repeat('// pad' . "\n", (int) (TemplateBuilder::MAX_FILE_BYTES / 7) + 10));
pin('a file over the size cap is skipped', [], TemplateBuilder::files($big));

harness_section('buildCore');
$coreFixture = realpath(__DIR__ . '/fixtures/core');
$coreOut     = tmpdir() . '/templates';
$counts      = TemplateBuilder::buildCore($coreFixture, $coreOut);
$texts = static function (string $file): array {
    $out = [];
    foreach (Translations::fromPoFile($file) as $entry) {
        $out[] = ($entry->getContext() !== '' ? $entry->getContext() . '|' : '') . $entry->getOriginal();
    }
    sort($out);

    return $out;
};
pin('core gets __, _e, _n and joined texts', ['%d file', 'Core text', 'Joined text'], $texts($coreOut . '/core.pot'));
pin('messages gets _m, _mn, _mx and the messages domain', ['%d listing', 'Add a price.', 'Publish', 'Sent to messages', 'verb|Post'], $texts($coreOut . '/messages.pot'));
pin('the counts are returned', ['core' => 3, 'messages' => 5], $counts);
$back = Translations::fromPoFile($coreOut . '/messages.pot');
pin('_mn keeps the plural', '%d listings', $back->find('', '%d listing') ? $back->find('', '%d listing')->getPlural() : null);
pin('references start at the core folder', [['oc-includes/hBilling.php', '2']], array_values($back->find('', 'Publish') ? $back->find('', 'Publish')->getReferences() : []));
check('a missing core folder throws', (static function () use ($coreOut): bool {
    try {
        TemplateBuilder::buildCore(tmpdir(), $coreOut . '-none');
    } catch (RuntimeException $e) {
        return !is_dir($coreOut . '-none');
    }

    return false;
})());

// The real core tree, when the checkout has one: one pass must stay fast and match core's own lists closely.
$real = rtrim((string) (getenv('SHOPCLASS_CORE') ?: dirname(__DIR__) . '/../shopclass'), '/');
if (is_dir($real . '/oc-includes') && is_file($real . '/oc-content/languages/messages.pot')) {
    $started = microtime(true);
    $realOut = tmpdir();
    $counts  = TemplateBuilder::buildCore($real, $realOut);
    $took    = microtime(true) - $started;
    echo sprintf("  core tree: %.2fs, %d core, %d messages\n", $took, $counts['core'], $counts['messages']);
    check('the core tree builds in under 10 seconds', $took < 10, (string) $took);
    foreach (['core', 'messages'] as $domain) {
        $shipped = count(Translations::fromPoFile($real . '/oc-content/languages/' . $domain . '.pot'));
        check($domain . ' has about as many texts as core ships', abs($counts[$domain] - $shipped) <= max(20, (int) ($shipped * 0.05)), $counts[$domain] . ' vs ' . $shipped);
    }
}

exit(harness_result());
