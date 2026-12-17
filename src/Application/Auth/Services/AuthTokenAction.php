<?php
declare(strict_types=1);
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

namespace SP\Application\Auth\Services;

use SP\Application\Auth\Ports\AuthTokenActionService;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;

/**
 * Class AuthTokenAction
 */
final readonly class AuthTokenAction implements AuthTokenActionService
{
    /**
     * What the API can be asked for, with an action for each of its methods
     */
    private const ACTIONS = [
        AclActionsInterface::ACCOUNT_SEARCH,
        AclActionsInterface::ACCOUNT_VIEW,
        AclActionsInterface::ACCOUNT_VIEW_PASS,
        AclActionsInterface::ACCOUNT_EDIT_PASS,
        AclActionsInterface::ACCOUNT_DELETE,
        AclActionsInterface::ACCOUNT_CREATE,
        AclActionsInterface::ACCOUNT_EDIT,
        AclActionsInterface::CATEGORY_SEARCH,
        AclActionsInterface::CATEGORY_VIEW,
        AclActionsInterface::CATEGORY_CREATE,
        AclActionsInterface::CATEGORY_EDIT,
        AclActionsInterface::CATEGORY_DELETE,
        AclActionsInterface::CLIENT_SEARCH,
        AclActionsInterface::CLIENT_VIEW,
        AclActionsInterface::CLIENT_CREATE,
        AclActionsInterface::CLIENT_EDIT,
        AclActionsInterface::CLIENT_DELETE,
        AclActionsInterface::TAG_SEARCH,
        AclActionsInterface::TAG_VIEW,
        AclActionsInterface::TAG_CREATE,
        AclActionsInterface::TAG_EDIT,
        AclActionsInterface::TAG_DELETE,
        AclActionsInterface::GROUP_VIEW,
        AclActionsInterface::GROUP_CREATE,
        AclActionsInterface::GROUP_EDIT,
        AclActionsInterface::GROUP_DELETE,
        AclActionsInterface::GROUP_SEARCH,
        AclActionsInterface::CONFIG_BACKUP_RUN,
        AclActionsInterface::CONFIG_EXPORT_RUN,
        AclActionsInterface::ACCOUNT_FILE_UPLOAD,
        AclActionsInterface::ACCOUNT_FILE_DOWNLOAD,
        AclActionsInterface::ACCOUNT_FILE_DELETE,
        AclActionsInterface::ACCOUNT_FILE_LIST,
        AclActionsInterface::CUSTOMFIELD_SEARCH,
        AclActionsInterface::CUSTOMFIELD_VIEW,
        AclActionsInterface::CUSTOMFIELD_CREATE,
        AclActionsInterface::CUSTOMFIELD_EDIT,
        AclActionsInterface::CUSTOMFIELD_DELETE,
        AclActionsInterface::PUBLICLINK_SEARCH,
        AclActionsInterface::PUBLICLINK_VIEW,
        AclActionsInterface::PUBLICLINK_CREATE,
        AclActionsInterface::PUBLICLINK_DELETE,
        AclActionsInterface::PUBLICLINK_REFRESH,
        AclActionsInterface::USER_SEARCH,
        AclActionsInterface::USER_VIEW,
        AclActionsInterface::USER_CREATE,
        AclActionsInterface::USER_EDIT,
        AclActionsInterface::USER_DELETE,
        AclActionsInterface::PROFILE_SEARCH,
        AclActionsInterface::PROFILE_VIEW,
        AclActionsInterface::PROFILE_CREATE,
        AclActionsInterface::PROFILE_EDIT,
        AclActionsInterface::PROFILE_DELETE,
        AclActionsInterface::AUTHTOKEN_SEARCH,
        AclActionsInterface::AUTHTOKEN_VIEW,
        AclActionsInterface::AUTHTOKEN_CREATE,
        AclActionsInterface::AUTHTOKEN_EDIT,
        AclActionsInterface::AUTHTOKEN_DELETE,
        AclActionsInterface::NOTIFICATION_SEARCH,
        AclActionsInterface::NOTIFICATION_VIEW,
        AclActionsInterface::NOTIFICATION_CREATE,
        AclActionsInterface::NOTIFICATION_EDIT,
        AclActionsInterface::NOTIFICATION_DELETE,
        AclActionsInterface::NOTIFICATION_CHECK,
        AclActionsInterface::EVENTLOG_SEARCH,
        AclActionsInterface::EVENTLOG_CLEAR,
    ];

    public function __construct(private AclInterface $acl)
    {
    }

    /**
     * The actions that a token can be given, with what each is called
     *
     * @return array<int, string>
     */
    public function getTokenActions(): array
    {
        return array_combine(
            self::ACTIONS,
            array_map($this->acl->getInfoFor(...), self::ACTIONS)
        );
    }
}
