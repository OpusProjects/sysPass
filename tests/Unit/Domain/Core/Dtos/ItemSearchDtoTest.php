<?php

declare(strict_types=1);
/*
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2024, Rubén Domínguez nuxsmin@$syspass.org
 *
 * This file is part of sysPass.
 *
 * sysPass is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * sysPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with sysPass.  If not, see <http://www.gnu.org/licenses/>.
 */

namespace SP\Tests\Unit\Domain\Core\Dtos;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SP\Domain\Core\Dtos\ItemSearchDto;

/**
 * What is typed in the search box of a list is what the list is searched for.
 */
#[Group('unitary')]
class ItemSearchDtoTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function textProvider(): array
    {
        return [
            'a path' => ['/srv/www', '%/srv/www%'],
            'brackets and signs' => ['[a] {b} *$', '%[a] {b} *$%'],
            'a percentage' => ['100%', '%100\\%%'],
            'an underscore' => ['db_prod', '%db\\_prod%'],
            'a Windows user' => ['CORP\\jdoe', '%CORP\\\\jdoe%'],
            'zero' => ['0', '%0%'],
        ];
    }

    #[Test]
    #[DataProvider('textProvider')]
    public function theTextIsLookedForAsItWasTyped(string $text, string $pattern): void
    {
        $dto = new ItemSearchDto($text);

        self::assertTrue($dto->hasSearchString());
        self::assertSame($text, $dto->getSearchString());
        self::assertSame($pattern, $dto->getSearchPattern());
    }

    #[Test]
    public function anEmptyTextIsNotASearch(): void
    {
        self::assertFalse((new ItemSearchDto(''))->hasSearchString());
        self::assertFalse((new ItemSearchDto(null))->hasSearchString());
    }
}
