<?php

/**
 * Extracts the methods of the Telegram Bot API from its documentation page
 *
 *     php tools/bot-api-spec.php [api.html] > tools/bot-api.json
 *
 * Without an argument the page is downloaded from core.telegram.org. The JSON
 * lists the update types, and every method with its parameters and the kind
 * of result it returns; tests/Unit/BotApiCoverageTest.php checks the library
 * against it.
 */

declare(strict_types=1);

(static function (array $argv): void {
    $apiUrl = 'https://core.telegram.org/bots/api';

    $extractParameters = static function (DOMElement $table): array {
        $parameters = [];

        foreach ($table->getElementsByTagName('tr') as $row) {
            $cells = $row->getElementsByTagName('td');

            if ($cells->length < 3) {
                continue;
            }

            $parameters[trim((string) $cells->item(0)?->textContent)] = [
                'type' => trim((string) $cells->item(1)?->textContent),
                'required' => trim((string) $cells->item(2)?->textContent) === 'Yes',
            ];
        }

        return $parameters;
    };

    $extractFields = static function (DOMElement $heading) use ($extractParameters): array {
        for (
            $node = $heading->nextElementSibling;
            $node !== null && $node->nodeName !== 'h4';
            $node = $node->nextElementSibling
        ) {
            if ($node->nodeName === 'table') {
                return array_map(static fn(array $field): string => $field['type'], $extractParameters($node));
            }
        }

        return [];
    };

    $returnKind = static function (string $description): string {
        $sentences = preg_split('/(?<=\.)\s+/', trim($description));
        $returns = '';

        foreach ($sentences === false ? [] : $sentences as $sentence) {
            if (preg_match('/\breturn(s|ed)?\b/i', $sentence) === 1) {
                $returns .= ' ' . $sentence;
            }
        }

        return match (true) {
            preg_match('/otherwise,?\s+True/i', $returns) === 1 => 'object|true',
            preg_match('/\bArray of\b/', $returns) === 1 => 'list',
            preg_match('/Returns True\b|True is returned/i', $returns) === 1 => 'bool',
            preg_match('/\bInt\b|\binteger\b/i', $returns) === 1 => 'int',
            preg_match('/\bString\b|as a string|link as String|string on success/i', $returns) === 1 => 'string',
            default => 'object',
        };
    };

    $extractVersion = static function (string $html): string {
        return preg_match('/Bot API (\d+\.\d+)/', $html, $match) === 1 ? $match[1] : 'unknown';
    };

    $extractSpec = static function (string $html) use (
        $extractFields,
        $extractParameters,
        $returnKind,
        $extractVersion,
    ): array {
        $document = new DOMDocument();
        @$document->loadHTML($html, LIBXML_NOERROR);

        $methods = [];
        $updates = [];

        foreach ($document->getElementsByTagName('h4') as $heading) {
            $name = trim($heading->textContent);

            // The fields of the Update object are the update types
            if ($name === 'Update') {
                $updates = $extractFields($heading);
                unset($updates['update_id']);
                continue;
            }

            // Methods are lowerCamelCase, types are UpperCamelCase
            if (preg_match('/^[a-z][A-Za-z]+$/', $name) !== 1) {
                continue;
            }

            $description = '';
            $parameters = [];

            for (
                $node = $heading->nextElementSibling;
                $node !== null && !in_array($node->nodeName, ['h3', 'h4'], true);
                $node = $node->nextElementSibling
            ) {
                if ($node->nodeName === 'p') {
                    $description .= ' ' . $node->textContent;
                } elseif ($node->nodeName === 'table') {
                    $parameters = $extractParameters($node);
                }
            }

            $methods[$name] = ['returns' => $returnKind($description), 'parameters' => $parameters];
        }

        ksort($methods);

        return ['version' => $extractVersion($html), 'updates' => $updates, 'methods' => $methods];
    };

    $source = $argv[1] ?? $apiUrl;
    $html = @file_get_contents($source);

    if ($html === false || $html === '') {
        fwrite(STDERR, "Unable to read $source\n");
        exit(1);
    }

    // Every array is a map: keep empty ones as objects
    echo json_encode(
        $extractSpec($html),
        JSON_FORCE_OBJECT | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
    ), "\n";
})($argv ?? []);
