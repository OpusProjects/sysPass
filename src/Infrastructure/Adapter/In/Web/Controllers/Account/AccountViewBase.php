<?php
/*
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2022, Rubén Domínguez nuxsmin@$syspass.org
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

namespace SP\Infrastructure\Adapter\In\Web\Controllers\Account;

use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Application\Application;
use SP\Application\Account\Ports\AccountService;
use SP\Infrastructure\Adapter\In\Web\Controllers\Helpers\Account\AccountHelper;
use SP\Infrastructure\Adapter\In\Web\Controllers\Helpers\WebControllerHelper;

/**
 * A class for al viewable actions
 */
abstract class AccountViewBase extends AccountControllerBase
{
    protected readonly ThemeIconsInterface $icons;

    public function __construct(
        Application                       $application,
        WebControllerHelper               $webControllerHelper,
        protected readonly AccountService $accountService,
        protected readonly AccountHelper  $accountHelper
    ) {
        parent::__construct($application, $webControllerHelper);

        $this->icons = $this->theme->getIcons();
    }
}
