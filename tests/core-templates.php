<?php
/*
 * This file is part of the Translator plugin for Shopclass.
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';

use mindstellar\translator\CoreTemplates;
use mindstellar\translator\Sources;
use mindstellar\translator\SourceStrings;

$core = realpath(__DIR__ . '/fixtures/core');
$site = realpath(__DIR__ . '/fixtures/site');
$dir  = tmpdir() . '/templates/';

$sources = static fn (string $version): Sources => new Sources(
    $site . '/oc-content/languages/',
    $site . '/oc-content/themes/',
    $site . '/oc-content/plugins/',
    'demo',
    [],
    null,
    null,
    '',
    $dir,
    $version
);

harness_section('before a build');
pin('nothing is built yet', '', CoreTemplates::builtFor($dir));
pin('core uses the shipped .pot', $site . '/oc-content/languages/core.pot', $sources('7.1.2')->find('core')->potPath());

harness_section('refresh');
pin('a first refresh builds', ['core' => 3, 'messages' => 5], CoreTemplates::refresh($core, $dir, '7.1.2'));
pin('the note names the version', '7.1.2', CoreTemplates::builtFor($dir));
pin('core uses the made template', $dir . 'core.pot', $sources('7.1.2')->find('core')->potPath());
pin('messages uses the made template', $dir . 'messages.pot', $sources('7.1.2')->find('messages')->potPath());
$strings = SourceStrings::read($sources('7.1.2')->find('messages'), 'hi_IN');
check('the messages list has Publish', isset($strings[SourceStrings::key('', 'Publish')]));
check('and Add a price.', isset($strings[SourceStrings::key('', 'Add a price.')]));
pin('another core version uses the shipped .pot', $site . '/oc-content/languages/messages.pot', $sources('7.2.0')->find('messages')->potPath());
pin('no version uses the shipped .pot', $site . '/oc-content/languages/core.pot', $sources('')->find('core')->potPath());

$mtime = filemtime($dir . 'core.pot');
touch($dir . 'core.pot', $mtime - 100);
pin('the same version is not built again', null, CoreTemplates::refresh($core, $dir, '7.1.2'));
clearstatcache();
pin('and the file is left alone', $mtime - 100, filemtime($dir . 'core.pot'));
pin('force builds again', ['core' => 3, 'messages' => 5], CoreTemplates::refresh($core, $dir, '7.1.2', true));
pin('a new core version builds again', ['core' => 3, 'messages' => 5], CoreTemplates::refresh($core, $dir, '7.2.0'));
pin('the note follows the version', '7.2.0', CoreTemplates::builtFor($dir));

harness_section('a failed build');
$threw = false;
try {
    CoreTemplates::refresh(tmpdir(), $dir, '7.3.0');
} catch (RuntimeException $e) {
    $threw = true;
}
check('a failed build throws', $threw);
pin('the made templates are not used for that version', '', CoreTemplates::builtFor($dir));
pin('core falls back to the shipped .pot', $site . '/oc-content/languages/core.pot', $sources('7.3.0')->find('core')->potPath());
pin('it is not tried again on every page', null, CoreTemplates::refresh(tmpdir(), $dir, '7.3.0'));
pin('force tries again', ['core' => 3, 'messages' => 5], CoreTemplates::refresh($core, $dir, '7.3.0', true));
unlink($dir . 'messages.pot');
pin('a missing template is not used', '', CoreTemplates::builtFor($dir));
file_put_contents($dir . CoreTemplates::STAMP, 'not json');
pin('a broken note is no note', '', CoreTemplates::builtFor($dir));
pin('and the next refresh builds', ['core' => 3, 'messages' => 5], CoreTemplates::refresh($core, $dir, '7.3.0'));
pin('no version does nothing', null, CoreTemplates::refresh($core, $dir, ''));

exit(harness_result());
