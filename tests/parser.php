<?php
/*
 * Copyright (c)  PHPLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

use MageLens\TwigCodeCoverage\TemplateParser;
use Twig\Environment;
use Twig\Error\SyntaxError;
use Twig\Loader\ArrayLoader;
use Twig\Source;
use Twig\TwigFunction;

require $argv[1] ?? dirname(__DIR__) . '/vendor/autoload.php';

function same(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(sprintf("Expected %s\nGot %s", var_export($expected, true), var_export($actual, true)));
    }
}

$twig = new Environment(new ArrayLoader());
$twig->addFunction(new TwigFunction('must_not_run', static function (): never {
    throw new RuntimeException('An expression was evaluated.');
}));
$parser = new TemplateParser($twig);

$fixtures = [
    'simple' => [
        ['if', 1], ['text', 2], ['expression', 2], ['text', 2],
    ],
    'nested' => [
        ['block', 2], ['block', 3], ['if', 4], ['for', 5], ['expression', 6],
        ['for_else', 10], ['text', 11], ['elseif', 13], ['expression', 14],
        ['else', 15], ['expression', 16],
    ],
    'multiline-text' => [
        ['text', 3], ['text', 5],
    ],
];

foreach ($fixtures as $name => $expected) {
    $path = "tests/fixtures/$name.twig";
    $content = file_get_contents(dirname(__DIR__) . '/' . $path);
    $source = new Source($content, $name, $path);
    $result = $parser->parse($source);
    same($path, $result['path']);
    same(hash('sha256', $content), $result['fingerprint']);
    same($expected, array_map(static fn (array $unit): array => [$unit['kind'], $unit['line']], $result['units']));
    same($result, $parser->parse($source));
}

$path = 'tests/fixtures/invalid.twig';
try {
    $parser->parse(new Source(file_get_contents(dirname(__DIR__) . '/' . $path), 'invalid.twig', $path));
    throw new RuntimeException('Invalid Twig returned a result.');
} catch (SyntaxError $error) {
    same($path, $error->getSourceContext()->getPath());
    same(2, $error->getTemplateLine());
    same($path, $error->getFile());
}

$models = [];
foreach (['base', 'plugin', 'theme'] as $name) {
    $path = "tests/fixtures/inheritance/$name.twig";
    // Deliberately give the three files the same logical name.
    $source = new Source(file_get_contents(dirname(__DIR__) . '/' . $path), '@Storefront/base.twig', $path);
    $models[$name] = $parser->parse($source);
    same($models[$name], $parser->parse($source));
}
$base = $models['base'];
$plugin = $models['plugin'];
$theme = $models['theme'];
same(['content', 'content'], array_column($plugin['blocks'], 'name'));
same(4, count(array_unique([$base['blocks'][0]['id'], $plugin['blocks'][0]['id'],
    $theme['blocks'][0]['id'], $plugin['blocks'][1]['id']])));
same(['content', 'footer'], array_column($theme['blocks'], 'name'));
same([2, 2], array_column($theme['blocks'], 'line'));
same([1, 39], array_column($theme['blocks'], 'column'));
same(['kind' => 'unresolved', 'values' => []], $theme['references'][0]['target']);

$references = $plugin['references'];
same(['extends', 'use', 'import', 'from', 'parent', 'block', 'include', 'include', 'include',
    'include', 'include', 'embed', 'parent', 'from'], array_column($references, 'kind'));
same(['tag', 'function'], [$references[6]['form'], $references[7]['form']]);
same([6, 6], array_column(array_slice($references, 4, 2), 'line'));
same([8, 22], array_column(array_slice($references, 4, 2), 'column'));
same([['@Storefront/base.twig'], ['@Storefront/trait.twig'], ['@Storefront/macros.twig'],
    ['@Storefront/macros.twig']], array_map(static fn(array $ref): array => $ref['target']['values'], array_slice($references, 0, 4)));
same(['@Plugin/first.twig', '@Storefront/second.twig'], $references[7]['target']['values']);
same(['unresolved', 'unresolved', 'unresolved'], array_map(static fn(array $ref): string => $ref['target']['kind'],
    array_slice($references, 8, 3)));
same('headline', $references[5]['blockName']);
same('content', $references[4]['blockName']);
same($plugin['blocks'][0]['id'], $references[4]['ownerBlockId']);
same($plugin['blocks'][1]['id'], $references[12]['ownerBlockId']);
same($plugin['blocks'][0]['id'], $plugin['blocks'][1]['ownerBlockId']);

echo "Twig parser fixtures passed.\n";
