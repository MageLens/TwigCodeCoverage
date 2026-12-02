<?php
/*
 * Copyright (c)  PHPLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

namespace MageLens\TwigCodeCoverage;

use Twig\Environment;
use Twig\Node\BlockNode;
use Twig\Node\ForNode;
use Twig\Node\IfNode;
use Twig\Node\ModuleNode;
use Twig\Node\Node;
use Twig\Source;
use Twig\Token;
use Twig\TokenStream;

final class TemplateParser
{
    public function __construct(private readonly Environment $twig)
    {
    }

    /**
     * @return array{path: string, fingerprint: string, units: list<array{kind: string, line: int}>, blocks: list<array>, references: list<array>}
     * @throws \Twig\Error\SyntaxError
     */
    public function parse(Source $source): array
    {
        $tokens = $this->twig->tokenize($source);
        $parser = new ReferenceAwareParser($this->twig);
        $tree = $parser->parse(clone $tokens);
        $structures = [];
        $this->indexStructures($tree, $structures);

        $path = $source->getPath() ?: $source->getName();
        return [
            'path' => $path,
            'fingerprint' => hash('sha256', $source->getCode()),
            'units' => $this->extractUnits(clone $tokens, $structures),
            ...TemplateReferences::read($tokens, $source, $path, $parser->macroCalls()),
        ];
    }

    /** @param array<int, array<string, true>> $structures */
    private function indexStructures(Node $node, array &$structures): void
    {
        $kind = match (true) {
            $node instanceof BlockNode => 'block',
            $node instanceof IfNode => 'if',
            $node instanceof ForNode => 'for',
            default => null,
        };
        if ($kind !== null) {
            $structures[$node->getTemplateLine()][$kind] = true;
        }

        foreach ($node as $child) {
            $this->indexStructures($child, $structures);
        }
        if ($node instanceof ModuleNode) {
            foreach ($node->getAttribute('embedded_templates') as $template) {
                $this->indexStructures($template, $structures);
            }
        }
    }

    /**
     * @param array<int, array<string, true>> $structures
     * @return list<array{kind: string, line: int}>
     */
    private function extractUnits(TokenStream $tokens, array $structures): array
    {
        $units = [];
        $controls = [];
        // Twig may optimize constant prints into text nodes and omit branch tag locations.
        // Walk the validated source tokens so those units retain their original positions.
        while (!$tokens->isEOF()) {
            $token = $tokens->next();
            $line = $token->getLine();

            if ($token->test(Token::TEXT_TYPE)) {
                foreach (explode("\n", $token->getValue()) as $offset => $text) {
                    if (trim($text) !== '') {
                        $units[] = ['kind' => 'text', 'line' => $line + $offset];
                    }
                }
            } elseif ($token->test(Token::VAR_START_TYPE)) {
                $units[] = ['kind' => 'expression', 'line' => $line];
            } elseif ($token->test(Token::BLOCK_START_TYPE)) {
                $name = $tokens->getCurrent();
                $tag = $name->getValue();
                if (isset($structures[$name->getLine()][$tag])) {
                    $units[] = ['kind' => $tag, 'line' => $line];
                    if ($tag === 'block' && !$tokens->look(2)->test(Token::BLOCK_END_TYPE)) {
                        $units[] = ['kind' => 'expression', 'line' => $line];
                    }
                }

                switch ($tag) {
                    case 'if':
                    case 'for':
                        $controls[] = $tag;
                        break;
                    case 'endif':
                    case 'endfor':
                        array_pop($controls);
                        break;
                    case 'elseif':
                        $units[] = ['kind' => 'elseif', 'line' => $line];
                        break;
                    case 'else':
                        $units[] = ['kind' => end($controls) === 'for' ? 'for_else' : 'else', 'line' => $line];
                        break;
                }
            }
        }

        return $units;
    }
}
