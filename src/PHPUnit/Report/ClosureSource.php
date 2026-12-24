<?php

declare(strict_types=1);

namespace Vusys\Tetryon\PHPUnit\Report;

use Closure;
use PhpToken;
use ReflectionFunction;
use Throwable;
use Vusys\Tetryon\PHPUnit\Browser;

/**
 * The code a closure runs, as its author wrote it, so the report can show what
 * {@see Browser::prove()} really checked beside what the test claims it did.
 */
final class ClosureSource
{
    /**
     * The body of $callable without its `fn () =>` or braces, or null when its source can't be read.
     *
     * Two closures starting on one line both give the first: reflection knows lines, not columns.
     */
    public static function of(callable $callable): ?string
    {
        try {
            $function = new ReflectionFunction(Closure::fromCallable($callable));
            $lines = $function->getFileName() === false ? false : file($function->getFileName());
            if ($lines === false) {
                return null;
            }

            $first = (int) $function->getStartLine();
            $snippet = implode('', array_slice($lines, $first - 1, (int) $function->getEndLine() - $first + 1));

            return self::body(PhpToken::tokenize("<?php {$snippet}"));
        } catch (Throwable) {
            return null;
        }
    }

    /** @param  array<PhpToken>  $tokens */
    private static function body(array $tokens): ?string
    {
        $arrow = null;
        $inBody = false;
        $depth = 0;
        $body = '';

        foreach ($tokens as $token) {
            if ($arrow === null) {
                $arrow = match (true) {
                    $token->is(T_FN) => true,
                    $token->is(T_FUNCTION) => false,
                    default => null,
                };

                continue;
            }

            if (! $inBody) {
                $depth += self::nesting($token);
                $inBody = $arrow ? $depth === 0 && $token->is(T_DOUBLE_ARROW) : $token->is('{');
                $depth = $inBody ? 0 : $depth;

                continue;
            }

            $depth += self::nesting($token);
            if ($depth < 0 || ($arrow && $depth === 0 && $token->is([',', ';']))) {
                break;
            }
            $body .= $token->text;
        }

        $body = self::dedent($body);

        return $body === '' ? null : $body;
    }

    private static function nesting(PhpToken $token): int
    {
        return match (true) {
            $token->is(['(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE]) => 1,
            $token->is([')', ']', '}']) => -1,
            default => 0,
        };
    }

    /** Lose the indent every line after the first shares; the first starts mid-line or is blank. */
    private static function dedent(string $code): string
    {
        $code = rtrim($code);
        preg_match_all('/\n( *)(?=[^ \n])/', $code, $matches);
        $indent = $matches[1] === [] ? 0 : min(array_map(strlen(...), $matches[1]));

        return trim((string) preg_replace('/\n {'.$indent.'}/', "\n", $code));
    }
}
