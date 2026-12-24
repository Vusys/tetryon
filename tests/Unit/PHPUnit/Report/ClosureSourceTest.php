<?php

declare(strict_types=1);

namespace Vusys\Tetryon\Tests\Unit\PHPUnit\Report;

use PHPUnit\Framework\TestCase;
use Vusys\Tetryon\PHPUnit\Report\ClosureSource;

final class ClosureSourceTest extends TestCase
{
    public function test_an_arrow_function_gives_its_expression_without_the_call_around_it(): void
    {
        $code = ClosureSource::of(fn () => self::assertSame([1, 2], [1, 2]));

        self::assertSame('self::assertSame([1, 2], [1, 2])', $code);
    }

    public function test_a_closure_gives_its_body_with_the_shared_indent_removed(): void
    {
        $name = 'x';
        $code = ClosureSource::of(function () use ($name): void {
            foreach (['x'] as $expected) {
                self::assertSame("{$name}", $expected);
            }
        });

        self::assertSame("foreach (['x'] as \$expected) {\n    self::assertSame(\"{\$name}\", \$expected);\n}", $code);
    }

    public function test_a_function_with_no_source_gives_null(): void
    {
        self::assertNull(ClosureSource::of('strlen'));
    }
}
