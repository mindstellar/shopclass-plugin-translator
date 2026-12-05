<?php
/*
 * This file is part of the Translator plugin for Shopclass.
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\translator;

use mindstellar\utility\FileSystem;
use Throwable;

/**
 * Keeps core.pot and messages.pot made from core's own files, because the core updater does not
 * update oc-content/languages/. A note beside them says which core version they were made for.
 */
final class CoreTemplates
{
    public const STAMP = 'core-templates.json';

    /** The core version the templates in $dir were made for, or '' when there are none. */
    public static function builtFor(string $dir): string
    {
        $stamp = self::stamp($dir);
        if (($stamp['ok'] ?? false) !== true) {
            return '';
        }
        foreach (TemplateBuilder::CORE_DOMAINS as $domain) {
            if (!is_file(self::path($dir, $domain))) {
                return '';
            }
        }

        return is_string($stamp['version'] ?? null) ? $stamp['version'] : '';
    }

    /**
     * Makes the templates again when core's version is not the one last tried, or always with $force.
     * Returns the count per domain, or null when nothing was done; a failed build is noted, so it is
     * not tried again on every page until the version changes or $force is set.
     *
     * @return array<string, int>|null
     */
    public static function refresh(string $abs, string $dir, string $version, bool $force = false): ?array
    {
        if ($version === '' || $dir === '') {
            return null;
        }
        if (!$force && (self::stamp($dir)['version'] ?? null) === $version) {
            return null;
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(60);
        }
        try {
            $counts = TemplateBuilder::buildCore($abs, $dir);
        } catch (Throwable $e) {
            self::write($dir, ['version' => $version, 'ok' => false]);
            throw $e;
        }
        self::write($dir, ['version' => $version, 'ok' => true, 'counts' => $counts, 'at' => time()]);

        return $counts;
    }

    public static function path(string $dir, string $domain): string
    {
        return rtrim($dir, '/') . '/' . $domain . '.pot';
    }

    private static function stamp(string $dir): array
    {
        $file = rtrim($dir, '/') . '/' . self::STAMP;
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($data) ? $data : [];
    }

    private static function write(string $dir, array $data): void
    {
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        FileSystem::writeAtomic(rtrim($dir, '/') . '/' . self::STAMP, (string) json_encode($data), 0644);
    }
}
