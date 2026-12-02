<?php
/*
 * Copyright (c)  PHPLens
 * SPDX-License-Identifier: Elastic-2.0
 * License: see LICENSE in the repository root.
 */

declare(strict_types=1);

namespace MageLens\TwigCodeCoverage;

use Twig\Parser;
use Twig\Token;

final class ReferenceAwareParser extends Parser
{
    /** @var array<int, true> */
    private array $macroCalls = [];

    /** @return array<int, true> */
    public function macroCalls(): array
    {
        return $this->macroCalls;
    }

    public function getImportedSymbol(string $type, string $alias)
    {
        $symbol = parent::getImportedSymbol($type, $alias);
        if ($symbol !== null && $type === 'function') {
            $stream = $this->getStream();
            $open = $stream->look(-1);
            // Twig has consumed the opening parenthesis when resolving a function call.
            if ($open->getValue() === '(' && $stream->look(-2)->test(Token::NAME_TYPE, $alias)
                && $open->getOffset() !== null) {
                $this->macroCalls[$open->getOffset()] = true;
            }
        }

        return $symbol;
    }
}
