<?php
/*
 * This file is part of the Translator plugin for Shopclass.
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\translator\admin;

use Gettext\Generators\Po;
use Gettext\Translations;
use InvalidArgumentException;
use mindstellar\location\LocationNameQuery;
use mindstellar\location\LocationService;
use mindstellar\translator\CustomStore;
use mindstellar\translator\Source;
use Params;
use Throwable;

/** An admin list backed by core's place names. No template, custom file or sync state. */
final class Places
{
    public static function available(): bool
    {
        return class_exists(LocationNameQuery::class)
            && method_exists(LocationService::class, 'saveName')
            && method_exists(LocationService::class, 'resetName');
    }

    /** Only the picker needs a Source. Never add this to the catalogue of files. */
    public static function source(): Source
    {
        return new Source('places', 'places', 'places', __('Place names', 'translator'), null, '', '');
    }

    public static function filters(): array
    {
        $country = strtoupper(Params::getParamString('country'));
        return [
            'level' => Params::getParamEnum('level', ['city', 'region', 'country'], 'city'),
            'country' => preg_match('/^[A-Z]{2}$/D', $country) ? $country : '',
            'sort' => Params::getParamEnum('sort', ['named', 'missing'], 'named'),
            'cursor' => substr(Params::getParamString('cursor', false, false, false), 0, 1024),
        ];
    }

    public static function view(array $state): array
    {
        $query = new LocationNameQuery();
        $listing = $query->page($state['locale'], $state['level'], $state['country'], $state['q'],
            $state['filter'] === 'changed', $state['cursor'], $state['sort']);

        return [
            'listing' => $listing,
            'countries' => $query->countries(),
            'urls' => [
                'post' => osc_route_admin_url(Screen::ROUTE),
                'sort' => Screen::url(['sort' => $state['sort'] === 'named' ? 'missing' : 'named', 'cursor' => ''] + $state),
                'download' => Screen::url($state, [Screen::ACTION => 'download']),
            ],
        ];
    }

    /** The caller has checked the administrator, request method and CSRF token. */
    public static function write(string $action, array $state): void
    {
        $locale = $state['locale'];
        try {
            if ($action === 'upload') {
                $file = Params::getFiles('file');
                $error = PoUpload::fileError(is_array($file) ? $file : []);
                if ($error !== null) {
                    throw new InvalidArgumentException($error);
                }
                $result = self::upload((string) $file['tmp_name'], $locale);
                $message = sprintf(__('Saved %1$d names. Skipped %2$d unmatched places and %3$d invalid entries.', 'translator'),
                    $result['saved'], $result['unmatched'], $result['invalid']);
            } else {
                $id = Params::getParamString('place_id');
                $service = new LocationService();
                if ($action === 'save') {
                    $name = trim(Params::getParamString('place_name', false, false, false));
                    if ($name === '' || strip_tags($name) !== $name) {
                        throw new InvalidArgumentException(__('Enter a plain name or use Reset to Wikidata.', 'translator'));
                    }
                    $service->saveName($state['level'], $id, $locale, $name);
                    $message = __('Place name saved.', 'translator');
                } elseif ($action === 'reset') {
                    $service->resetName($state['level'], $id, $locale);
                    $message = __('Place name reset.', 'translator');
                } else {
                    throw new InvalidArgumentException(__('Unknown place action.', 'translator'));
                }
            }
            osc_add_flash_ok_message(osc_esc_html($message), 'admin');
        } catch (InvalidArgumentException $e) {
            osc_add_flash_error_message(osc_esc_html($e->getMessage()), 'admin');
        } catch (Throwable $e) {
            osc_add_flash_error_message(osc_esc_html(__('Could not save place names.', 'translator')), 'admin');
        }
        osc_redirect_to(Screen::url($state));
    }

