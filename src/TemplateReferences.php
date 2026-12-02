<?php
/*
 * Copyright (c)  PHPLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

namespace MageLens\TwigCodeCoverage;

use Twig\Source;
use Twig\Token;
use Twig\TokenStream;

/** Reads declarations from the original tokens, before Shopware rewrites template names. */
final class TemplateReferences
{
    private const TAGS = [
        'extends' => [], 'include' => ['ignore', 'with', 'only'],
        'embed' => ['ignore', 'with', 'only'], 'use' => ['with'],
        'import' => ['as'], 'from' => ['import'],
    ];
    private const FUNCTIONS = ['include', 'sw_include', 'parent', 'block', 'sw_block'];

    public static function read(TokenStream $stream, Source $source, string $path, array $macroCalls): array
    {
        $tokens = [];
        while (!$stream->isEOF()) {
            $tokens[] = $stream->next();
        }

        $blocks = [];
        $references = [];
        $owners = [];
        $shortBlockEnd = null;
        foreach ($tokens as $index => $token) {
            if ($index === $shortBlockEnd) {
                array_pop($owners);
                $shortBlockEnd = null;
            }

            if ($token->test(Token::BLOCK_START_TYPE)) {
                $tag = $tokens[$index + 1]->getValue();
                if ($tag === 'endblock') {
                    array_pop($owners);
                    continue;
                }

                if ($tag === 'block') {
                    $name = $tokens[$index + 2]->getValue();
                    $position = self::position($token, $source);
                    $block = [
                        'id' => hash('sha256', json_encode([$path, $position, $name], JSON_THROW_ON_ERROR)),
                        'name' => $name,
                        ...$position,
                        'ownerBlockId' => end($owners)['id'] ?? null,
                    ];
                    $blocks[] = $block;
                    $owners[] = $block;
                    if (!$tokens[$index + 3]->test(Token::BLOCK_END_TYPE)) {
                        $shortBlockEnd = self::tagEnd($tokens, $index + 3);
                    }
                    continue;
                }

                $operation = self::operation($tag);
                if (isset(self::TAGS[$operation])) {
                    $first = $index + 2;
                    $end = self::tagEnd($tokens, $first);
                    $argument = self::tagTarget(array_slice($tokens, $first, $end - $first), self::TAGS[$operation]);
                    if ($tag === 'sw_extends' && self::symbol($argument[0] ?? null) === '{') {
                        $argument = self::namedValue(array_slice($argument, 1, -1), 'template');
                    }
                    $references[] = self::reference($tag, 'tag', $token, $source, end($owners) ?: null,
                        self::target($argument, $operation === 'include'));
                }
                continue;
            }

            $previous = $tokens[$index - 1] ?? null;
            $open = $tokens[$index + 1] ?? null;
            if (!$token->test(Token::NAME_TYPE, self::FUNCTIONS)
                || self::symbol($open) !== '('
                || isset($macroCalls[$open->getOffset()])
                || $previous?->test(Token::BLOCK_START_TYPE)
                || in_array(self::symbol($previous), ['.', '?.', '|', 'is', 'is not'], true)) {
                continue;
            }

            $name = $token->getValue();
            $operation = self::operation($name);
            $owner = end($owners) ?: null;
            $arguments = self::functionArguments($tokens, $index + 2);
            $argument = $arguments['template'] ?? $arguments[$operation === 'block' ? 1 : 0] ?? [];
            $target = self::target($argument, $operation === 'include');
            $reference = self::reference($name, 'function', $token, $source, $owner, $target);
            if ($operation === 'parent' || $operation === 'block') {
                $blockName = self::target($arguments['name'] ?? $arguments[0] ?? []);
                $reference['blockName'] = $operation === 'parent' ? ($owner['name'] ?? null)
                    : ($blockName['values'][0] ?? null);
            }
            $references[] = $reference;
        }

        return ['blocks' => $blocks, 'references' => $references];
    }

    private static function operation(string $syntax): string
    {
        return str_starts_with($syntax, 'sw_') ? substr($syntax, 3) : $syntax;
    }

    private static function position(Token $token, Source $source): array
    {
        return ['line' => $token->getLine(), 'column' => $source->getColumn($token->getOffset() ?? -1)];
    }

    private static function reference(string $syntax, string $form, Token $token, Source $source,
        ?array $owner, array $target): array
    {
        return [
            'kind' => self::operation($syntax),
            'syntax' => $syntax,
            'form' => $form,
            ...self::position($token, $source),
            'ownerBlockId' => $owner['id'] ?? null,
            'target' => $target,
        ];
    }

