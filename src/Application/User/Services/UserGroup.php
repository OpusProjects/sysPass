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

namespace SP\Application\User\Services;

use SP\Domain\Http\Code;
use SP\Application\Application;
use SP\Domain\Common\Models\Simple;
use SP\Domain\Common\Services\Service;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\User\Models\UserGroup as UserGroupModel;
use SP\Domain\User\Ports\UserGroupRepository;
use SP\Application\User\Ports\UserGroupService;
use SP\Application\User\Ports\UserToUserGroupService;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Domain\Common\Dtos\QueryResult;

use function SP\__;
use function SP\__u;

/**
 * Class UserGroup
 *
 * @implements UserGroupService<UserGroupModel>
 */
final class UserGroup extends Service implements UserGroupService
{
    /**
     * @param UserGroupRepository<UserGroupModel> $userGroupRepository
     */
    public function __construct(
        Application                             $application,
        private readonly UserGroupRepository    $userGroupRepository,
        private readonly UserToUserGroupService $userToUserGroupService,
    ) {
        parent::__construct($application);
    }

    /**
     * @param ItemSearchDto $itemSearchData
     * @return QueryResult<UserGroupModel>
     */
    public function search(ItemSearchDto $itemSearchData): QueryResult
    {
        return $this->userGroupRepository->search($itemSearchData);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     * @throws NoSuchItemException
     */
    public function getById(int $id): UserGroupModel
    {
        $result = $this->userGroupRepository->getById($id);

        if ($result->getNumRows() === 0) {
            throw NoSuchItemException::info(__u('Group not found'));
        }

        return $result->getData()
                      ->mutate(['users' => $this->userToUserGroupService->getUsersByGroupId($id)]);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     * @throws NoSuchItemException
     */
    public function delete(int $id): void
    {
        // Said before the database says it, and in terms an administrator can act on. Three
        // foreign keys refuse this delete — a user whose main group it is, an account owned by it,
        // and a history row, which outlives the account it describes. Without this the refusal
        // came back from MySQL as error 1451 and was rendered as "The record is in use", which
        // names nothing; and the group's own "Used by" panel lists only its users, so a group with
        // no members but a hundred accounts looked perfectly safe to delete right up until it was
        // not.
        //
        // The foreign keys still stand behind this — a row created between the two statements is
        // refused by the database as before. This is about telling somebody what to go and fix.
        // A group set as the directory's default is held by the configuration rather than by a
        // row, so no foreign key refuses it — `ldapDefaultGroup` and `ssoDefaultGroup` are plain
        // ints in config.xml with nothing pointing at UserGroup. And the group most likely to be
        // deleted while reorganising is one with no members left, which is exactly the case the
        // RESTRICT on User.userGroupId does not catch. Deleting it succeeded cleanly, and then
        // every auto-provisioned login afterwards died on the NOT NULL foreign key in
        // User::createOnLogin(), surfacing as "Internal error, check the event log".
        $this->assertIsNotADirectoryDefault($id);

        $usedBy = $this->getUsage($id);

        if ($usedBy !== []) {
            throw ServiceException::warning(
                __u('Group in use'),
                self::describeUsage($usedBy),
                Code::BAD_REQUEST->value
            );
        }

        if ($this->userGroupRepository->delete($id)->getAffectedNumRows() === 0) {
            throw NoSuchItemException::info(__u('Group not found'));
        }
    }

    /**
     * Refuse a group that new directory users are created into.
     *
     * @throws ServiceException
     */
    private function assertIsNotADirectoryDefault(int $id): void
    {
        $configData = $this->config->getConfigData();

        $defaults = [
            __('LDAP') => $configData->getLdapDefaultGroup(),
            __('SSO') => $configData->getSsoDefaultGroup(),
        ];

        foreach ($defaults as $label => $default) {
            if ($default === $id) {
                throw ServiceException::warning(
                    __u('Group in use'),
                    sprintf(__('It is the default group for %s users'), $label),
                    Code::BAD_REQUEST->value
                );
            }
        }
    }

    /**
     * What is holding the group, counted by kind, for the hint on the refusal.
     *
     * @param array<int, Simple> $usedBy
     */
    private static function describeUsage(array $usedBy): string
    {
        $counts = array_count_values(array_map(static fn(Simple $row): string => (string)$row['ref'], $usedBy));

        $described = [
            'User' => __('Users'),
            'Account' => __('Accounts'),
            'AccountHistory' => __('Accounts in history'),
        ];

        $parts = [];

        foreach ($described as $ref => $label) {
            if (isset($counts[$ref])) {
                $parts[] = sprintf('%s: %d', $label, $counts[$ref]);
            }
        }

        return implode(' - ', $parts);
    }

    /**
     * @param int[] $ids
     *
     * @throws ServiceException
     * @throws ConstraintException
     * @throws QueryException
     */
    public function deleteByIdBatch(array $ids): int
    {
        // The batch goes to the repository directly, so the single delete's guard does not stand
        // in front of it. The directory default is the one that matters here: the foreign keys
        // still refuse a group anything holds, whichever door the delete came through, but nothing
        // in the database knows about `ldapDefaultGroup`.
        foreach ($ids as $id) {
            $this->assertIsNotADirectoryDefault($id);
        }

        $count = $this->userGroupRepository->deleteByIdBatch($ids)->getAffectedNumRows();

        if ($count !== count($ids)) {
            throw ServiceException::warning(__u('Error while deleting the groups'));
        }

        return $count;
    }

    /**
     * @throws ServiceException
     */
    public function create(UserGroupModel $userGroup): int
    {
        return $this->userGroupRepository->transactionAware(
            function () use ($userGroup) {
                $id = $this->userGroupRepository->create($userGroup)->getLastId();

                $users = $userGroup->getUsers();

                if ($users !== null) {
                    $this->userToUserGroupService->add($id, $users);
                }

                return $id;
            },
            $this
        );
    }

    /**
     * @throws ServiceException
     */
    public function update(UserGroupModel $userGroup): void
    {
        $this->userGroupRepository->transactionAware(
            function () use ($userGroup) {
                // An update whose WHERE matched nothing has not updated anything, and answering
                // the caller with success for it reports an edit of something that has since been
                // deleted as saved. The repository already counts the rows; this is the check
                // UserProfile's own update() has always made. Inside the transaction, so the
                // members are not written either.
                if ($this->userGroupRepository->update($userGroup) === 0) {
                    throw ServiceException::error(__u('Error while updating the group'));
                }

                $users = $userGroup->getUsers();

                if ($users !== null) {
                    $this->userToUserGroupService->update($userGroup->getId() ?? 0, $users);
                }
            },
            $this
        );
    }

    /**
     * Get all items from the service's repository
     *
     * @return array<UserGroupModel>
     */
    public function getAll(): array
    {
        return $this->userGroupRepository->getAll()->getDataAsArray(UserGroupModel::class);
    }

    /**
     * Returns the item for given name
     *
     * @param string $name
     * @return UserGroupModel
     * @throws NoSuchItemException
     */
    public function getByName(string $name): UserGroupModel
    {
        $result = $this->userGroupRepository->getByName($name);

        if ($result->getNumRows() === 0) {
            throw NoSuchItemException::info(__u('Group not found'));
        }

        return $result->getData(UserGroupModel::class);
    }

    /**
     * Returns the users that are using the given group id
     *
     * @return Simple[]
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getUsage(int $id): array
    {
        return $this->userGroupRepository->getUsage($id)->getDataAsArray();
    }

    /**
     * Returns the items that are using the given group id
     *
     * @return Simple[]
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getUsageByUsers(int $id): array
    {
        return $this->userGroupRepository->getUsageByUsers($id)->getDataAsArray();
    }
}
