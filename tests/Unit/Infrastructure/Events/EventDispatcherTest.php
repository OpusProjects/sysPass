<?php
declare(strict_types=1);
/*
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2023, Rubén Domínguez nuxsmin@$syspass.org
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

namespace SP\Tests\Unit\Infrastructure\Events;

use PHPUnit\Framework\Attributes\TestWith;
use SP\Infrastructure\Log\Providers\LogInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use SP\Domain\Core\Events\Event;
use SP\Infrastructure\Events\EventDispatcher;
use SP\Domain\Core\Events\EventReceiver;
use SP\Tests\Support\UnitaryTestCase;

/**
 * Class EventDispatcherTest
 *
 */
#[Group('unitary')]
#[AllowMockObjectsWithoutExpectations]
class EventDispatcherTest extends UnitaryTestCase
{
    private const VALID_EVENTS = 'test|foo.bar.event';
    private EventReceiver|MockObject $eventReceiver;
    private EventDispatcher          $eventDispatcher;

    public static function eventNameProvider(): array
    {
        return [
            ['test'],
            ['foo.bar.event']
        ];
    }

    public function testAttach()
    {
        $this->eventDispatcher->attach($this->eventReceiver);

        self::assertTrue($this->eventDispatcher->has($this->eventReceiver));
    }

    public function testDetach()
    {
        $this->eventDispatcher->attach($this->eventReceiver);
        $this->eventDispatcher->detach($this->eventReceiver);

        self::assertFalse($this->eventDispatcher->has($this->eventReceiver));
    }

    /**
     * @param string $eventName
     */
    #[DataProvider('eventNameProvider')]
    public function testNotify(string $eventName)
    {
        $event = new Event($eventName, $this);

        $this->eventReceiver->expects(self::once())
            ->method('getEvents')
                            ->willReturn(self::VALID_EVENTS);

        $this->eventReceiver->expects(self::once())
                            ->method('update')
                            ->with($event);

        $this->eventDispatcher->attach($this->eventReceiver);
        $this->eventDispatcher->notify($event);
    }

    public function testNotifyWithWildcard()
    {
        $event = new Event('test', $this);

        $this->eventReceiver->expects(self::once())
            ->method('getEvents')
                            ->willReturn('*');

        $this->eventReceiver->expects(self::once())
                            ->method('update')
                            ->with($event);

        $this->eventDispatcher->attach($this->eventReceiver);
        $this->eventDispatcher->notify($event);
    }

    public function testNotifyWithInvalidEvent()
    {
        $this->eventReceiver->expects(self::once())
            ->method('getEvents')
                            ->willReturn('anotherEvent');

        $this->eventReceiver->expects(self::never())
                            ->method('update');

        $this->eventDispatcher->attach($this->eventReceiver);
        $this->eventDispatcher->notify(new Event('test', $this));
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->eventReceiver = $this->createMock(EventReceiver::class);

        $this->eventDispatcher = new EventDispatcher();
    }

    /**
     * Writing an event to the database is itself an event, so a receiver notifying from within its
     * own update() is the ordinary case.
     */
    public function testAReceiverThatRaisesAnEventDoesNotSilenceTheOnesAfterIt(): void
    {
        $nesting = $this->createStub(EventReceiver::class);
        $nesting->method('getEvents')->willReturn('outer');
        $nesting->method('update')->willReturnCallback(
            fn() => $this->eventDispatcher->notify(new Event('inner', $this))
        );

        $received = [];
        $last = $this->createStub(EventReceiver::class);
        $last->method('getEvents')->willReturn('*');
        $last->method('update')->willReturnCallback(
            static function (Event $event) use (&$received) {
                $received[] = $event->getName();
            }
        );

        $this->eventDispatcher->attach($nesting);
        $this->eventDispatcher->attach($last);
        $this->eventDispatcher->notify(new Event('outer', $this));

        self::assertSame(['inner', 'outer'], $received);
    }

    /**
     * What somebody takes out of the application, or changes in their own access to it, can be
     * chosen to be logged.
     */
    #[TestWith(['download.exportFile'])]
    #[TestWith(['download.accountFile'])]
    #[TestWith(['upload.accountFile'])]
    #[TestWith(['refresh.authToken'])]
    #[TestWith(['restore.accountHistory'])]
    #[TestWith(['request.user.passReset'])]
    #[TestWith(['userSettings.totp'])]
    public function testTheseEventsCanBeLogged(string $event)
    {
        self::assertMatchesRegularExpression(
            '/' . implode('|', array_map(preg_quote(...), LogInterface::EVENTS)) . '/',
            $event
        );
    }
}
