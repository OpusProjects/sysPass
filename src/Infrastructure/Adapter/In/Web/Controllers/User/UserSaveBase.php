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

namespace SP\Infrastructure\Adapter\In\Web\Controllers\User;

use SP\Domain\Core\Exceptions\ValidationException;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Core\Events\Event;
use SP\Application\User\Ports\UserTotpService;
use Defuse\Crypto\Exception\EnvironmentIsBrokenException;
use PHPMailer\PHPMailer\Exception;
use SP\Application\Application;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Application\CustomField\Ports\CustomFieldDataService;
use SP\Application\Notification\Ports\MailService;
use SP\Domain\CustomField\Models\CustomFieldData as CustomFieldDataModel;
use SP\Domain\User\Models\User;
use SP\Application\User\Ports\UserPassRecoverService;
use SP\Application\User\Ports\UserProfileService;
use SP\Application\User\Ports\UserService;
use SP\Application\User\Services\UserPassRecover;
use SP\Infrastructure\Adapter\In\Web\Controllers\ControllerBase;
use SP\Infrastructure\Adapter\In\Web\Forms\UserForm;
use SP\Infrastructure\Adapter\In\Web\Controllers\Helpers\WebControllerHelper;

use function SP\__;
use function SP\__u;
use function SP\processException;

/**
 * Class UserSaveBase
 */
abstract class UserSaveBase extends ControllerBase
{
    protected UserService $userService;
    /**
     * @var CustomFieldDataService<CustomFieldDataModel>
     */
    protected CustomFieldDataService $customFieldService;
    protected UserForm  $form;
    private MailService            $mailService;
    private UserPassRecoverService $userPassRecoverService;

    /**
     * @param CustomFieldDataService<CustomFieldDataModel> $customFieldService
     */
    public function __construct(
        Application            $application,
        WebControllerHelper    $webControllerHelper,
        UserService $userService,
        CustomFieldDataService $customFieldService,
        MailService            $mailService,
        UserPassRecoverService $userPassRecoverService,
        private readonly UserProfileService $userProfileService,
        private readonly UserTotpService $userTotpService
    ) {
        parent::__construct($application, $webControllerHelper);

        $this->checkLoggedIn();

        $this->userService = $userService;
        $this->customFieldService = $customFieldService;
        $this->mailService = $mailService;
        $this->userPassRecoverService = $userPassRecoverService;
        $this->form = new UserForm($application, $this->request);
    }

    /**
     * A caller may not point a user at a profile stronger than their own.
     *
     * `UserForm` already gates `isAdminApp` and `isAdminAcc` on the caller holding them, and the
     * API's user endpoints do the same — but neither constrained `userProfileId`, and a profile is
     * where the other thirty permissions live. Without this, "may manage users" reached every
     * permission in the installation by assigning an existing profile that has them.
     *
     * Called from here rather than from `UserService::create()`, which is also the path the
     * installer and LDAP auto-provisioning take, where there is no signed-in caller to constrain
     * against.
     *
     * @throws ServiceException
     * @throws ConstraintException
     * @throws QueryException
     * @throws NoSuchItemException
     */
    final protected function assertProfileIsAssignable(User $userData): void
    {
        $this->userProfileService->assertAssignableBy($userData->getUserProfileId() ?? 0);
    }

    /**
     * Remove the user's second factor when the administrator asked for it
     *
     * For somebody who has lost both their phone and their recovery codes. Their secret and codes
     * go; if they are required to have a second factor, their next sign-in enrols a new one.
     * Called before the user is saved, so a refusal — on a demo, where UserTotp refuses every
     * change — leaves the whole edit unsaved rather than half of it.
     *
     * @throws ServiceException
     */
    final protected function resetTotpIfAsked(int $userId, User $userData): void
    {
        if (!$this->request->analyzeBool('totp_reset', false)) {
            return;
        }

        // Before anything changes: update() refuses a user the caller may not manage, but by then
        // the second factor was already gone, so a user manager could strip an administrator's.
        $this->userService->assertManageable($userId);

        // One's own is removed from the preferences, which ask for a code.
        if ($userId === $this->userDto->id) {
            throw new ValidationException(__u('You don\'t have permission to do this operation'));
        }

        $this->userTotpService->disable($userId);

        $this->eventDispatcher->notify(
            new Event(
                'edit.user.totp.reset',
                $this,
                EventMessage::build()
                            ->addDescription(__u('Two-factor authentication reset'))
                            ->addDetail(__u('User'), (string)$userData->getLogin())
                            ->addDetail('ID', (string)$userId)
            )
        );
    }

    /**
     * Ask the user by mail for a new password, when the administrator wants it changed
     *
     * @param  int  $userId
     * @param User $userData
     *
     * @return string|null Why it was not sent. The user is saved by then, so it goes along with the
     *                     result: taken as a failure, the form stayed open and saving it again
     *                     answered that the user already existed
     *
     * @throws EnvironmentIsBrokenException
     * @throws Exception
     * @throws ConstraintException
     * @throws QueryException
     */
    final protected function checkChangeUserPass(int $userId, User $userData): ?string
    {
        if (!$userData->isChangePass()) {
            return null;
        }

        try {
            $hash = $this->userPassRecoverService->requestForUserId($userId);

            $this->mailService->send(
                __('Password Change'),
                $userData->getEmail() ?? '',
                UserPassRecover::getMailMessage($hash, $this->configData, $this->uriContext)
            );
        } catch (ServiceException $e) {
            processException($e);

            return $e->getMessage();
        }

        return null;
    }
}