    private static function tagEnd(array $tokens, int $index): int
    {
        while (!$tokens[$index]->test(Token::BLOCK_END_TYPE)) {
            ++$index;
        }

        return $index;
    }

    private static function tagTarget(array $tokens, array $modifiers): array
    {
        $depth = 0;
        foreach ($tokens as $index => $token) {
            if ($depth === 0 && $token->test(Token::NAME_TYPE, $modifiers)
                && self::symbol($tokens[$index - 1] ?? null) !== '.') {
                return array_slice($tokens, 0, $index);
            }
            $depth += self::nesting($token);
        }

        return $tokens;
    }

    private static function functionArguments(array $tokens, int $start): array
    {
        $depth = 0;
        $arguments = [];
        for ($index = $start; !($depth === 0 && self::symbol($tokens[$index]) === ')'); ++$index) {
            $depth += self::nesting($tokens[$index]);
        }

        foreach (self::split(array_slice($tokens, $start, $index - $start), ',') as $argument) {
            if (($argument[0] ?? null)?->test(Token::NAME_TYPE)
                && in_array(self::symbol($argument[1] ?? null), ['=', ':'], true)) {
                $arguments[$argument[0]->getValue()] = array_slice($argument, 2);
            } else {
                $arguments[] = $argument;
            }
        }

        return $arguments;
    }

    private static function namedValue(array $tokens, string $name): array
    {
        foreach (self::split($tokens, ',') as $pair) {
            if ((($pair[0] ?? null)?->test(Token::NAME_TYPE, $name)
                    || ($pair[0] ?? null)?->test(Token::STRING_TYPE, $name))
                && self::symbol($pair[1] ?? null) === ':') {
                return array_slice($pair, 2);
            }
        }

        return [];
    }

    private static function target(array $tokens, bool $allowFallback = false): array
    {
        while (self::wrappedIn($tokens, '(', ')')) {
            $tokens = array_slice($tokens, 1, -1);
        }

        if (count($tokens) === 1 && $tokens[0]->test(Token::STRING_TYPE)) {
            return ['kind' => 'literal', 'values' => [$tokens[0]->getValue()]];
        }
        if (count($tokens) === 1 && $tokens[0]->test(Token::NAME_TYPE, '_self')) {
            return ['kind' => 'self', 'values' => []];
        }
        if ($allowFallback && self::wrappedIn($tokens, '[', ']')) {
            $values = [];
            foreach (self::split(array_slice($tokens, 1, -1), ',') as $candidate) {
                $target = self::target($candidate);
                if ($target['kind'] !== 'literal') {
                    return ['kind' => 'unresolved', 'values' => []];
                }
                $values[] = $target['values'][0];
            }
            if ($values !== []) {
                return ['kind' => 'literal', 'values' => $values];
            }
        }

        return ['kind' => 'unresolved', 'values' => []];
    }

    private static function wrappedIn(array $tokens, string $open, string $close): bool
    {
        if (self::symbol($tokens[0] ?? null) !== $open || self::symbol(end($tokens) ?: null) !== $close) {
            return false;
        }
        $depth = 0;
        $last = array_key_last($tokens);
        foreach ($tokens as $index => $token) {
            $depth += self::nesting($token);
            if ($depth === 0) {
                return $index === $last;
            }
        }

        return false;
    }

    private static function split(array $tokens, string $separator): array
    {
        $parts = [];
        $start = $depth = 0;
        foreach ($tokens as $index => $token) {
            if ($depth === 0 && self::symbol($token) === $separator) {
                $parts[] = array_slice($tokens, $start, $index - $start);
                $start = $index + 1;
            }
            $depth += self::nesting($token);
        }
        if ($start < count($tokens)) {
            $parts[] = array_slice($tokens, $start);
        }

        return $parts;
    }

    private static function nesting(Token $token): int
    {
        return match (true) {
            $token->test(Token::INTERPOLATION_START_TYPE), in_array(self::symbol($token), ['(', '[', '{'], true) => 1,
            $token->test(Token::INTERPOLATION_END_TYPE), in_array(self::symbol($token), [')', ']', '}'], true) => -1,
            default => 0,
        };
    }

    private static function symbol(?Token $token): ?string
    {
        return $token !== null && ($token->test(Token::PUNCTUATION_TYPE) || $token->test(Token::OPERATOR_TYPE))
            ? $token->getValue() : null;
    }
}
