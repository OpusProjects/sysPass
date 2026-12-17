<?php

declare(strict_types=1);

namespace SP\Tests\Unit\Domain\Api\Dtos;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SP\Domain\Api\Dtos\ApiResponse;

/**
 * Class ApiResponseTest
 */
#[Group('unitary')]
class ApiResponseTest extends TestCase
{
    #[TestWith([[], 0])]
    #[TestWith([[['id' => 1], ['id' => 2]], 2])]
    #[TestWith([['id' => 1, 'name' => 'one', 'notes' => ''], 1])]
    #[TestWith([null, null])]
    public function testTheItemsAreCountedAndNotTheFields(?array $result, ?int $count): void
    {
        self::assertSame($count, ApiResponse::makeSuccess($result)->getResponse()['count']);
    }
}
