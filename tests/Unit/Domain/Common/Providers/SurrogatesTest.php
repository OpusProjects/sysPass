<?php

declare(strict_types=1);

namespace SP\Tests\Unit\Domain\Common\Providers;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SP\Domain\Common\Providers\Surrogates;

/**
 * Class SurrogatesTest
 */
#[Group('unitary')]
class SurrogatesTest extends TestCase
{
    #[TestWith(["a\xED\xA0\xBD\xED\xB8\x80b", "a\u{1F600}b"])]
    #[TestWith(["\xED\xAF\xBF\xED\xBF\xBF", "\u{10FFFF}"])]
    #[TestWith(["\u{1F600} \u{D55C}\u{AE00} \u{20AC} p\u{E1}ss", "\u{1F600} \u{D55C}\u{AE00} \u{20AC} p\u{E1}ss"])]
    #[TestWith(['', ''])]
    public function testTheHalvesAreJoinedAndTheRestIsLeftAsItIs(string $sent, string $typed): void
    {
        self::assertSame($typed, Surrogates::join($sent));
    }
}
