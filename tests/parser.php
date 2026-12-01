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

echo "Twig parser fixtures passed.\n";
