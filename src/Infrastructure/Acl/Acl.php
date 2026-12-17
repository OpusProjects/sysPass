<?php

declare(strict_types=1);

/**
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

namespace SP\Infrastructure\Acl;

use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\ActionNotFoundException;
use SP\Domain\Core\Acl\ActionsInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Events\EventDispatcherInterface;

use function SP\__;
use function SP\__u;
use function SP\processException;

/**
 * This class is responsible for computing the access lists that govern user access.
 */
final readonly class Acl implements AclActionsInterface, AclInterface
{
    public function __construct(
        private Context                  $context,
        private EventDispatcherInterface $eventDispatcher,
        private ActionsInterface         $actions
    ) {
    }

    /**
     * Get the name of the given action
     *
     * @param int $actionId The action id
     * @param bool $translate
     *
     * @return string
     * @internal param bool $translate Whether to return the action's short name
     */
    public function getInfoFor(int $actionId, bool $translate = true): string
    {
        try {
            $text = $this->actions->getActionById($actionId)->getText();

            return $translate ? __($text) : $text;
        } catch (ActionNotFoundException $e) {
            processException($e);
        }

        return '';
    }

    /**
     * Returns action route
     */
    public function getRouteFor(int $actionId): string
    {
        try {
            return $this->actions->getActionById($actionId)->getRoute();
        } catch (ActionNotFoundException $e) {
            processException($e);
        }

        return '';
    }

    /**
     * Check the user's access permissions for the application modules.
     */
    public function checkUserAccess(int $actionId, int $userId = 0): bool
    {
        $userProfile = $this->context->getUserProfile();

        if (!$userProfile) {
            return false;
        }

        $userDto = $this->context->getUserData();

        if ($userDto->isAdminApp) {
            return true;
        }

        switch ($actionId) {
            case self::ACCOUNT_VIEW:
                return $userDto->isAdminAcc || $userProfile->isAccView() || $userProfile->isAccEdit();
            case self::ACCOUNT_VIEW_PASS:
                return $userDto->isAdminAcc || $userProfile->isAccViewPass();
            case self::ACCOUNT_HISTORY_VIEW:
                return $userDto->isAdminAcc || $userProfile->isAccViewHistory();
            case self::ACCOUNT_EDIT:
            // Bringing back an earlier version is an edit, and the button is shown to who may edit.
            case self::ACCOUNT_EDIT_RESTORE:
                return $userDto->isAdminAcc || $userProfile->isAccEdit();
            case self::ACCOUNT_EDIT_PASS:
                return $userDto->isAdminAcc || $userProfile->isAccEditPass();
            case self::ACCOUNT_CREATE:
                return $userDto->isAdminAcc || $userProfile->isAccAdd();
            case self::ACCOUNT_COPY:
                return $userDto->isAdminAcc || ($userProfile->isAccAdd() && $userProfile->isAccView());
            case self::ACCOUNT_DELETE:
                return $userDto->isAdminAcc || $userProfile->isAccDelete();
            case self::ACCOUNT_FILE:
            // The API's file actions, which the API now asks about on every call. They are the
            // Files permission, as on the web. ACCOUNT_FILE_SEARCH is not one of them: it is the
            // management grid of every file, under file management (mgmFiles) below.
            case self::ACCOUNT_FILE_LIST:
            case self::ACCOUNT_FILE_DOWNLOAD:
            case self::ACCOUNT_FILE_UPLOAD:
            case self::ACCOUNT_FILE_DELETE:
                return $userDto->isAdminAcc || $userProfile->isAccFiles();
            case self::ACCOUNT_SEARCH:
                // Anybody signed in may search; what comes back is filtered per user.
                return true;
            case self::ITEMS_MANAGE:
                return $userDto->isAdminAcc
                       || $userProfile->isMgmCategories()
                       || $userProfile->isMgmCustomers()
                       || $userProfile->isMgmAccounts()
                       || $userProfile->isMgmFiles()
                       || $userProfile->isMgmTags()
                       || $userProfile->isMgmCustomFields()
                       || $userProfile->isMgmItemsPreset();
            case self::CONFIG:
                return $userProfile->isConfigGeneral()
                       || $userProfile->isConfigEncryption()
                       || $userProfile->isConfigBackup()
                       || $userProfile->isConfigImport();
            case self::CONFIG_GENERAL:
            case self::CONFIG_ACCOUNT:
            case self::CONFIG_WIKI:
            case self::CONFIG_LDAP:
            case self::CONFIG_MAIL:
            case self::PLUGIN:
            case self::PLUGIN_SEARCH:
            case self::PLUGIN_DISABLE:
            case self::PLUGIN_ENABLE:
            case self::PLUGIN_RESET:
            case self::PLUGIN_VIEW:
            // Same shape: delete was the one plugin action with no arm, so the grid offered a
            // button that answered "You don't have permission" to everyone but an application
            // administrator, beside five that worked.
            case self::PLUGIN_DELETE:
                return $userProfile->isConfigGeneral();
            case self::CONFIG_IMPORT:
                return $userProfile->isConfigImport();
            case self::CATEGORY:
            case self::CATEGORY_SEARCH:
            case self::CATEGORY_VIEW:
            case self::CATEGORY_CREATE:
            case self::CATEGORY_EDIT:
            case self::CATEGORY_DELETE:
                return $userProfile->isMgmCategories();
            case self::CLIENT:
            case self::CLIENT_SEARCH:
            case self::CLIENT_VIEW:
            case self::CLIENT_CREATE:
            case self::CLIENT_EDIT:
            case self::CLIENT_DELETE:
                return $userProfile->isMgmCustomers();
            case self::CUSTOMFIELD:
            case self::CUSTOMFIELD_SEARCH:
            case self::CUSTOMFIELD_VIEW:
            case self::CUSTOMFIELD_CREATE:
            case self::CUSTOMFIELD_EDIT:
            case self::CUSTOMFIELD_DELETE:
                return $userProfile->isMgmCustomFields();
            case self::PUBLICLINK:
            case self::PUBLICLINK_SEARCH:
            case self::PUBLICLINK_VIEW:
            case self::PUBLICLINK_EDIT:
            case self::PUBLICLINK_DELETE:
                return $userProfile->isMgmPublicLinks();
            case self::PUBLICLINK_CREATE:
            case self::PUBLICLINK_REFRESH:
                return $userProfile->isMgmPublicLinks() || $userProfile->isAccPublicLinks();
            case self::ACCOUNTMGR:
            case self::ACCOUNTMGR_SEARCH:
            case self::ACCOUNTMGR_HISTORY:
            case self::ACCOUNTMGR_HISTORY_SEARCH:
            // Restore and delete were absent, so they fell through to the deny at the end and only
            // an application administrator ever reached them — while the history grid rendered
            // both buttons unconditionally and the tab itself was granted by the two above. An
            // account manager could open the page, see the actions, and be refused by every one.
            case self::ACCOUNTMGR_HISTORY_RESTORE:
            case self::ACCOUNTMGR_HISTORY_DELETE:
                return $userDto->isAdminAcc || $userProfile->isMgmAccounts();
            case self::FILE:
            case self::FILE_SEARCH:
            case self::FILE_DELETE:
            case self::FILE_VIEW:
            case self::FILE_DOWNLOAD:
            // The id the Files tab's own grid searches under, which is not one of the FILE_*
            // family above. The tab is shown when `FILE` is granted, and every search or page
            // inside it was then refused, because this id had no arm and fell through to the
            // deny — so a holder of `isMgmFiles()` saw the list and could not search it. The two
            // ids authorise one feature and have to answer the same.
            case self::ACCOUNT_FILE_SEARCH:
                return $userProfile->isMgmFiles();
            case self::TAG:
            case self::TAG_SEARCH:
            case self::TAG_VIEW:
            case self::TAG_CREATE:
            case self::TAG_EDIT:
            case self::TAG_DELETE:
                return $userProfile->isMgmTags();
            case self::CONFIG_CRYPT:
                return $userProfile->isConfigEncryption();
            case self::CONFIG_BACKUP:
            // The API's backup and export runs: the web's backup permission, which covers both.
            case self::CONFIG_BACKUP_RUN:
            case self::CONFIG_EXPORT_RUN:
                return $userProfile->isConfigBackup();
            case self::ACCESS_MANAGE:
                return $userProfile->isMgmUsers()
                       || $userProfile->isMgmGroups()
                       || $userProfile->isMgmProfiles()
                       || $userProfile->isMgmApiTokens()
                       || $userProfile->isMgmPublicLinks();
            case self::SECURITY_MANAGE:
                return $userProfile->isEvl()
                       || $userProfile->isMgmUsers();
            case self::USER:
            case self::USER_SEARCH:
            case self::USER_VIEW:
            case self::USER_CREATE:
            case self::USER_EDIT:
            case self::USER_DELETE:
            case self::TRACK:
            case self::TRACK_SEARCH:
            case self::TRACK_CLEAR:
            case self::TRACK_UNLOCK:
                return $userProfile->isMgmUsers();
            case self::USER_EDIT_PASS:
                // Check whether the user differs from the one in the session
                return $userId === $userDto->id || $userProfile->isMgmUsers();
            case self::GROUP:
            case self::GROUP_SEARCH:
            case self::GROUP_VIEW:
            case self::GROUP_CREATE:
            case self::GROUP_EDIT:
            case self::GROUP_DELETE:
                return $userProfile->isMgmGroups();
            case self::PROFILE:
            case self::PROFILE_SEARCH:
            case self::PROFILE_VIEW:
            case self::PROFILE_CREATE:
            case self::PROFILE_EDIT:
            case self::PROFILE_DELETE:
                return $userProfile->isMgmProfiles();
            case self::AUTHTOKEN:
            case self::AUTHTOKEN_SEARCH:
            case self::AUTHTOKEN_VIEW:
            case self::AUTHTOKEN_CREATE:
            case self::AUTHTOKEN_EDIT:
            case self::AUTHTOKEN_DELETE:
                return $userProfile->isMgmApiTokens();
            case self::ITEMPRESET:
            case self::ITEMPRESET_SEARCH:
            case self::ITEMPRESET_VIEW:
            case self::ITEMPRESET_CREATE:
            case self::ITEMPRESET_EDIT:
            case self::ITEMPRESET_DELETE:
                return $userProfile->isMgmItemsPreset();
            case self::EVENTLOG:
            case self::EVENTLOG_SEARCH:
            case self::EVENTLOG_CLEAR:
                return $userProfile->isEvl();
            case self::CUSTOMFIELD_VIEW_PASS:
                return $userProfile->isAccViewPass();
            case self::ACCOUNT_REQUEST:
            case self::NOTIFICATION:
            case self::NOTIFICATION_VIEW:
            case self::NOTIFICATION_SEARCH:
            case self::NOTIFICATION_CHECK:
                return true;
        }

        try {
            $actionName = $this->actions->getActionById($actionId)->getName();
        } catch (ActionNotFoundException) {
            $actionName = __u('N/A');
        }

        $this->eventDispatcher->notify(new Event(
            'acl.deny',
            $this,
            EventMessage::build()
                            ->addDescription(__u('Access denied'))
                            ->addDetail(__u('Action'), $actionName)
                    ->addDetail(__u('User'), $userDto->login)
        ));

        return false;
    }
}
