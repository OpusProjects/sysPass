<?php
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

namespace SP\Infrastructure\Adapter\In\Web\Controllers\ConfigMail;

use SP\Application\Application;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseType;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Config\Services\ConfigUtil;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\UnauthorizedPageException;
use SP\Domain\Core\Exceptions\SessionTimeout;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Core\Exceptions\ValidationException;
use SP\Domain\Notification\Dtos\MailParams;
use SP\Application\Notification\Ports\MailService;
use SP\Infrastructure\Adapter\In\Web\Controllers\SimpleControllerBase;
use SP\Infrastructure\Adapter\In\Web\Controllers\Traits\ConfigTrait;
use SP\Infrastructure\Adapter\In\Web\Controllers\Helpers\SimpleControllerHelper;

use function SP\__u;

/**
 * Class CheckController
 */
final class CheckController extends SimpleControllerBase
{
    use ConfigTrait;

    public function __construct(
        Application                  $application,
        SimpleControllerHelper       $simpleControllerHelper,
        private readonly MailService $mailService
    ) {
        parent::__construct($application, $simpleControllerHelper);
    }

    /**
     * @throws ValidationException
     * @throws ServiceException
     */
    #[Action(ResponseType::JSON)]
    public function checkAction(): ActionResponse
    {
        $mailParams = $this->handleMailConfig();

        $mailRecipients = ConfigUtil::mailAddressesAdapter($this->request->analyzeString('mail_recipients', ''));

        if (empty($mailParams->getServer()) || empty($mailParams->getFrom()) || empty($mailRecipients)) {
            throw new ValidationException(__u('Missing Mail parameters'));
        }

        $this->mailService->check($mailParams, $mailRecipients[0]);

        $this->eventDispatcher->notify(new Event(
            'send.mail.check',
            $this,
            EventMessage::build(__u('Email sent'))->addDetail(__u('Recipient'), $mailRecipients[0])
        ));

        return ActionResponse::ok(__u('Email sent'), [__u('Please, check your inbox')]);
    }

    /**
     * MailParams takes non-nullable strings, but every analyze* getter returns null for a
     * missing parameter — so these must be coalesced (as Mail::getParamsFromConfig() does)
     * or a partial request fatals in the constructor before checkAction()'s own
     * "Missing Mail parameters" validation can report it.
     *
     * @return MailParams
     */
    private function handleMailConfig(): MailParams
    {
        $server = $this->request->analyzeString('mail_server') ?? '';
        $user = $this->request->analyzeString('mail_user') ?? '';
        $pass = $this->request->analyzeEncrypted('mail_pass') ?? '';

        // The form shows a mask instead of the stored password. It stands for that password only
        // with the server and the user it was saved for, or it would be sent to whatever server
        // the form names.
        if ($pass === '***'
            && $server === $this->configData->getMailServer()
            && $user === $this->configData->getMailUser()
        ) {
            $pass = $this->configData->getMailPass() ?? '';
        }

        return new MailParams(
            $server,
            $this->request->analyzeInt('mail_port', 25),
            $user,
            $pass,
            $this->request->analyzeString('mail_security') ?? '',
            $this->request->analyzeEmail('mail_from') ?? '',
            $this->request->analyzeBool('mail_auth_enabled', false)
        );
    }

    /**
     * @throws SPException
     * @throws SessionTimeout
     * @throws UnauthorizedPageException
     */
    protected function initialize(): void
    {
        $this->checks();
        $this->checkAccess(AclActionsInterface::CONFIG_MAIL);
    }
}
