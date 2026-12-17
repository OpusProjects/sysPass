<?php
/**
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

declare(strict_types=1);

namespace SP\Tests\Unit\Domain\Common\Models;

use PHPUnit\Framework\Attributes\Group;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\User;
use SP\Domain\User\Models\UserList;
use SP\Domain\User\Models\UserPreferences;
use SP\Tests\Support\UnitaryTestCase;

/**
 * Class SerializedModelTest
 */
#[Group('unitary')]
class SerializedModelTest extends UnitaryTestCase
{
    /**
     * The users are read with the name of their group into a child of the user model. It did not find
     * their preferences, and nobody who had saved them could sign in.
     */
    public function testTheModelsWithJoinedColumnsAreHydratedToo()
    {
        $preferences = (new User())->dehydrate(new UserPreferences(['lang' => 'es_ES']))?->getPreferences();

        $this->assertNotNull($preferences);

        $user = new UserList(['id' => 1, 'preferences' => $preferences, 'userGroupName' => 'a_group']);

        $this->assertSame('es_ES', UserDto::fromModel($user)->preferences?->getLang());
        $this->assertSame(
            'de_DE',
            $user->dehydrate(new UserPreferences(['lang' => 'de_DE']))?->hydrate(UserPreferences::class)?->getLang()
        );
    }
}
