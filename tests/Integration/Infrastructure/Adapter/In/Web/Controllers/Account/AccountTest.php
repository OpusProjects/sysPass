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

namespace SP\Tests\Integration\Infrastructure\Adapter\In\Web\Controllers\Account;

use SP\Tests\Support\LegacyData;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use Defuse\Crypto\Exception\EnvironmentIsBrokenException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Exception;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Infrastructure\Crypt\Crypt;
use SP\Domain\Crypt\Vault;
use SP\Domain\Account\Adapters\AccountPassItemWithIdAndName;
use SP\Domain\Account\Dtos\PublicLinkKey;
use SP\Domain\Account\Models\Account;
use SP\Domain\Account\Models\AccountHistory;
use SP\Domain\Account\Models\AccountHistoryView;
use SP\Domain\Account\Models\AccountSearchView;
use SP\Domain\Account\Models\AccountView;
use SP\Domain\Account\Models\PublicLink;
use SP\Domain\Common\Models\Item;
use SP\Domain\Common\Models\Simple;
use SP\Domain\Core\Exceptions\CryptException;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\User as UserModel;
use SP\Domain\Common\Dtos\QueryResult;
use SP\Infrastructure\Database\QueryData;
use SP\Tests\Support\BodyChecker;
use SP\Tests\Support\Generators\AccountDataGenerator;
use SP\Tests\Support\Generators\PublicLinkDataGenerator;
use SP\Tests\Support\Generators\UserDataGenerator;
use SP\Tests\Support\InjectConfigParam;
use SP\Tests\Support\InjectCrypt;
use SP\Tests\Support\InjectVault;
use SP\Tests\Support\IntegrationTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Class AccountTest
 */
#[Group('integration')]
#[InjectVault]
class AccountTest extends IntegrationTestCase
{
    /** Over 50 bytes, with a space and a multibyte letter where a wrap would fall. */
    private const LONG_TEXT = 'correct horse battery staple correct horse batter ñandú ñandú ñandú';

    private const UNLISTABLE_ACCOUNT_NAME = 'an-account-this-user-cannot-list';

    private const OWNER_NAME = 'Fixture Person';
    private const GROUP_NAME = 'Fixture Team';

    protected function getUserDataDto(): UserDto
    {
        $userPreferences = UserDataGenerator::factory()->buildUserPreferencesData()->mutate(['topNavbar' => true]);
        return parent::getUserDataDto()->mutate(['preferences' => $userPreferences]);
    }

