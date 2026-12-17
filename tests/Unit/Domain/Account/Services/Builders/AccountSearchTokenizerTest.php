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

namespace SP\Tests\Unit\Domain\Account\Services\Builders;

use SP\Domain\Account\Ports\AccountSearchConstants;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use SP\Domain\Account\Services\Builders\AccountSearchTokenizer;
use SP\Tests\Support\UnitaryTestCase;

/**
 * Class AccountSearchTokenizerTest
 *
 */
#[Group('unitary')]
class AccountSearchTokenizerTest extends UnitaryTestCase
{
    use AccountSearchTokenizerDataTrait;

    /**
     * @param string $search
     * @param array $expectedConditions
     *
     * @return void
     */
    #[DataProvider('searchByItemDataProvider')]
    public function testTokenizeFromFilterByItems(string $search, array $expectedConditions): void
    {
        $tokenizer = new AccountSearchTokenizer();
        $out = $tokenizer->tokenizeFrom($search);

        $this->assertNotNull($out);
        $this->assertEquals($expectedConditions, $out->getItems());
    }

    /**
     * @param string $search
     * @param array $expectedConditions
     *
     * @return void
     */
    #[DataProvider('searchByConditionDataProvider')]
    public function testTokenizeFromFilterByCondition(string $search, array $expectedConditions): void
    {
        $tokenizer = new AccountSearchTokenizer();
        $out = $tokenizer->tokenizeFrom($search);

        $this->assertNotNull($out);
        $this->assertEquals($expectedConditions, $out->getConditions());
    }

    /**
     * @param string $search
     * @param string|null $expectedCondition
     *
     * @return void
     */
    #[DataProvider('searchUsingOperatorDataProvider')]
    public function testTokenizeFromFilterUsingOperator(string $search, ?string $expectedCondition): void
    {
        $tokenizer = new AccountSearchTokenizer();
        $out = $tokenizer->tokenizeFrom($search);

        $this->assertNotNull($out);
        $this->assertEquals($expectedCondition, $out->getOperator());
    }

    /**
     * @param string $search
     * @param string $expectedString
     *
     * @return void
     */
    #[DataProvider('searchUsingStringDataProvider')]
    public function testTokenizeFromFilterUsingSearchString(string $search, string $expectedString): void
    {
        $tokenizer = new AccountSearchTokenizer();
        $out = $tokenizer->tokenizeFrom($search);

        $this->assertNotNull($out);
        $this->assertEquals($expectedString, $out->getSearch());
    }

    /**
     * @return void
     */
    public function testTokenizeFromFilterUsingSearchStringWithIsNull(): void
    {
        $tokenizer = new AccountSearchTokenizer();
        $out = $tokenizer->tokenizeFrom('');

        $this->assertNull($out);
    }

    /**
     * Text that only looks like a filter is text. Taking it out left the search with nothing to
     * look for, and it answered with every account.
     */
    public function testTokenizeFromKeepsTextThatIsNotAFilter(): void
    {
        $tokenizer = new AccountSearchTokenizer();

        self::assertSame('srv:web', $tokenizer->tokenizeFrom('srv:web')?->getSearch());
        self::assertSame('10.0.0.1:8080', $tokenizer->tokenizeFrom('10.0.0.1:8080')?->getSearch());
        self::assertSame('is:broken', $tokenizer->tokenizeFrom('is:broken')?->getSearch());
    }

    /**
     * Single quotes work like double ones, and "0" is a value.
     */
    public function testTokenizeFromReadsQuotedAndZeroValues(): void
    {
        $tokenizer = new AccountSearchTokenizer();

        $out = $tokenizer->tokenizeFrom("client:'My Company' category:0 web");

        self::assertNotNull($out);
        self::assertSame(
            [AccountSearchConstants::FILTER_CLIENT_NAME => 'My Company', AccountSearchConstants::FILTER_CATEGORY_NAME => '0'],
            $out->getItems()
        );
        self::assertSame('web', $out->getSearch());
    }

    /**
     * Every character of the text is looked for.
     */
    public function testTokenizeFromKeepsEveryCharacter(): void
    {
        $tokenizer = new AccountSearchTokenizer();

        self::assertSame('/srv/[a] 50% {b}*$\\', $tokenizer->tokenizeFrom('/srv/[a] 50% {b}*$\\')?->getSearch());
    }
}
