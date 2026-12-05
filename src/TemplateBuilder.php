<?php
/*
 * This file is part of the Translator plugin for Shopclass.
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\translator;

use FilesystemIterator;
use Gettext\Extractors\PhpCode;
use Gettext\Generators\Po;
use Gettext\Translations;
use mindstellar\utility\FileSystem;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * Makes a .pot for a theme or plugin that ships none, from the texts its PHP files pass to
 * core's translation functions with its own domain. It also makes core's own core.pot and messages.pot.
 */
final class TemplateBuilder
{
    public const MAX_FILES = 3000;
    public const MAX_FILE_BYTES = 1048576;
    public const MAX_TOTAL_BYTES = 20971520;
    public const SKIP_DIRS = ['vendor', 'node_modules', 'tests', '.git'];

    /** The core folders core's own .pot files are made from. */
    public const CORE_DIRS = ['oc-includes', 'oc-admin'];
    public const CORE_DOMAINS = ['core', 'messages'];

    /** Core's translation functions: [text arg, plural arg or null, context arg or null, domain arg or null for messages]. */
    private const FUNCTIONS = [
        '__'  => [0, null, null, 1],
        '_e'  => [0, null, null, 1],
        '_n'  => [0, 1, null, 3],
        '_x'  => [0, null, 1, 2],
        '_ex' => [0, null, 1, 2],
        '_m'  => [0, null, null, null],
        '_mn' => [0, 1, null, null],
        '_mx' => [0, null, 1, null],
    ];

    /** Writes the template to $target and returns how many texts it has; nothing is written when it has none. */
    public static function build(string $folder, string $domain, string $target): int
    {
        if ($target === '') {
            throw new RuntimeException('No place to write the template');
        }
        $t = self::scan($folder, $domain);
        $n = count($t);
        if ($n === 0) {
            return 0;
        }
        self::write($t, $target);

        return $n;
    }

    /**
     * Writes core.pot and messages.pot made from core's files under $abs into $dir, in one pass.
     *
     * @return array<string, int> the count of texts per domain
     */
    public static function buildCore(string $abs, string $dir): array
    {
        $root = $abs === '' ? false : realpath($abs);
        if ($root === false || $dir === '') {
            throw new RuntimeException('No core folder or no place to write the templates');
        }
        $all = [];
        foreach (self::CORE_DOMAINS as $domain) {
            $all[$domain] = new Translations();
            $all[$domain]->setHeader('Project-Id-Version', 'Shopclass');
            $all[$domain]->setPluralForms(2, '(n != 1)');
        }
        foreach (self::CORE_DIRS as $sub) {
            if (!is_dir($root . '/' . $sub)) {
                throw new RuntimeException('Core folder ' . $sub . ' is missing');
            }
            foreach (self::files($root . '/' . $sub) as $rel) {
                self::collect((string) file_get_contents($root . '/' . $sub . '/' . $rel), $sub . '/' . $rel, $all);
            }
        }
        $counts = [];
        foreach ($all as $domain => $t) {
            if (count($t) === 0) {
                throw new RuntimeException('No ' . $domain . ' texts found in ' . $root);
            }
            $counts[$domain] = count($t);
        }
        foreach ($all as $domain => $t) {
            self::write($t, rtrim($dir, '/') . '/' . $domain . '.pot');
        }

        return $counts;
    }