    public static function download(string $locale): void
    {
        header('Content-Type: text/x-gettext-translation; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . Export::fileName($locale, 'places') . '"');
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        foreach (self::po($locale, (new LocationNameQuery())->changes($locale)) as $part) {
            echo $part;
        }
        exit;
    }

    /** Stream one gettext entry at a time with a single header for the whole language. */
    public static function po(string $locale, iterable $rows): \Generator
    {
        $header = CustomStore::catalogue($locale, '', 'places');
        $header->deleteHeader('Plural-Forms');
        $header->setHeader('X-Translator-Source', 'places');
        $header->setHeader('Project-Id-Version', 'places');
        $preamble = Po::toString($header);
        yield $preamble;
        foreach ($rows as $row) {
            $code = strtoupper($row['country']);
            $context = $row['type'] . ':' . $code;
            if ($row['type'] !== 'country') {
                if ((int) $row['source_id'] <= 0) {
                    continue;
                }
                $context .= ':' . $row['source_id'];
            }
            $ref = self::reference($row);
            if ($ref === null) {
                continue;
            }
            $catalogue = clone $header;
            $tr = CustomStore::insert($catalogue, [
                'context' => $context, 'original' => $row['stored'], 'plural' => null,
                'text' => [$row['name']], 'references' => [$ref],
            ]);
            if ($row['pack'] !== null) {
                $tr->addExtractedComment(CustomStore::COMMENT . str_replace(["\r", "\n"], ' ', $row['pack']));
            }
            yield substr(Po::toString($catalogue), strlen($preamble)) . "\n";
        }
    }

    private static function reference(array $row): ?string
    {
        $parts = [strtoupper($row['country'])];
        if ($row['region_slug'] !== null) {
            $parts[] = $row['region_slug'];
        }
        $parts[] = $row['slug'];
        foreach ($parts as $part) {
            if ($part === '' || preg_match('~[\s/:]~', $part)) {
                return null;
            }
        }
        return implode('/', $parts);
    }

    /** Use the reference as a second check on a Wikidata ID from another installation. */
    private static function match(string $context, array $references, string $locale): ?array
    {
        if (!preg_match('/^(country|region|city):([A-Z]{2})(?::([1-9][0-9]{0,9}))?$/D', $context, $m)
            || ($m[1] === 'country') === isset($m[3]) || count($references) !== 1) {
            return null;
        }
        $row = (new LocationNameQuery())->source($m[1], $m[2], (int) ($m[3] ?? 0), $locale);
        if ($row === null || self::reference($row) !== $references[0][0] || $references[0][1] !== null) {
            return null;
        }
        return [$m[1], $row['id']];
    }

    /** Parse the blank-line separated blocks our gettext writer emits, keeping memory bounded. */
    private static function blocks(string $path): \Generator
    {
        $file = new \SplFileObject($path, 'rb');
        $block = '';
        foreach ($file as $line) {
            if (trim((string) $line) !== '') {
                if (strlen($block) <= 16384) {
                    $block .= substr($line, 0, 16385);
                }
            } elseif ($block !== '') {
                yield $block;
                $block = '';
            }
        }
        if ($block !== '') {
            yield $block;
        }
    }

    public static function upload(string $path, string $locale): array
    {
        $result = ['saved' => 0, 'unmatched' => 0, 'invalid' => 0];
        $service = new LocationService();
        $header = false;
        foreach (self::blocks($path) as $block) {
            if (!$header) {
                $po = Translations::fromPoString(preg_replace('/^\xEF\xBB\xBF/', '', $block));
                if ($po->getHeader('Language') !== $locale || $po->getDomain() !== 'places') {
                    throw new InvalidArgumentException(__('Choose a place names file for this language.', 'translator'));
                }
                $header = true;
                continue;
            }
            if (strlen($block) > 16384 || preg_match('//u', $block) !== 1) {
                $result['invalid']++;
                continue;
            }
            try {
                $entries = Translations::fromPoString($block);
            } catch (Throwable $e) {
                $result['invalid']++;
                continue;
            }
            if (count($entries) !== 1) {
                $result['invalid']++;
                continue;
            }
            foreach ($entries as $tr) {
                $name = trim((string) $tr->getTranslation());
                if ($tr->getOriginal() === '' || $tr->isDisabled() || $tr->hasPlural() || in_array('fuzzy', $tr->getFlags(), true)
                    || $name === '' || strip_tags($name) !== $name || mb_strlen($name) > 100) {
                    $result['invalid']++;
                    continue;
                }
                $match = self::match((string) $tr->getContext(), $tr->getReferences(), $locale);
                if ($match === null) {
                    $result['unmatched']++;
                    continue;
                }
                $service->saveName($match[0], $match[1], $locale, $name);
                $result['saved']++;
            }
        }
        if (!$header) {
            throw new InvalidArgumentException(__('Choose a place names file for this language.', 'translator'));
        }
        return $result;
    }
}
