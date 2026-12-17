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

namespace SP\Tests\Unit\Application\Account\Services;

use SP\Domain\Account\Models\AccountPermissionItem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\MockObject;
use SP\Infrastructure\Acl\Acl;
use SP\Domain\Account\Adapters\AccountPermission;
use SP\Domain\Account\Dtos\AccountAclDto;
use SP\Application\Account\Services\AccountAcl;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\ActionsInterface;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\User;
use SP\Domain\User\Models\UserToUserGroup;
use SP\Application\User\Ports\UserToUserGroupService;
use SP\Tests\Support\Generators\UserDataGenerator;
use SP\Tests\Support\UnitaryTestCase;

/**
 * Class AccountAclServiceTest
 *
 */
#[Group('unitary')]
class AccountAclTest extends UnitaryTestCase
{
    private const ACTIONS = [
        AclActionsInterface::ACCOUNT_SEARCH,
        AclActionsInterface::ACCOUNT_VIEW,
        AclActionsInterface::ACCOUNT_VIEW_PASS,
        AclActionsInterface::ACCOUNT_HISTORY_VIEW,
        AclActionsInterface::ACCOUNT_CREATE,
        AclActionsInterface::ACCOUNT_EDIT,
        AclActionsInterface::ACCOUNT_EDIT_PASS,
        AclActionsInterface::ACCOUNT_EDIT_RESTORE,
        AclActionsInterface::ACCOUNT_COPY,
        AclActionsInterface::ACCOUNT_COPY_PASS,
        AclActionsInterface::ACCOUNT_DELETE,
    ];
    private static array $accounts;
    private Acl                               $acl;
    private UserToUserGroupService|MockObject $userToUserGroupService;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$accounts = [
            1 => [
                'userGroupId' => 1,
                'userId' => 1,
                'isPrivate' => 0,
                'isPrivateGroup' => 0,
                'otherUserGroupEdit' => 0,
                'otherUserEdit' => 0,
                'users' => [new AccountPermissionItem(['id' => 3, 'isEdit' => 1])],
                'groups' => [new AccountPermissionItem(['id' => 2, 'isEdit' => 1])],

            ],
            2 => [
                'userGroupId' => 1,
                'userId' => 1,
                'isPrivate' => 0,
                'isPrivateGroup' => 0,
                'otherUserGroupEdit' => 0,
                'otherUserEdit' => 0,
                'users' => [],
                'groups' => [
                    new AccountPermissionItem(['id' => 2, 'isEdit' => 1]),
                    new AccountPermissionItem(['id' => 3, 'isEdit' => 1]),
                ],
            ],
            3 => [
                'userGroupId' => 3,
                'userId' => 3,
                'isPrivate' => 1,
                'isPrivateGroup' => 0,
                'otherUserGroupEdit' => 0,
                'otherUserEdit' => 0,
                'users' => [],
                'groups' => [],
            ],
            4 => [
                'userGroupId' => 3,
                'userId' => 3,
                'isPrivate' => 0,
                'isPrivateGroup' => 1,
                'otherUserGroupEdit' => 0,
                'otherUserEdit' => 0,
                'users' => [],
                'groups' => [],
            ],
        ];
    }

    public static function accountPropertiesProvider(): array
    {
        /**
         * Account |View      |Edit
         * 1       |u=3 g=1,2 |u=3 g=1,2
         * 2       |g=1,2,3   |g=1,2,3
         * 3       |u=3 g=3   |u=3 g=3
         * 4       |u=3       |u=3
         *
         * User | Group
         * 1    | 2
         * 2    | 1
         * 3    | 2
         * 4    | None
         * Matrix: Account | UserId | GroupId | ShouldView | ShouldEdit
         */
        return [
            [1, 2, 2, true, true],
            [1, 3, 0, true, true],
            [1, 3, 1, true, true],
            [1, 3, 2, true, true],
            [1, 4, 0, false, false],
            [1, 4, 3, false, false],
            [1, 4, 4, false, false],
            [2, 2, 1, true, true],
            [2, 2, 2, true, true],
            [2, 2, 3, true, true],
            [2, 3, 0, false, false],
            [2, 3, 3, true, true],
            [2, 4, 0, false, false],
            [2, 4, 1, true, true],
            [2, 4, 2, true, true],
            [2, 4, 3, true, true],
            [2, 4, 4, false, false],
            [3, 1, 1, false, false],
            [3, 1, 2, false, false],
            [3, 1, 3, true, true],
            [3, 2, 1, false, false],
            [3, 2, 2, false, false],
            [3, 2, 3, true, true],
            [3, 3, 0, true, true],
            [3, 3, 1, true, true],
            [3, 3, 2, true, true],
            [3, 3, 3, true, true],
            [4, 3, 0, true, true],
            [4, 3, 1, true, true],
            [4, 3, 2, true, true],
            [4, 3, 3, true, true],
        ];
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Group('acl:admin')]
    public function testGetAclForAdminApp(): void
    {
        $this->context->setUserProfile(new ProfileData([
            'accAdd' => true,
            'accView' => true,
            'accViewPass' => true,
            'accEdit' => true,
            'accEditPass' => true,
            'accFiles' => true,
            'accDelete' => true,
            'accPermission' => true,
            'accViewHistory' => true,
        ]));

        $this->checkForUserByExample(
            $this->setUpAccountEnvironment(
                self::$faker->numberBetween(1, 4),
                self::$faker->randomNumber(),
                self::$faker->randomNumber(),
                true
            ),
            $this->getExampleAclForAdmin()
        );
    }

    /**
     * @param AccountAclDto $accountAclDto The ACL dto to compile the ACL for the user
     * @param AccountPermission $example An example ACL to test against the compiled ACL
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    private function checkForUserByExample(
        AccountAclDto     $accountAclDto,
        AccountPermission $example
    ): void {
        $accountAcl = new AccountAcl(
            $this->application,
            $this->acl,
            $this->userToUserGroupService
        );

        foreach (self::ACTIONS as $action) {
            $example->setActionId($action);

            $aclUnderTest = $accountAcl->getAcl($action, $accountAclDto);

            $this->assertTrue($aclUnderTest->isCompiledAccountAccess());
            $this->assertTrue($aclUnderTest->isCompiledShowAccess());

            $this->assertEquals($example->isResultView(), $aclUnderTest->isResultView());
            $this->assertEquals($example->isResultEdit(), $aclUnderTest->isResultEdit());
            $this->assertEquals($example->isShowPermission(), $aclUnderTest->isShowPermission());

            if ($action !== AclActionsInterface::ACCOUNT_CREATE
                && $action !== AclActionsInterface::ACCOUNT_COPY_PASS
            ) {
                $this->assertEquals($example->checkAccountAccess($action), $aclUnderTest->checkAccountAccess($action));
            }

            if ($action === AclActionsInterface::ACCOUNT_VIEW
                || $action === AclActionsInterface::ACCOUNT_HISTORY_VIEW
                || $action === AclActionsInterface::ACCOUNT_DELETE
            ) {
                $this->assertEquals($example->isShowDetails(), $aclUnderTest->isShowDetails());
            }

            if ($action === AclActionsInterface::ACCOUNT_CREATE
                || $action === AclActionsInterface::ACCOUNT_COPY
            ) {
                $this->assertEquals($example->isShowPass(), $aclUnderTest->isShowPass());
            }

            if ($action === AclActionsInterface::ACCOUNT_EDIT
                || $action === AclActionsInterface::ACCOUNT_VIEW
                || $action === AclActionsInterface::ACCOUNT_HISTORY_VIEW
            ) {
                $this->assertEquals($example->isShowFiles(), $aclUnderTest->isShowFiles());
            }

            if ($action === AclActionsInterface::ACCOUNT_SEARCH
                || $action === AclActionsInterface::ACCOUNT_VIEW
                || $action === AclActionsInterface::ACCOUNT_VIEW_PASS
                || $action === AclActionsInterface::ACCOUNT_HISTORY_VIEW
                || $action === AclActionsInterface::ACCOUNT_EDIT
            ) {
                $this->assertEquals($example->isShowViewPass(), $aclUnderTest->isShowViewPass());
            }

            if ($action === AclActionsInterface::ACCOUNT_EDIT
                || $action === AclActionsInterface::ACCOUNT_CREATE
                || $action === AclActionsInterface::ACCOUNT_COPY
            ) {
                $this->assertEquals($example->isShowSave(), $aclUnderTest->isShowSave());
            }

            if ($action === AclActionsInterface::ACCOUNT_SEARCH
                || $action === AclActionsInterface::ACCOUNT_VIEW
            ) {
                $this->assertEquals($example->isShowEdit(), $aclUnderTest->isShowEdit());
            }

            if ($action === AclActionsInterface::ACCOUNT_EDIT
                || $action === AclActionsInterface::ACCOUNT_VIEW
            ) {
                $this->assertEquals($example->isShowEditPass(), $aclUnderTest->isShowEditPass());
            }

            if ($action === AclActionsInterface::ACCOUNT_SEARCH
                || $action === AclActionsInterface::ACCOUNT_DELETE
                || $action === AclActionsInterface::ACCOUNT_EDIT
            ) {
                $this->assertEquals($example->isShowDelete(), $aclUnderTest->isShowDelete());
            }

            if ($action === AclActionsInterface::ACCOUNT_HISTORY_VIEW) {
                $this->assertEquals($example->isShowRestore(), $aclUnderTest->isShowRestore());
            }

            $this->assertEquals($example->isShowLink(), $aclUnderTest->isShowLink());

            if ($action === AclActionsInterface::ACCOUNT_VIEW
                || $action === AclActionsInterface::ACCOUNT_HISTORY_VIEW
            ) {
                $this->assertEquals($example->isShowHistory(), $aclUnderTest->isShowHistory());
            }

            if ($action === AclActionsInterface::ACCOUNT_SEARCH
                || $action === AclActionsInterface::ACCOUNT_VIEW
                || $action === AclActionsInterface::ACCOUNT_EDIT
            ) {
                $this->assertEquals($example->isShowCopy(), $aclUnderTest->isShowCopy());
            }
        }
    }

    /**
     * @param int $accountId
     * @param int $userId
     * @param int $groupId
     *
     * @param bool $isAdminApp
     * @param bool|int $isAdminAcc
     *
     * @return AccountAclDto
     * @throws SPException
     */
    private function setUpAccountEnvironment(
        int $accountId,
        int $userId,
        int $groupId,
        bool $isAdminApp = false,
        bool $isAdminAcc = false
    ): AccountAclDto {
        $this->context->setUserData(
            UserDto::fromModel(
                new User(
                    [
                        'id' => $userId,
                        'userGroupId' => $groupId,
                        'isAdminApp' => $isAdminApp,
                        'isAdminAcc' => $isAdminAcc
                    ]
                )
            )
        );

        return new AccountAclDto(
            $accountId,
            self::$accounts[$accountId]['userId'],
            self::$accounts[$accountId]['users'],
            self::$accounts[$accountId]['userGroupId'],
            self::$accounts[$accountId]['groups'],
            self::$faker->unixTime()
        );
    }

    /**
     * A private account is its owner's, and the ACL is where that has to hold.
     *
     * The listing enforces it in SQL — AccountFilterBuilder::buildFilter() applies the same two
     * conditions to every query, and does so outside the administrator exemption. Until this was
     * added, AccountAclDto did not carry the flags at all, so an account the listing withheld was
     * handed over in full to anyone who asked for it by id.
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Test]
    public function aPrivateAccountIsRefusedToEveryoneButItsOwner(): void
    {
        $dto = new AccountAclDto(1, 100, [], 200, [], time(), isPrivate: true);

        $this->context->setUserData(UserDto::fromArray(['id' => 101, 'userGroupId' => 200]));

        $permission = $this->buildAccountAcl()->getAcl(AclActionsInterface::ACCOUNT_VIEW, $dto);

        self::assertFalse($permission->isResultView(), 'a non-owner was given view of a private account');
        self::assertFalse($permission->isResultEdit(), 'a non-owner was given edit of a private account');
    }

    /**
     * Including an administrator, because the query that hides it from them makes no exception
     * either.
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Test]
    public function aPrivateAccountIsRefusedToAnAdministrator(): void
    {
        $dto = new AccountAclDto(1, 100, [], 200, [], time(), isPrivate: true);

        $this->context->setUserData(
            UserDto::fromArray(['id' => 999, 'userGroupId' => 998, 'isAdminApp' => true])
        );

        self::assertFalse(
            $this->buildAccountAcl()->getAcl(AclActionsInterface::ACCOUNT_VIEW, $dto)->isResultView()
        );
    }

    /**
     * The owner keeps it, which is the whole point — the two above would be satisfied just as well
     * by a flag that refused everybody.
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Test]
    public function theOwnerKeepsTheirOwnPrivateAccount(): void
    {
        $dto = new AccountAclDto(1, 100, [], 200, [], time(), isPrivate: true);

        $this->context->setUserData(UserDto::fromArray(['id' => 100, 'userGroupId' => 200]));

        $permission = $this->buildAccountAcl()->getAcl(AclActionsInterface::ACCOUNT_VIEW, $dto);

        self::assertTrue($permission->isResultView());
        self::assertTrue($permission->isResultEdit());
    }

    /**
     * The group flag is checked against the owning group, the way the SQL checks it, and is
     * independent of the user flag.
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Test]
    public function aGroupPrivateAccountIsRefusedOutsideThatGroupAndKeptInsideIt(): void
    {
        $dto = new AccountAclDto(1, 100, [], 200, [], time(), isPrivateGroup: true);

        $this->context->setUserData(UserDto::fromArray(['id' => 101, 'userGroupId' => 201]));
        self::assertFalse($this->buildAccountAcl()->getAcl(AclActionsInterface::ACCOUNT_VIEW, $dto)->isResultView());

        $this->context->setUserData(UserDto::fromArray(['id' => 101, 'userGroupId' => 200]));
        self::assertTrue($this->buildAccountAcl()->getAcl(AclActionsInterface::ACCOUNT_VIEW, $dto)->isResultView());
    }

    private function buildAccountAcl(): AccountAcl
    {
        return new AccountAcl($this->application, $this->acl, $this->userToUserGroupService);
    }

    /**
     * @return AccountPermission
     */
    #[Group('acl:admin')]
    private function getExampleAclForAdmin(): AccountPermission
    {
        return (new AccountPermission(0))
            ->setCompiledAccountAccess(true)
            ->setCompiledShowAccess(true)
            ->setResultView(true)
            ->setResultEdit(true)
            ->setResultView(true)
            ->setResultEdit(true)
            ->setShowCopy(true)
            ->setShowPermission(true)
            ->setShowLink(true)
            ->setShowView(true)
            ->setShowViewPass(true)
            ->setShowRestore(true)
            ->setShowHistory(true)
            ->setShowDelete(true)
            ->setShowEdit(true)
            ->setShowEditPass(true)
            ->setShowFiles(true);
    }

    /**
     * @throws QueryException
     * @throws ConstraintException
     */
    #[Group('acl:admin')]
    public function testGetAclForAdminAcc(): void
    {
        $this->context->setUserProfile(new ProfileData([
            'accAdd' => true,
            'accView' => true,
            'accViewPass' => true,
            'accEdit' => true,
            'accEditPass' => true,
            'accFiles' => true,
            'accDelete' => true,
            'accPermission' => true,
            'accViewHistory' => true,
        ]));

        $exampleAcl = $this->getExampleAclForAdmin()->setShowLink(false);

        $this->checkForUserByExample(
            $this->setUpAccountEnvironment(
                self::$faker->numberBetween(1, 4),
                self::$faker->randomNumber(),
                self::$faker->randomNumber(),
                false,
                true
            ),
            $exampleAcl
        );
    }

    /**
     * @param int $accountId
     * @param int $userId
     * @param int $groupId
     * @param bool $shouldView
     * @param bool $shouldEdit
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Group('acl:admin')]
    #[DataProvider('accountPropertiesProvider')]
    public function testCheckViewPass(
        int $accountId,
        int $userId,
        int $groupId,
        bool $shouldView = true,
        bool $shouldEdit = true
    ): void {
        $shouldViewOrEdit = $shouldView || $shouldEdit;

        $this->context->setUserProfile(new ProfileData(['accViewPass' => $shouldView]));

        $example = (new AccountPermission(0))
            ->setCompiledAccountAccess(true)
            ->setCompiledShowAccess(true)
            ->setResultView($shouldViewOrEdit)
            ->setResultEdit($shouldEdit)
            ->setShowViewPass($shouldView);

        $this->checkForUserByExample($this->setUpAccountEnvironment($accountId, $userId, $groupId), $example);
    }

    /**
     * @param int $accountId
     * @param int $userId
     * @param int $groupId
     * @param bool $shouldView
     * @param bool $shouldEdit
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Group('acl:admin')]
    #[DataProvider('accountPropertiesProvider')]
    public function testCheckDelete(
        int $accountId,
        int $userId,
        int $groupId,
        bool $shouldView = true,
        bool $shouldEdit = true
    ): void {
        $shouldViewOrEdit = $shouldView || $shouldEdit;

        $this->context->setUserProfile(new ProfileData(['accDelete' => $shouldView]));

        $example = (new AccountPermission(0))
            ->setCompiledAccountAccess(true)
            ->setCompiledShowAccess(true)
            ->setResultView($shouldViewOrEdit)
            ->setResultEdit($shouldEdit)
            ->setShowDelete($shouldEdit);

        $this->checkForUserByExample($this->setUpAccountEnvironment($accountId, $userId, $groupId), $example);
    }

    /**
     * @param int $accountId
     * @param int $userId
     * @param int $groupId
     * @param bool $shouldView
     * @param bool $shouldEdit
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Group('acl:admin')]
    #[DataProvider('accountPropertiesProvider')]
    public function testEditPass(
        int $accountId,
        int $userId,
        int $groupId,
        bool $shouldView = true,
        bool $shouldEdit = true
    ): void {
        $shouldViewOrEdit = $shouldView || $shouldEdit;

        $this->context->setUserProfile(new ProfileData(['accEditPass' => $shouldEdit]));

        $example = (new AccountPermission(0))
            ->setCompiledAccountAccess(true)
            ->setCompiledShowAccess(true)
            ->setResultView($shouldViewOrEdit)
            ->setResultEdit($shouldEdit)
            ->setShowEditPass($shouldEdit);

        $this->checkForUserByExample($this->setUpAccountEnvironment($accountId, $userId, $groupId), $example);
    }

    /**
     * @param int $accountId
     * @param int $userId
     * @param int $groupId
     * @param bool $shouldView
     * @param bool $shouldEdit
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Group('acl:admin')]
    #[DataProvider('accountPropertiesProvider')]
    public function testEditAndRestore(
        int $accountId,
        int $userId,
        int $groupId,
        bool $shouldView = true,
        bool $shouldEdit = true
    ): void {
        $shouldViewOrEdit = $shouldView || $shouldEdit;

        $this->context->setUserProfile(new ProfileData(['accEdit' => $shouldEdit]));

        $example = (new AccountPermission(0))
            ->setCompiledAccountAccess(true)
            ->setCompiledShowAccess(true)
            ->setResultView($shouldViewOrEdit)
            ->setResultEdit($shouldEdit)
            ->setShowEdit($shouldEdit)
            ->setShowRestore($shouldEdit);

        $this->checkForUserByExample($this->setUpAccountEnvironment($accountId, $userId, $groupId), $example);
    }

    /**
     * @param int $accountId
     * @param int $userId
     * @param int $groupId
     * @param bool $shouldView
     * @param bool $shouldEdit
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Group('acl:admin')]
    #[DataProvider('accountPropertiesProvider')]
    public function testCheckPermission(
        int $accountId,
        int $userId,
        int $groupId,
        bool $shouldView = true,
        bool $shouldEdit = true
    ): void {
        $shouldViewOrEdit = $shouldView || $shouldEdit;

        $this->context->setUserProfile(new ProfileData(['accPermission' => $shouldEdit]));

        $example = (new AccountPermission(0))
            ->setCompiledAccountAccess(true)
            ->setCompiledShowAccess(true)
            ->setResultView($shouldViewOrEdit)
            ->setResultEdit($shouldEdit)
            ->setShowPermission($shouldEdit);

        $this->checkForUserByExample($this->setUpAccountEnvironment($accountId, $userId, $groupId), $example);
    }

    /**
     * @param int $accountId
     * @param int $userId
     * @param int $groupId
     * @param bool $shouldView
     * @param bool $shouldEdit
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Group('acl:admin')]
    #[DataProvider('accountPropertiesProvider')]
    public function testViewFiles(
        int $accountId,
        int $userId,
        int $groupId,
        bool $shouldView = true,
        bool $shouldEdit = true
    ): void {
        $shouldViewOrEdit = $shouldView || $shouldEdit;

        $this->context->setUserProfile(new ProfileData(['accFiles' => $shouldEdit]));

        $example = (new AccountPermission(0))
            ->setCompiledAccountAccess(true)
            ->setCompiledShowAccess(true)
            ->setResultView($shouldViewOrEdit)
            ->setResultEdit($shouldEdit)
            ->setShowFiles($shouldView);

        $this->checkForUserByExample($this->setUpAccountEnvironment($accountId, $userId, $groupId), $example);
    }

    /**
     * @param int $accountId
     * @param int $userId
     * @param int $groupId
     * @param bool $shouldView
     * @param bool $shouldEdit
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Group('acl:admin')]
    #[DataProvider('accountPropertiesProvider')]
    public function testCheckView(
        int $accountId,
        int $userId,
        int $groupId,
        bool $shouldView = true,
        bool $shouldEdit = true
    ): void {
        $shouldViewOrEdit = $shouldView || $shouldEdit;

        $this->context->setUserProfile(new ProfileData([
            'accView' => $shouldViewOrEdit,
            'accEdit' => $shouldEdit,
        ]));

        $example = (new AccountPermission(0))
            ->setCompiledAccountAccess(true)
            ->setCompiledShowAccess(true)
            ->setResultView($shouldViewOrEdit)
            ->setResultEdit($shouldEdit)
            ->setShowView($shouldViewOrEdit)
            ->setShowEdit($shouldEdit)
            ->setShowRestore($shouldEdit)
            ->setShowPermission(
                AccountAcl::getShowPermission($this->context->getUserData(), $this->context->getUserProfile())
            );

        $this->checkForUserByExample($this->setUpAccountEnvironment($accountId, $userId, $groupId), $example);
    }

    /**
     * An account listing compiles one ACL per row, and each one needs the logged-in user's
     * groups — the only query in the whole ACL computation. It must be issued once per request,
     * not once per account.
     *
     * @throws Exception
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testGroupsForUserAreQueriedOncePerRequest(): void
    {
        $userId = 2;
        $account = self::$accounts[2];

        $userToUserGroupService = $this->createMock(UserToUserGroupService::class);
        $userToUserGroupService->expects(self::once())
                               ->method('getGroupsForUser')
                               ->with($userId)
                               ->willReturn([new UserToUserGroup(['userGroupId' => $account['userGroupId']])]);

        $this->context->setUserData(
            UserDto::fromModel(
                new User(
                    [
                        'id' => $userId,
                        'userGroupId' => 99,
                        'isAdminApp' => false,
                        'isAdminAcc' => false
                    ]
                )
            )
        );

        $accountAclService = new AccountAcl($this->application, $this->acl, $userToUserGroupService);

        foreach (range(1, 5) as $accountId) {
            $accountAcl = $accountAclService->getAcl(
                AclActionsInterface::ACCOUNT_VIEW,
                new AccountAclDto(
                    $accountId,
                    $account['userId'],
                    $account['users'],
                    $account['userGroupId'],
                    $account['groups'],
                    self::$faker->unixTime()
                )
            );

            // Access is granted through the group membership, i.e. the memoised value is the
            // one actually driving the result — not just an unused cache entry.
            self::assertTrue($accountAcl->isUserInGroups());
            self::assertTrue($accountAcl->isResultView());
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        $actions = $this->createStub(ActionsInterface::class);

        $this->acl = new Acl($this->context, $this->application->getEventDispatcher(), $actions);
        $this->userToUserGroupService = $this->createStub(UserToUserGroupService::class);
        $this->userToUserGroupService->method('getGroupsForUser')
                                     ->willReturnMap([
                                                         [1, [new UserToUserGroup(['userGroupId' => 2])]],
                                                         [2, [new UserToUserGroup(['userGroupId' => 1])]],
                                                         [3, [new UserToUserGroup(['userGroupId' => 2])]],
                                                         [4, []],
                                                     ]);
    }

    /**
     * Shared only to be viewed it cannot be edited, and with two groups the best right counts,
     * whichever comes first.
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    #[Test]
    public function theRightToEditIsTheOneOfTheShares(): void
    {
        $this->config->getConfigData()->setAccountFullGroupAccess(true);
        $this->userToUserGroupService = $this->createStub(UserToUserGroupService::class);
        $this->userToUserGroupService
            ->method('getGroupsForUser')
            ->willReturn([new UserToUserGroup(['userId' => 5, 'userGroupId' => 6])]);
        $this->context->setUserData(UserDto::fromArray(['id' => 5, 'userGroupId' => 4]));

        $view = new AccountPermissionItem(['id' => 4, 'isEdit' => 0]);
        $edit = new AccountPermissionItem(['id' => 6, 'isEdit' => 1]);

        foreach ([[[$view], false], [[$view, $edit], true], [[$edit, $view], true]] as [$groups, $mayEdit]) {
            $permission = $this->buildAccountAcl()->getAcl(
                AclActionsInterface::ACCOUNT_EDIT,
                new AccountAclDto(1, 1, [], 1, $groups, time())
            );

            self::assertTrue($permission->isResultView());
            self::assertSame($mayEdit, $permission->isResultEdit());
        }
    }
}
