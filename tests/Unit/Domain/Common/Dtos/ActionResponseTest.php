<?php

declare(strict_types=1);

namespace SP\Tests\Unit\Domain\Common\Dtos;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SP\Domain\Common\Dtos\ActionResponse;

/**
 * What an action answers, as the browser reads it
 */
#[Group('unitary')]
class ActionResponseTest extends TestCase
{
    /**
     * The lines that go with a message are translated like it. Data is not touched, whatever it is,
     * and neither is an empty text, for which gettext answers the header of its catalogue.
     *
     * @param mixed[]|string|null $extra
     */
    #[DataProvider('extras')]
    public function testOnlyTheTextThatGoesWithAMessageIsAdapted(array|string|null $extra): void
    {
        self::assertSame(
            ['status' => 'OK', 'description' => 'A message', 'data' => $extra],
            ActionResponse::ok('A message', $extra)->jsonSerialize()
        );
    }

    /**
     * @return array<string, array{mixed[]|string|null}>
     */
    public static function extras(): array
    {
        return [
            'nothing' => [null],
            'a line' => ['A line'],
            'an empty line' => [''],
            'some lines' => [['A line', 'Another']],
            'data' => [['html' => '<b>a</b>', 'items' => []]],
            'a list that is not of text' => [[1, 'a', null]],
            'an empty list' => [[]],
        ];
    }
}