    protected function getUserProfile(): ProfileData
    {
        return new ProfileData(
            [
                'accAdd' => true,
                'accViewPass' => true,
                'accViewHistory' => true,
                'accDelete' => true
            ]
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerViewPassHistory')]
    #[InjectCrypt]
    public function viewPassHistory()
    {
        $this->addDatabaseMapperResolver(
            AccountPassItemWithIdAndName::class,
            new QueryResult([
                                AccountPassItemWithIdAndName::buildFromSimpleModel(
                                    AccountDataGenerator::factory()->buildAccountDataView()
                                )
                            ])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'get',
                'index.php',
                [
                    'r' => sprintf(
                        "account/viewPassHistory/id/%d",
                        self::$faker->randomNumber(3)
                    )
                ]
            )
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerViewPass')]
    #[InjectCrypt]
    public function viewPass()
    {
        $this->addDatabaseMapperResolver(
            AccountPassItemWithIdAndName::class,
            new QueryResult([
                                AccountPassItemWithIdAndName::buildFromSimpleModel(
                                    AccountDataGenerator::factory()->buildAccountDataView()
                                )
                            ])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'get',
                'index.php',
                [
                    'r' => sprintf(
                        "account/viewPass/id/%d",
                        self::$faker->randomNumber(3)
                    )
                ]
            )
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws CryptException
     * @throws EnvironmentIsBrokenException
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerViewLink')]
    public function viewLink()
    {
        $account = serialize(Simple::buildFromSimpleModel(AccountDataGenerator::factory()->buildAccount()));
        $publicLinkKey = new PublicLinkKey($this->passwordSalt);

        $vault = Vault::factory(new Crypt())->saveData($account, $publicLinkKey->getKey());

        $publicLink = PublicLinkDataGenerator::factory()
                                             ->buildPublicLink()
                                             ->mutate(
                                                 [
                                                     'dateExpire' => time() + 100,
                                                     'maxCountViews' => 3,
                                                     'countViews' => 0,
                                                     'hash' => $publicLinkKey->getHash(),
                                                     'data' => $vault->getSerialized()
                                                 ]
                                             );
        $this->addDatabaseMapperResolver(PublicLink::class, new QueryResult([$publicLink]));

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account/viewLink/' . self::$faker->sha1()])
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * The links made in sysPass 3 hold its own classes, and what it did not read is left at its
     * defaults. Each visit to one ended in an error and used up a view.
     *
     * @throws ContainerExceptionInterface
     * @throws CryptException
     * @throws EnvironmentIsBrokenException
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerViewLink')]
    public function viewLinkOfSysPass3(): void
    {
        $account = [
            'id' => 1, 'userId' => 0, 'userGroupId' => 0, 'userEditId' => 0, 'name' => 'An account',
            'clientId' => 0, 'categoryId' => 0, 'login' => 'a_login', 'url' => '', 'pass' => 'a_password',
            'key' => null, 'notes' => '', 'otherUserEdit' => false, 'otherUserGroupEdit' => false,
            'dateAdd' => 0, 'dateEdit' => 0, 'countView' => 0, 'countDecrypt' => 0, 'isPrivate' => 0,
            'isPrivateGroup' => 0, 'passDate' => 0, 'passDateChange' => 0, 'parentId' => 0,
            'usersId' => [], 'userGroupsId' => [], 'tags' => [], 'categoryName' => 'A category',
            'clientName' => 'A client', 'userGroupName' => '', 'userName' => '', 'userLogin' => '',
            'userEditName' => '', 'userEditLogin' => '', 'publicLinkHash' => '',
        ];

        $publicLinkKey = new PublicLinkKey($this->passwordSalt);
        $vault = Vault::factory(new Crypt())->saveData(
            LegacyData::build('SP\\DataModel\\AccountExtData', $account, array_keys($account)),
            $publicLinkKey->getKey()
        );

        $publicLink = PublicLinkDataGenerator::factory()->buildPublicLink()->mutate(
            [
                'dateExpire' => time() + 100,
                'maxCountViews' => 3,
                'countViews' => 0,
                'hash' => $publicLinkKey->getHash(),
                'data' => LegacyData::serialize($vault, 'SP\\Core\\Crypt\\Vault')
            ]
        );
        $this->addDatabaseMapperResolver(PublicLink::class, new QueryResult([$publicLink]));

        IntegrationTestCase::runApp(
            $this->buildContainer(
                IntegrationTestCase::buildRequest(
                    'get',
                    'index.php',
                    ['r' => 'account/viewLink/' . self::$faker->sha1()]
                )
            )
        );
    }

    /**
     * Account.login/url/notes are nullable columns, and an account created without them is
     * ordinary — the generator populates all three, so the case never reached AccountViewDto,
     * whose parameters were typed as non-nullable strings.
     *
     * @throws ContainerExceptionInterface
     * @throws CryptException
     * @throws EnvironmentIsBrokenException
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function viewLinkWithNullableFieldsUnset()
    {
        $account = serialize(
            Simple::buildFromSimpleModel(
                AccountDataGenerator::factory()
                                    ->buildAccount()
                                    ->mutate(['login' => null, 'url' => null, 'notes' => null])
            )
        );

        $publicLinkKey = new PublicLinkKey($this->passwordSalt);
        $vault = Vault::factory(new Crypt())->saveData($account, $publicLinkKey->getKey());

        $publicLink = PublicLinkDataGenerator::factory()
                                             ->buildPublicLink()
                                             ->mutate(
                                                 [
                                                     'dateExpire' => time() + 100,
                                                     'maxCountViews' => 3,
                                                     'countViews' => 0,
                                                     'hash' => $publicLinkKey->getHash(),
                                                     'data' => $vault->getSerialized()
                                                 ]
                                             );

        $this->addDatabaseMapperResolver(PublicLink::class, new QueryResult([$publicLink]));

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account/viewLink/' . self::$faker->sha1()])
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputRegex('/box-popup|account-link|<html/i');
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerViewHistory')]
    public function viewHistory()
    {
        // Fixed rather than drawn: the body checker looks for these exact strings in the Owner and
        // Main Group cells, and a faker name would have to be carried across to it.
        $accountHistory = AccountDataGenerator::factory()
                                              ->buildAccountHistoryData()
                                              ->mutate([
                                                           'userName' => self::OWNER_NAME,
                                                           'userGroupName' => self::GROUP_NAME,
                                                           'userEditName' => self::$faker->userName(),
                                                           'userEditLogin' => self::$faker->userName(),
                                                       ]);
        $this->addDatabaseMapperResolver(
            AccountHistoryView::class,
            new QueryResult([$accountHistory])
        );

        $this->addDatabaseMapperResolver(
            Item::class,
            new QueryResult(
                [
                    new Item(
                        ['id' => self::$faker->randomNumber(3), 'name' => self::$faker->colorName()]
                    )
                ]
            )
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'get',
                'index.php',
                ['r' => 'account/viewHistory/id/' . self::$faker->randomNumber(3)]
            )
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerView')]
    public function view()
    {
        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([AccountDataGenerator::factory()->buildAccountDataView()])
        );

        $this->addDatabaseMapperResolver(
            Item::class,
            new QueryResult(
                [
                    new Item(
                        ['id' => self::$faker->randomNumber(3), 'name' => self::$faker->colorName()]
                    )
                ]
            )
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'get',
                'index.php',
                ['r' => 'account/view/id/' . self::$faker->randomNumber(3)]
            )
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerSearch')]
    public function search()
    {
        $accountSearchView = AccountDataGenerator::factory()->buildAccountSearchView();

        $this->addDatabaseMapperResolver(
            AccountSearchView::class,
            QueryResult::withTotalNumRows([$accountSearchView], 1)
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'account/search'],
                ['search' => $accountSearchView->getName()]
            )
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectConfigParam]
    public function saveRequest()
    {
        $accountDataGenerator = AccountDataGenerator::factory();

        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([$accountDataGenerator->buildAccountDataView()])
        );

        // Real User models (not stubs exposing a public $email) so the "email" extra
        // built via ->getEmail() on each user actually exercises the model's protected
        // property access: a bug here would fatal (Error: Cannot access protected
        // property) rather than merely mis-assert.
        $this->addDatabaseMapperResolver(
            UserModel::class,
            new QueryResult(
                [
                    UserDataGenerator::factory()->buildUserData(),
                    UserDataGenerator::factory()->buildUserData(),
                ]
            )
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'account/saveRequest/100'],
                ['description' => self::$faker->text()]
            )
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString(
            '{"status":"OK","description":"Request done","data":{"itemId":100,"nextAction":"1"}}'
        );
    }

    /**
     * The route names two things — the history entry to restore, and the account to restore it
     * into — and both come from the request. The ACL is checked against the account; the write
     * goes to whichever account the entry belongs to.
     *
     * Left unrelated, that is an account somebody may edit satisfying the check while a history
     * entry belonging to another account is the thing actually restored, reverting it to an
     * earlier version — undoing a password rotation, for instance. So a mismatch is refused.
     *
     * This does not need the ACL closed to mean something, which is what makes it expressible in
     * this harness: the ACL is stubbed open here, and the request is refused anyway.
     *
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectConfigParam]
    public function saveEditRestoreRefusesAHistoryEntryFromAnotherAccount()
    {
        $accountDataGenerator = AccountDataGenerator::factory();

        $accountId = self::$faker->numberBetween(1, 499);
        $anotherAccountId = $accountId + 500;

        $this->addDatabaseMapperResolver(
            AccountHistoryView::class,
            new QueryResult([
                $accountDataGenerator->buildAccountHistoryData()->mutate(['accountId' => $anotherAccountId]),
            ])
        );

        $this->addDatabaseMapperResolver(
            Account::class,
            new QueryResult([$accountDataGenerator->buildAccount()])
        );

        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([$accountDataGenerator->buildAccountDataView()])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => sprintf('account/saveEditRestore/%d/%d', self::$faker->numberBetween(1, 999), $accountId)]
            )
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString(
            '{"status":"ERROR","description":"The history entry does not belong to this account","data":null}'
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectConfigParam]
    public function saveEditRestore()
    {
        $accountDataGenerator = AccountDataGenerator::factory();

        $historyId = self::$faker->numberBetween(1, 999);
        $accountId = self::$faker->numberBetween(1, 999);

        // The entry has to belong to the account being restored. It used to be built with an
        // accountId of its own — an independent random number — and the restore went through
        // anyway, which was the defect: the ACL is checked against the id in the route while the
        // write goes to the account the entry names.
        $this->addDatabaseMapperResolver(
            AccountHistoryView::class,
            new QueryResult([
                $accountDataGenerator->buildAccountHistoryData()->mutate(['accountId' => $accountId]),
            ])
        );

        $this->addDatabaseMapperResolver(
            Account::class,
            new QueryResult([$accountDataGenerator->buildAccount()->mutate(['isPrivate' => 0, 'isPrivateGroup' => 0])])
        );

        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([$accountDataGenerator->buildAccountDataView()])
        );

        $account = $accountDataGenerator->buildAccount();

        $paramsPost = [
            'password' => $account->getPass(),
            'password_repeat' => $account->getPass(),
        ];

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => sprintf("account/saveEditRestore/%d/%d", $historyId, $accountId)],
                $paramsPost
            )
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString(
            '{"status":"OK","description":"Account restored","data":{"itemId":'
            . $accountId .
            ',"nextAction":"3"}}'
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectConfigParam]
    public function saveEditPass()
    {
        $accountDataGenerator = AccountDataGenerator::factory();

        $this->addDatabaseMapperResolver(
            Account::class,
            new QueryResult([$accountDataGenerator->buildAccount()])
        );

        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([$accountDataGenerator->buildAccountDataView()])
        );

        $account = $accountDataGenerator->buildAccount();

        $paramsPost = [
            'password' => $account->getPass(),
            'password_repeat' => $account->getPass(),
        ];

        $accountId = self::$faker->randomNumber(3);

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'account/saveEditPass/' . $accountId],
                $paramsPost
            )
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString(
            '{"status":"OK","description":"Password updated","data":{"itemId":' . $accountId .
            ',"nextAction":"3"}}'
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectConfigParam]
    public function saveEdit()
    {
        $accountDataGenerator = AccountDataGenerator::factory();

        $this->addDatabaseMapperResolver(
            Account::class,
            new QueryResult([$accountDataGenerator->buildAccount()])
        );

        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([$accountDataGenerator->buildAccountDataView()])
        );

        $account = $accountDataGenerator->buildAccount();

        $paramsPost = [
            'name' => $account->getName(),
            'login' => $account->getLogin(),
            'client_id' => $account->getClientId(),
            'category_id' => $account->getCategoryId(),
            'password' => $account->getPass(),
            'password_repeat' => $account->getPass(),
            'owner_id' => $account->getUserId(),
            'notes' => $account->getNotes(),
            'private_enabled' => $account->getIsPrivate(),
            'private_group_enabled' => $account->getIsPrivateGroup(),
            'password_date_expire_unix' => $account->getPassDate(),
            'parent_account_id' => $account->getParentId(),
            'main_usergroup_id' => $account->getUserGroupId(),
            'other_users_view_update' => 1,
            'other_users_view' => [1, 2, 3],
            'other_users_edit_update' => 1,
            'other_users_edit' => [4, 5, 6],
            'other_usergroups_view_update' => 1,
            'other_usergroups_view' => [8, 9, 10],
            'other_usergroups_edit_update' => 1,
            'other_usergroups_edit' => [11, 12, 13],
            'tags_update' => 1,
            'tags' => [15, 16, 17],
        ];

        $accountId = self::$faker->randomNumber(3);

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'account/saveEdit/' . $accountId],
                $paramsPost
            )
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString(
            '{"status":"OK","description":"Account updated","data":{"itemId":' . $accountId .
            ',"nextAction":"3"}}'
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectConfigParam]
    public function saveDelete()
    {
        $accountDataGenerator = AccountDataGenerator::factory();

        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([$accountDataGenerator->buildAccountDataView()])
        );

        $this->addDatabaseMapperResolver(
            Account::class,
            new QueryResult([$accountDataGenerator->buildAccount()->mutate(['isPrivate' => 0, 'isPrivateGroup' => 0])])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('post', 'index.php', ['r' => 'account/saveDelete/1'])
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString(
            '{"status":"OK","description":"Account removed","data":null}'
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerCopy')]
    public function copy()
    {
        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([AccountDataGenerator::factory()->buildAccountDataView()])
        );

        $this->addDatabaseMapperResolver(
            Item::class,
            new QueryResult(
                [
                    new Item(
                        ['id' => self::$faker->randomNumber(3), 'name' => self::$faker->colorName()]
                    )
                ]
            )
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'get',
                'index.php',
                ['r' => 'account/copy/id/' . self::$faker->randomNumber(3)]
            )
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectCrypt]
    public function copyPass()
    {
        $this->addDatabaseMapperResolver(
            AccountPassItemWithIdAndName::class,
            new QueryResult([
                                AccountPassItemWithIdAndName::buildFromSimpleModel(
                                    AccountDataGenerator::factory()->buildAccountDataView()
                                )
                            ])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'get',
                'index.php',
                ['r' => 'account/copyPass/id/' . self::$faker->randomNumber(3)]
            )
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString('{"status":"OK","description":"Password copied","data":{"accpass":"some_data"}}');
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectCrypt]
    public function copyPassHistory()
    {
        $this->addDatabaseMapperResolver(
            AccountPassItemWithIdAndName::class,
            new QueryResult([
                                AccountPassItemWithIdAndName::buildFromSimpleModel(
                                    AccountDataGenerator::factory()->buildAccountDataView()
                                )
                            ])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'get',
                'index.php',
                ['r' => 'account/copyPassHistory/id/' . self::$faker->randomNumber(3)]
            )
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString('{"status":"OK","description":"Password copied","data":{"accpass":"some_data"}}');
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerCreate')]
    public function create()
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account/create'])
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerDelete')]
    public function delete()
    {
        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([AccountDataGenerator::factory()->buildAccountDataView()])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account/delete/100'])
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * Without a route id the dispatcher must refuse the call, the same way it does for the
     * other single-account actions, instead of passing null into getByIdEnriched(int).
     *
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function deleteWithoutIdIsRejectedNotFatal()
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account/delete'])
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputRegex('/Method parameter expects a value/');
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerEdit')]
    public function edit()
    {
        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([AccountDataGenerator::factory()->buildAccountDataView()])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'get',
                'index.php',
                ['r' => 'account/edit/' . self::$faker->randomNumber(3)]
            )
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerIndex')]
    public function index()
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account'])
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerRequestAccess')]
    public function requestAccess()
    {
        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([AccountDataGenerator::factory()->buildAccountDataView()])
        );

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'get',
                'index.php',
                ['r' => 'account/requestAccess/' . self::$faker->randomNumber(3)]
            )
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * Requesting a modification does not name an account the caller could not have found.
     *
     * `ACCOUNT_REQUEST` answers `true` for every signed-in user — it is in the same unconditional
     * arm as the notification actions — and the controller read the account with
     * `getByIdEnriched()`, whose query is a bare `WHERE id = :id`. `AccountRequestHelper` is the
     * one helper in its directory that does not call `checkAccess()`, where `AccountHelper` and
     * `AccountHistoryHelper` both do. So any authenticated user could walk the ids and read back
     * each account's name and client — including accounts marked private, which the search filter
     * withholds from everybody, administrators included.
     *
     * The fix cannot be the usual per-account ACL check: this feature exists to ask about an
     * account you can see listed and cannot open, which under global search is an account you have
     * no relationship with. The bound is the search filter, which is what decides listability.
     *
     * The two queries are told apart by their statement rather than by their mapper, because both
     * map to `AccountView` — only the filtered one joins `AccountToUser`, and on the old code no
     * statement did, so the account was found and rendered.
     *
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerRequestAccessRefused')]
    public function requestAccessDoesNotNameAnAccountTheUserCannotList()
    {
        $account = AccountDataGenerator::factory()->buildAccountDataView()->mutate(
            ['name' => self::UNLISTABLE_ACCOUNT_NAME]
        );

        // Not a static closure: the harness binds it with Closure::call(). Everything other than
        // the account read has to keep answering the way the harness's default does, or the
        // request fails before it renders and the assertion below passes for the wrong reason.
        $this->databaseQueryResolver = function (QueryData $queryData) use ($account): QueryResult {
            if ($queryData->getMapClassName() !== AccountView::class) {
                return new QueryResult([], 1, 100);
            }

            if (str_contains($queryData->getQuery()->getStatement(), 'AccountToUser')) {
                // The filtered read: this user could not have listed it.
                return new QueryResult([]);
            }

            return new QueryResult([$account]);
        };

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account/requestAccess/100'])
        );

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectCrypt]
    public function saveCopy()
    {
        $accountDataGenerator = AccountDataGenerator::factory();

        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([$accountDataGenerator->buildAccountDataView()])
        );

        $account = $accountDataGenerator->buildAccount();

        $paramsPost = [
            'name' => $account->getName(),
            'login' => $account->getLogin(),
            'client_id' => $account->getClientId(),
            'category_id' => $account->getCategoryId(),
            'password' => $account->getPass(),
            'password_repeat' => $account->getPass(),
            'owner_id' => $account->getUserId(),
            'notes' => $account->getNotes(),
            'private_enabled' => $account->getIsPrivate(),
            'private_group_enabled' => $account->getIsPrivateGroup(),
            'password_date_expire_unix' => $account->getPassDate(),
            'parent_account_id' => $account->getParentId(),
            'main_usergroup_id' => $account->getUserGroupId(),
            'other_users_view_update' => 1,
            'other_users_view' => [1, 2, 3],
            'other_users_edit_update' => 1,
            'other_users_edit' => [4, 5, 6],
            'other_usergroups_view_update' => 1,
            'other_usergroups_view' => [8, 9, 10],
            'other_usergroups_edit_update' => 1,
            'other_usergroups_edit' => [11, 12, 13],
            'tags_update' => 1,
            'tags' => [15, 16, 17],
        ];

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('post', 'index.php', ['r' => 'account/saveCopy'], $paramsPost)
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString(
            '{"status":"OK","description":"Account created","data":{"itemId":100,"nextAction":"5"}}'
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[InjectCrypt]
    public function saveCreate()
    {
        $accountDataGenerator = AccountDataGenerator::factory();

        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([$accountDataGenerator->buildAccountDataView()])
        );

        $account = $accountDataGenerator->buildAccount();

        $paramsPost = [
            'name' => $account->getName(),
            'login' => $account->getLogin(),
            'client_id' => $account->getClientId(),
            'category_id' => $account->getCategoryId(),
            'password' => $account->getPass(),
            'password_repeat' => $account->getPass(),
            'owner_id' => $account->getUserId(),
            'notes' => $account->getNotes(),
            'private_enabled' => $account->getIsPrivate(),
            'private_group_enabled' => $account->getIsPrivateGroup(),
            'password_date_expire_unix' => $account->getPassDate(),
            'parent_account_id' => $account->getParentId(),
            'main_usergroup_id' => $account->getUserGroupId(),
            'other_users_view_update' => 1,
            'other_users_view' => [1, 2, 3],
            'other_users_edit_update' => 1,
            'other_users_edit' => [4, 5, 6],
            'other_usergroups_view_update' => 1,
            'other_usergroups_view' => [8, 9, 10],
            'other_usergroups_edit_update' => 1,
            'other_usergroups_edit' => [11, 12, 13],
            'tags_update' => 1,
            'tags' => [15, 16, 17],
        ];

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('post', 'index.php', ['r' => 'account/saveCreate'], $paramsPost)
        );

        IntegrationTestCase::runApp($container);

        $this->expectOutputString(
            '{"status":"OK","description":"Account created","data":{"itemId":100,"nextAction":"5"}}'
        );
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerCopy(string $output): void
    {
        $crawler = new Crawler($output);
        $filter = $crawler->filterXPath(
            '//div[@class="data-container"]//form[@name="frmaccount"]|//div[@class="item-actions"]//button'
        )->extract(['id']);

        self::assertCount(3, $filter);
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerViewPassHistory(string $output): void
    {
        $json = json_decode($output);

        $crawler = new Crawler($json->data->html);
        $filter = $crawler->filterXPath(
            '//div[@id="box-popup" and @class="box-password-view"]//table//td[starts-with(@class,"dialog-text")]|//button'
        )->extract(['_name']);

        self::assertCount(4, $filter);
        self::assertFalse($json->data->useimage);
        self::assertEquals('OK', $json->status);
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerViewPass(string $output): void
    {
        $json = json_decode($output);

        $crawler = new Crawler($json->data->html);
        $filter = $crawler->filterXPath(
            '//div[@id="box-popup" and @class="box-password-view"]//table//td[starts-with(@class,"dialog-text")]|//button'
        )->extract(['_name']);

        self::assertCount(4, $filter);
        self::assertFalse($json->data->useimage);
        self::assertEquals('OK', $json->status);
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerViewLink(string $output): void
    {
        $crawler = new Crawler($output);
        $filter = $crawler->filterXPath(
            '//div[@id="actions" and @class="public-link"]//table[@class="data"]|//div[@class="item-actions"]//button'
        )->extract(['id']);

        self::assertCount(2, $filter);
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerViewHistory(string $output): void
    {
        $crawler = new Crawler($output);
        $filter = $crawler->filterXPath(
            '//div[@class="data-container"]//form[@name="frmaccount"]|//div[@class="item-actions"]//button'
        )->extract(['id']);

        self::assertCount(2, $filter);

        // A history row stores the owner and the group as ids, and the detail view shows both by
        // name. Asserted against the cells: with a name missing the rows still render, just empty,
        // so anything looser passes on the broken output. Owner matters most — it falls back to
        // the account's login, which looks like a filled-in field naming the wrong person.
        self::assertSame(self::OWNER_NAME, self::valueCellFor($crawler, 'Owner'));
        self::assertSame(self::GROUP_NAME, self::valueCellFor($crawler, 'Main Group'));
    }

    /**
     * The value cell of a labelled detail row, with the label the cell repeats for narrow screens
     * stripped back off.
     */
    private static function valueCellFor(Crawler $crawler, string $label): string
    {
        $cell = $crawler->filterXPath(
            sprintf("//td[normalize-space()='%s']/following-sibling::td[1]", $label)
        );

        self::assertCount(1, $cell, sprintf('No "%s" row was rendered', $label));

        return trim(str_replace($label, '', $cell->text()));
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerView(string $output): void
    {
        $crawler = new Crawler($output);
        $filter = $crawler->filterXPath(
            '//div[@class="data-container"]//form[@name="frmaccount"]|//div[@class="item-actions"]//button'
        )->extract(['id']);

        self::assertCount(2, $filter);
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerSearch(string $output): void
    {
        $json = json_decode($output);

        $crawler = new Crawler($json->data->html);
        $filter = $crawler->filterXPath('//div[@id="res-content"]/div')->extract(['id']);

        self::assertCount(4, $filter);
        self::assertEquals('OK', $json->status);
    }

    /**
     * The account's name is nowhere in what was sent back.
     */
    private function outputCheckerRequestAccessRefused(string $output): void
    {
        self::assertStringNotContainsString(self::UNLISTABLE_ACCOUNT_NAME, $output);
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerRequestAccess(string $output): void
    {
        $crawler = new Crawler($output);
        $filter = $crawler->filterXPath(
            '//div[@class="data-container"]//form[@name="requestmodify" and @data-action-route="account/saveRequest"]|//div[@class="item-actions"]//button'
        )->extract(['id']);

        self::assertCount(3, $filter);
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerDelete(string $output): void
    {
        $crawler = new Crawler($output);
        $filter = $crawler->filterXPath(
            '//div[@class="data-container"]//form[@name="frmaccount" and @data-action-route="account/saveDelete"]|//div[@class="item-actions"]//button'
        )->extract(['id']);

        self::assertCount(2, $filter);
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerEdit(string $output): void
    {
        $crawler = new Crawler($output);
        $filter = $crawler->filterXPath(
            '//div[@class="data-container"]//form[@name="frmaccount" and @data-action-route="account/saveEdit"]|//div[@class="item-actions"]//button'
        )->extract(['id']);

        self::assertCount(3, $filter);
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerIndex(string $output): void
    {
        $crawler = new Crawler($output);
        $filter = $crawler->filterXPath(
            '//div[@id="searchbox"]/form[@name="frmSearch"]|//div[@id="res-content"]'
        )->extract(['id']);

        self::assertCount(2, $filter);
    }

    /**
     * @param string $output
     * @return void
     */
    private function outputCheckerCreate(string $output): void
    {
        $crawler = new Crawler($output);
        $filter = $crawler->filterXPath(
            '//div[@class="data-container"]//form[@name="frmaccount" and @data-action-route="account/saveCreate"]|//div[@class="item-actions"]//button'
        )->extract(['id']);

        self::assertCount(3, $filter);
    }

    /**
     * The copy button takes the password from the page, so the page has to hold it as it is. It
     * was wrapped every 50 bytes, which took out a space or split a letter at the edge.
     *
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerLongPassword')]
    #[InjectCrypt]
    public function aLongPasswordIsShownAsItIs(): void
    {
        $this->addDatabaseMapperResolver(
            AccountPassItemWithIdAndName::class,
            new QueryResult([
                AccountPassItemWithIdAndName::buildFromSimpleModel(
                    AccountDataGenerator::factory()->buildAccountDataView()->mutate(['login' => self::LONG_TEXT])
                ),
            ])
        );

        IntegrationTestCase::runApp(
            $this->buildContainer(
                IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account/viewPass/id/123'])
            )
        );
    }

    private function outputCheckerLongPassword(string $output): void
    {
        $html = json_decode($output)->data->html;

        self::assertSame(
            self::LONG_TEXT,
            (new Crawler($html))->filterXPath('//td[contains(@class, "dialog-user-text")]')->text(null, false)
        );
    }

    /**
     * A link straight to an account runs the same scripts as opening it from the list. Without
     * them the parent account, the files and the tags of the form are not loaded, and saving the
     * form unlinked the account from its parent.
     *
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerDirectLink')]
    public function aDirectLinkRunsTheAccountScripts(): void
    {
        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([AccountDataGenerator::factory()->buildAccountDataView()])
        );

        IntegrationTestCase::runApp(
            $this->buildContainer(
                IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account/view/id/123'])
            )
        );
    }

    private function outputCheckerDirectLink(string $output): void
    {
        self::assertSame(
            'account',
            (new Crawler($output))->filterXPath('//div[@id="content"]')->attr('data-page')
        );
    }

    /**
     * The day a password expires is chosen in the server's time zone and shown in it too. It was
     * shown in UTC, a day early east of it, and each save of the form moved it one day back.
     *
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerExpiryDay')]
    public function theExpiryDayIsTheOneChosen(): void
    {
        $timezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Madrid');

        try {
            $this->addDatabaseMapperResolver(
                AccountView::class,
                new QueryResult([
                    AccountDataGenerator::factory()->buildAccountDataView()->mutate(
                        ['passDateChange' => mktime(0, 0, 0, 7, 15, 2031)]
                    ),
                ])
            );

            IntegrationTestCase::runApp(
                $this->buildContainer(
                    IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account/view/id/123'])
                )
            );
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    private function outputCheckerExpiryDay(string $output): void
    {
        self::assertStringContainsString('2031-07-15', $output);
    }

    /**
     * The link opens this same page, so it names the route. It named the number of the action, which
     * the router reads as a controller that does not exist.
     *
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerDirectLinkRoute')]
    public function theDirectLinkNamesTheRouteOfTheAccount(): void
    {
        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([AccountDataGenerator::factory()->buildAccountDataView()])
        );

        $acl = self::createStub(AclInterface::class);
        $acl->method('checkUserAccess')->willReturn(true);
        $acl->method('getRouteFor')->willReturnCallback(static fn(int $actionId) => 'route-of-' . $actionId);

        IntegrationTestCase::runApp(
            $this->buildContainer(
                IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account/view/id/123']),
                [AclInterface::class => $acl]
            )
        );
    }

    private function outputCheckerDirectLinkRoute(string $output): void
    {
        $link = (new Crawler($output))->filterXPath('//a[@title="Direct Link"]')->attr('href') ?? '';

        self::assertStringContainsString('?r=route-of-' . AclActionsInterface::ACCOUNT_VIEW . '%2F', $link);
    }
}
