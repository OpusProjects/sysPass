<?php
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

namespace SP\Infrastructure\Adapter\In\Web\Controllers\Login;

use SP\Infrastructure\Context\SessionLifecycleHandler;
use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseType;
use SP\Infrastructure\Adapter\In\Web\Controllers\ControllerBase;

final class IndexController extends ControllerBase
{
    /**
     * Index action
     */
    #[Action(ResponseType::PLAIN_TEXT)]
    public function indexAction(): ActionResponse
    {
        SessionLifecycleHandler::clean();

        $this->layoutHelper->getCustomLayout('index', 'login');

        // Who has just signed out must not be signed in again by the web server. It comes in the
        // address, as nothing of the session is left.
        $this->view->assign('loggedOut', $this->request->analyzeBool('loggedOut', false));
        $this->view->assign('mailEnabled', $this->configData->isMailEnabled());

        $this->prepareSignedUriOnView();

        return ActionResponse::ok($this->render());
    }
}
