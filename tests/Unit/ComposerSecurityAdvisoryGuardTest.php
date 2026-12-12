<?php

declare(strict_types=1);

namespace Tests\Unit;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

final class ComposerSecurityAdvisoryGuardTest extends TestCase
{
    public function test_no_vulnerable_two_argument_query_builder_calls_are_used(): void
    {
        $violations = [];
        $roots = [
            base_path('arna_core/src'),
            base_path('app'),
            base_path('routes'),
        ];

        foreach ($roots as $root) {
            if (! is_dir($root)) {
                continue;
            }

            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)
            );

            foreach ($files as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $source = file_get_contents($file->getPathname());
                if ($source === false) {
                    continue;
                }

                $tokens = token_get_all($source);
                $count = count($tokens);

                for ($i = 0; $i < $count; $i++) {
                    $token = $tokens[$i];
                    if (! is_array($token) || $token[0] !== T_STRING) {
                        continue;
                    }

                    $method = strtolower($token[1]);
                    if (! in_array($method, ['whererelation', 'wherepivot', 'wherenot'], true)) {
                        continue;
                    }

                    $previous = $this->previousSignificantToken($tokens, $i - 1);
                    if (! is_array($previous) || ! in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) {
                        continue;
                    }

                    $next = $this->nextSignificantToken($tokens, $i + 1);
                    if ($next !== '(') {
                        continue;
                    }

                    [$argumentCount, $closingIndex] = $this->countArguments($tokens, $i + 2);
                    if ($argumentCount === 2) {
                        $violations[] = $file->getPathname().':'.$token[2].' '.$method.'()';
                    }

                    $i = max($i, $closingIndex);
                }
            }
        }

        self::assertSame(
            [],
            $violations,
            "Laravel advisory PKSA-t3j2-z489-s8s7: avoid vulnerable two-argument query-builder forms.\n".implode("\n", $violations)
        );
    }

    private function previousSignificantToken(array $tokens, int $index): array|string|null
    {
        for ($i = $index; $i >= 0; $i--) {
            $token = $tokens[$i];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $token;
        }

        return null;
    }

    private function nextSignificantToken(array $tokens, int $index): array|string|null
    {
        for ($i = $index, $count = count($tokens); $i < $count; $i++) {
            $token = $tokens[$i];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $token;
        }

        return null;
    }

    /**
     * Count top-level arguments in a method call, skipping nested expressions.
     *
     * @return array{0: int, 1: int}
     */
    private function countArguments(array $tokens, int $start): array
    {
        $parentheses = 1;
        $brackets = 0;
        $braces = 0;
        $commas = 0;
        $hasArgument = false;

        for ($i = $start, $count = count($tokens); $i < $count; $i++) {
            $token = $tokens[$i];
            $text = is_array($token) ? $token[1] : $token;

            if ($text === '(') {
                $parentheses++;
            } elseif ($text === ')') {
                $parentheses--;
                if ($parentheses === 0) {
                    return [$hasArgument ? $commas + 1 : 0, $i];
                }
            } elseif ($text === '[') {
                $brackets++;
            } elseif ($text === ']') {
                $brackets--;
            } elseif ($text === '{') {
                $braces++;
            } elseif ($text === '}') {
                $braces--;
            } elseif ($text === ',' && $parentheses === 1 && $brackets === 0 && $braces === 0) {
                $commas++;
            }

            if ($parentheses === 1 && $brackets === 0 && $braces === 0) {
                if (is_array($token) && ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    $hasArgument = true;
                } elseif (! is_array($token) && trim($token) !== '' && $token !== ',') {
                    $hasArgument = true;
                }
            }
        }

        return [$hasArgument ? $commas + 1 : 0, $count - 1];
    }
}