    private static function write(Translations $t, string $target): void
    {
        $dir = dirname($target);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not write ' . $dir);
        }
        if (!FileSystem::writeAtomic($target, Po::toString($t), 0644)) {
            throw new RuntimeException('Could not write ' . $target);
        }
    }

    public static function scan(string $folder, string $domain): Translations
    {
        $t = new Translations();
        $t->setHeader('Project-Id-Version', $domain);
        $t->setPluralForms(2, '(n != 1)');
        $root = $folder === '' ? false : realpath($folder);
        if ($root === false || !is_dir($root) || $domain === '') {
            return $t;
        }
        foreach (self::files($root) as $rel) {
            self::scanCode((string) file_get_contents($root . '/' . $rel), $rel, $domain, $t);
        }

        return $t;
    }

    /** @return string[] PHP files under $root, relative and sorted, that stay inside it. */
    public static function files(string $root): array
    {
        $root = rtrim($root, '/');
        $dirs = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            static function (SplFileInfo $f): bool {
                return $f->isDir() ? !in_array($f->getFilename(), self::SKIP_DIRS, true) : true;
            }
        );
        $out   = [];
        $seen  = 0;
        $bytes = 0;
        // SELF_FIRST visits folders too, so a tree of empty folders also counts toward the cap.
        foreach (new RecursiveIteratorIterator($dirs, RecursiveIteratorIterator::SELF_FIRST) as $f) {
            if (count($out) >= self::MAX_FILES || ++$seen > self::MAX_FILES * 10) {
                break;
            }
            if (!$f instanceof SplFileInfo || strtolower($f->getExtension()) !== 'php') {
                continue;
            }
            $real = realpath($f->getPathname());
            if ($real === false || strncmp($real, $root . '/', strlen($root) + 1) !== 0 || !is_file($real)
                || filesize($real) > self::MAX_FILE_BYTES) {
                continue;
            }
            $bytes += (int) filesize($real);
            if ($bytes > self::MAX_TOTAL_BYTES) {
                break;
            }
            $out[] = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
        }
        sort($out);

        return $out;
    }

    public static function scanCode(string $code, string $file, string $domain, Translations $t): void
    {
        self::collect($code, $file, [$domain => $t]);
    }

    /** @param array<string, Translations> $into the templates to fill, by domain */
    private static function collect(string $code, string $file, array $into): void
    {
        $tokens = @token_get_all($code);
        $count  = count($tokens);
        $prev   = null;
        for ($i = 0; $i < $count; $i++) {
            $tok = $tokens[$i];
            if (is_array($tok) && in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $before = $prev;
            $prev   = $tok;
            if (!is_array($tok) || !in_array($tok[0], self::nameTokens(), true)) {
                continue;
            }
            $name = strtolower(ltrim($tok[1], '\\'));
            if (!isset(self::FUNCTIONS[$name]) || self::isNotACall($before)) {
                continue;
            }
            $open = self::next($tokens, $i + 1);
            if ($open === null || $tokens[$open] !== '(') {
                continue;
            }
            $args = self::args($tokens, $open + 1);
            [$textAt, $pluralAt, $contextAt, $domainAt] = self::FUNCTIONS[$name];
            if ($domainAt === null) {
                $callDomain = 'messages';
            } else {
                $callDomain = array_key_exists($domainAt, $args) ? self::literal($args[$domainAt]) : 'core';
            }
            if ($callDomain === null || !isset($into[$callDomain])) {
                continue;
            }
            $t = $into[$callDomain];
            $text    = self::literal($args[$textAt] ?? []);
            $plural  = $pluralAt === null ? '' : self::literal($args[$pluralAt] ?? []);
            $context = $contextAt === null ? '' : self::literal($args[$contextAt] ?? []);
            if ($text === null || $text === '' || $plural === null || $context === null) {
                continue;
            }
            $entry = $t->find($context, $text) ?: $t->insert($context, $text, $plural);
            if ($plural !== '' && !$entry->hasPlural()) {
                $entry->setPlural($plural);
            }
            $entry->addReference($file, (int) $tok[2]);
        }
    }

    /** @return int[] */
    private static function nameTokens(): array
    {
        return defined('T_NAME_FULLY_QUALIFIED') ? [T_STRING, T_NAME_FULLY_QUALIFIED] : [T_STRING];
    }

    /** A method, a static call, a definition or `new` uses the same name for something else. */
    private static function isNotACall($before): bool
    {
        if (!is_array($before)) {
            return false;
        }
        $not = [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST];
        if (defined('T_NULLSAFE_OBJECT_OPERATOR')) {
            $not[] = T_NULLSAFE_OBJECT_OPERATOR;
        }

        return in_array($before[0], $not, true);
    }

    private static function next(array $tokens, int $i): ?int
    {
        for ($n = count($tokens); $i < $n; $i++) {
            $tok = $tokens[$i];
            if (!is_array($tok) || !in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                return $i;
            }
        }

        return null;
    }

    /** @return array<int, array> the significant tokens of each argument */
    private static function args(array $tokens, int $i): array
    {
        $args  = [];
        $arg   = [];
        $depth = 0;
        for ($n = count($tokens); $i < $n; $i++) {
            $tok = $tokens[$i];
            if (is_array($tok)) {
                if (!in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    $arg[] = $tok;
                }
                if (in_array($tok[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                    $depth++;
                }
                continue;
            }
            if ($depth === 0 && ($tok === ',' || $tok === ')')) {
                if ($arg !== [] || $tok === ',') {
                    $args[] = $arg;
                }
                $arg = [];
                if ($tok === ')') {
                    break;
                }
                continue;
            }
            if (in_array($tok, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($tok, [')', ']', '}'], true)) {
                $depth--;
            }
            $arg[] = $tok;
        }

        return $args;
    }

    /** The text of an argument made only of plain string literals, joined with `.`, else null. */
    private static function literal(array $arg): ?string
    {
        if (count($arg) % 2 === 0) {
            return null;
        }
        $text = '';
        foreach ($arg as $i => $tok) {
            if ($i % 2 === 1) {
                if ($tok !== '.') {
                    return null;
                }
            } elseif (!is_array($tok) || $tok[0] !== T_CONSTANT_ENCAPSED_STRING) {
                return null;
            } else {
                $text .= PhpCode::convertString($tok[1]);
            }
        }

        return $text;
    }
}
