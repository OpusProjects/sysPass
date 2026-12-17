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

namespace SP\Tests\Unit\Domain\Core\Events;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SP\Domain\Core\Events\EventMessage;

/**
 * An event says the names of things as they are.
 *
 * Everything from a `<` on was taken for a tag and left out, so the log named an account that does
 * not exist. The text is escaped where it is shown as a page.
 */
#[Group('unitary')]
class EventMessageTextTest extends TestCase
{
    #[Test]
    public function theTextIsKeptAsItIs(): void
    {
        $message = EventMessage::build()
                               ->addDescription('Account <prod> updated')
                               ->addDetail('Name', 'a<b');

        self::assertStringContainsString('Account <prod> updated', $message->composeText());
        self::assertStringContainsString('a<b', $message->composeText());
    }

    #[Test]
    public function thePageShowsItAsText(): void
    {
        $html = EventMessage::build()
                            ->addDescription('<script>alert(1)</script>')
                            ->addDetail('<b>Name</b>', 'a<b')
                            ->composeHtml();

        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringContainsString('a&lt;b', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<b>', $html);
    }
}
