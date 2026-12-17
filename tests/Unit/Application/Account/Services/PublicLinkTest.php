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

use SP\Domain\Account\Adapters\AccountPassItemWithIdAndName;
use PHPUnit\Framework\Attributes\TestWith;
use Defuse\Crypto\Exception\CryptoException;
use Defuse\Crypto\Exception\EnvironmentIsBrokenException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\MockObject\MockObject;
use SP\Domain\Account\Models\PublicLink as PublicLinkModel;
use SP\Application\Account\Ports\AccountService;
use SP\Domain\Core\Acl\AccountPermissionException;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Account\Ports\PublicLinkRepository;
use SP\Application\Account\Services\PublicLink;
use SP\Domain\Common\Models\Simple;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Crypt\CryptInterface;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Http\Ports\RequestService;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Domain\Common\Dtos\QueryResult;
use SP\Tests\Support\Generators\PublicLinkDataGenerator;
use SP\Tests\Support\UnitaryTestCase;

/**
 * Class PublicLinkServiceTest
 *
 */
#[Group('unitary')]
#[AllowMockObjectsWithoutExpectations]
class PublicLinkTest extends UnitaryTestCase
{

    private PublicLinkRepository|MockObject $publicLinkRepository;
    private PublicLink                      $publicLink;
    private CryptInterface|MockObject       $crypt;
    private MockObject|AccountService       $accountService;
    private bool                            $mayViewPasswords  = true;
    /** @var int[] */
    private array                           $aclAskedFor       = [];

    /**
     * @throws QueryException
     * @throws ConstraintException
     * @throws ServiceException
     */
    public function testAddLinkView()
    {
        $publicLink = new PublicLinkModel(['hash' => self::$faker->sha1()]);

        $this->publicLinkRepository
            ->expects(self::once())
            ->method('addLinkView')
            ->with(
                new Callback(function (PublicLinkModel $publicLinkData) {
                    $useInfo = unserialize($publicLinkData->getUseInfo(), ['allowed_classes' => false]);

                    return is_array($useInfo) && count($useInfo) === 1;
                })
            );

        $this->publicLink->addLinkView($publicLink);
    }

    /**
     * @throws QueryException
     * @throws ConstraintException
     * @throws ServiceException
     */
    public function testAddLinkViewWithoutHash()
    {
        $publicLinkData = new PublicLinkModel();

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('Public link hash not set');

        $this->publicLink->addLinkView($publicLinkData);
    }

    /**
     * @throws QueryException
     * @throws ConstraintException
     * @throws ServiceException
     */
    public function testAddLinkViewWithUseInfo()
    {
        $properties = [
            'useInfo' => serialize(
                [
                    [
                        'who' => self::$faker->ipv4(),
                        'time' => time(),
                        'hash' => self::$faker->sha1(),
                        'agent' => self::$faker->userAgent(),
                        'https' => self::$faker->boolean(),
                    ],
                ]
            ),
            'hash' => self::$faker->sha1()
        ];
        $publicLink = new PublicLinkModel($properties);

        $this->publicLinkRepository
            ->expects(self::once())
            ->method('addLinkView')
            ->with(
                new Callback(function (PublicLinkModel $publicLinkData) {
                    $useInfo = unserialize($publicLinkData->getUseInfo(), ['allowed_classes' => false]);

                    return is_array($useInfo) && count($useInfo) === 2;
                })
            );

        $this->publicLink->addLinkView($publicLink);
    }

    /**
     * @throws SPException
     */
    public function testGetByHash()
    {
        $hash = self::$faker->sha1();
        $publicLink = PublicLinkDataGenerator::factory()->buildPublicLink();
        $result = new QueryResult([$publicLink]);

        $this->publicLinkRepository
            ->expects(self::once())
            ->method('getByHash')
            ->with($hash)
            ->willReturn($result);

        $actual = $this->publicLink->getByHash($hash);

        $this->assertEquals($publicLink, $actual);
    }

    /**
     * @throws SPException
     */
    public function testGetByHashNotFound()
    {
        $hash = self::$faker->sha1();

        $this->publicLinkRepository
            ->expects(self::once())
            ->method('getByHash')
            ->with($hash)
            ->willReturn(new QueryResult([]));

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('Link not found');

        $this->publicLink->getByHash($hash);
    }

    /**
     * @throws QueryException
     * @throws ConstraintException
     * @throws ServiceException
     */
    public function testDeleteByIdBatch()
    {
        $ids = array_map(fn() => self::$faker->randomNumber(), range(0, 9));

        $this->publicLinkRepository
            ->expects(self::once())
            ->method('deleteByIdBatch')
            ->with($ids)
            ->willReturn(10);

        $actual = $this->publicLink->deleteByIdBatch($ids);

        $this->assertEquals(count($ids), $actual);
    }

    /**
     * @throws QueryException
     * @throws ConstraintException
     * @throws ServiceException
     */
    public function testDeleteByIdBatchWithCountMismatch()
    {
        $ids = array_map(fn() => self::$faker->randomNumber(), range(0, 9));

        $this->publicLinkRepository
            ->expects(self::once())
            ->method('deleteByIdBatch')
            ->with($ids)
            ->willReturn(1);

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('Error while removing the links');

        $this->publicLink->deleteByIdBatch($ids);
    }

    public function testCreateLinkHash()
    {
        $this->assertNotEmpty(PublicLink::createLinkHash());
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function testUpdate()
    {
        $publicLinkList = PublicLinkDataGenerator::factory()->buildPublicLinkList();

        $this->storedLinkIs($publicLinkList);

        // The account did not change, so nothing is re-sealed: the vault is written as it was.
        $this->accountService->expects(self::never())->method('getDataForLink');

        $this->publicLinkRepository
            ->expects(self::once())
            ->method('update')
            ->with($publicLinkList)
            ->willReturn(true);

        $this->publicLink->update($publicLinkList);

        $this->assertSame([], $this->aclAskedFor);
    }

    /**
     * An update that matched no row has not saved anything, and saying otherwise reports an edit
     * of a link that has since been deleted as done. The connection sets FOUND_ROWS, so a save
     * that changes no field still matches its row and does not come through here.
     *
     * @throws SPException
     */
    public function testUpdateThrowsWhenTheLinkIsGone(): void
    {
        $publicLinkList = PublicLinkDataGenerator::factory()->buildPublicLinkList();

        $this->storedLinkIs($publicLinkList);

        $this->publicLinkRepository
            ->expects(self::once())
            ->method('update')
            ->with($publicLinkList)
            ->willReturn(false);

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('Link not found');

        $this->publicLink->update($publicLinkList);
    }

    /**
     * A link whose row is already gone is refused before anything is sealed or written.
     *
     * @throws SPException
     */
    public function testUpdateThrowsWhenTheLinkIsNotStored(): void
    {
        $publicLinkList = PublicLinkDataGenerator::factory()->buildPublicLinkList();

        $this->publicLinkRepository
            ->method('getById')
            ->willReturn(new QueryResult([]));
        $this->publicLinkRepository->expects(self::never())->method('update');

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('Link not found');

        $this->publicLink->update($publicLinkList);
    }

    /**
     * Pointing a link at another account seals that account's data in the vault, under the same
     * hash so the URL already handed out keeps working. Writing the new `itemId` beside the old
     * vault listed and counted the link as the new account while it served the old one's password.
     *
     * @throws SPException
     */
    public function testUpdateReSealsTheVaultWhenTheAccountChanges(): void
    {
        $stored = PublicLinkDataGenerator::factory()->buildPublicLink();
        $edited = $stored->mutate(['itemId' => $stored->getItemId() + 1]);

        $this->storedLinkIs($stored);

        $passData = ['pass' => self::$faker->password(), 'key' => self::$faker->sha1()];

        $this->accountService
            ->expects(self::once())
            ->method('getDataForLink')
            ->with($edited->getItemId())
            ->willReturn(new Simple($passData));

        $this->crypt
            ->expects(self::once())
            ->method('decrypt')
            ->willReturn(self::$faker->password());

        $this->publicLinkRepository
            ->expects(self::once())
            ->method('update')
            ->with(
                new Callback(static function (PublicLinkModel $actual) use ($stored, $edited) {
                    return $actual->getItemId() === $edited->getItemId()
                           && $actual->getHash() === $stored->getHash()
                           && !empty($actual->getData())
                           && $actual->getData() !== $stored->getData();
                })
            )
            ->willReturn(true);

        $this->publicLink->update($edited);

        $this->assertSame([AclActionsInterface::ACCOUNT_VIEW_PASS], $this->aclAskedFor);
    }

    /**
     * Re-sealing reads the new account's password, so it needs what creating a link needs.
     *
     * @throws SPException
     */
    public function testUpdateToAnotherAccountRequiresViewPassPermission(): void
    {
        $this->mayViewPasswords = false;

        $stored = PublicLinkDataGenerator::factory()->buildPublicLink();
        $edited = $stored->mutate(['itemId' => $stored->getItemId() + 1]);

        $this->storedLinkIs($stored);

        $this->accountService->expects(self::never())->method('getDataForLink');
        $this->publicLinkRepository->expects(self::never())->method('update');

        $this->expectException(AccountPermissionException::class);

        $this->publicLink->update($edited);
    }

    /**
     * Answers the repository's read of the link being updated with the given row.
     */
    private function storedLinkIs(PublicLinkModel $stored): void
    {
        $this->publicLinkRepository
            ->method('getById')
            ->with($stored->getId())
            ->willReturn(new QueryResult([new Simple($stored->toArray())]));
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testDelete()
    {
        $id = self::$faker->randomNumber();

        $this->publicLinkRepository
            ->expects(self::once())
            ->method('delete')
            ->with($id)
            ->willReturn(new QueryResult([], 1));

        $this->publicLink->delete($id);
    }

    /**
     * A delete that matched no row has removed nothing, and saying otherwise reports the removal
     * of a link somebody else already deleted as done. Thirteen of the fourteen services make this
     * check; this repository was also the only one of fifteen whose delete() answered `void`, so
     * there was nothing here to check against.
     *
     * @throws SPException
     */
    public function testDeleteThrowsWhenTheLinkIsGone(): void
    {
        $id = self::$faker->randomNumber();

        $this->publicLinkRepository
            ->expects(self::once())
            ->method('delete')
            ->with($id)
            ->willReturn(new QueryResult([], 0));

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('Link not found');

        $this->publicLink->delete($id);
    }

    public function testSearch()
    {
        $itemSearchData = new ItemSearchDto(self::$faker->colorName());

        $this->publicLinkRepository
            ->expects(self::once())
            ->method('search')
            ->with($itemSearchData);

        $this->publicLink->search($itemSearchData);
    }

    /**
     * @throws NoSuchItemException
     * @throws SPException
     */
    public function testGetHashForItem()
    {
        $itemId = self::$faker->randomNumber();
        $publicLinkData = PublicLinkDataGenerator::factory()->buildPublicLink();

        $this->publicLinkRepository
            ->expects(self::once())
            ->method('getHashForItem')
            ->with($itemId)
            ->willReturn(new QueryResult([new Simple($publicLinkData->toArray())]));

        $actual = $this->publicLink->getHashForItem($itemId);

        $this->assertEquals($publicLinkData->toArray(), $actual->toArray(includeOuter: true));
    }

    /**
     * @throws NoSuchItemException
     * @throws SPException
     */
    public function testGetHashForItemNotFound()
    {
        $itemId = self::$faker->randomNumber();

        $this->publicLinkRepository
            ->expects(self::once())
            ->method('getHashForItem')
            ->with($itemId)
            ->willReturn(new QueryResult([]));

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('Link not found');

        $this->publicLink->getHashForItem($itemId);
    }

    /**
     * @throws CryptoException
     * @throws EnvironmentIsBrokenException
     * @throws NoSuchItemException
     * @throws ConstraintException
     * @throws QueryException
     * @throws ServiceException
     * @throws SPException
     */
    public function testRefresh()
    {
        $id = self::$faker->randomNumber();
        $publicLinkData = PublicLinkDataGenerator::factory()->buildPublicLink();

        $this->publicLinkRepository
            ->expects(self::once())
            ->method('getById')
            ->with($id)
            ->willReturn(new QueryResult([new Simple($publicLinkData->toArray())]));

        $this->publicLinkRepository
            ->expects(self::once())
            ->method('refresh')
            ->with(
                new Callback(function (PublicLinkModel $actual) use ($publicLinkData) {
                    $filter = ['hash', 'dateExpire', 'maxCountViews', 'data'];

                    return $actual->toArray(null, $filter) === $publicLinkData->toArray(null, $filter)
                           && !empty($actual->getHash())
                           && !empty($actual->getDateExpire())
                           && !empty($actual->getMaxCountViews())
                           && !empty($actual->getData());
                })
            )
            ->willReturn(true);

        $passData = ['pass' => self::$faker->password(), 'key' => self::$faker->sha1()];

        $this->accountService
            ->expects(self::once())
            ->method('getDataForLink')
            ->with($publicLinkData->getItemId())
            ->willReturn(new Simple($passData));

        $this->crypt
            ->expects(self::once())
            ->method('decrypt')
            ->with(
                $passData['pass'],
                $passData['key'],
                $this->context->getTrasientKey(Context::MASTER_PASSWORD_KEY)
            )
            ->willReturn(self::$faker->password());

        $actual = $this->publicLink->refresh($id);

        $this->assertTrue($actual);
    }

    /**
     * @throws CryptoException
     * @throws EnvironmentIsBrokenException
     * @throws NoSuchItemException
     * @throws ConstraintException
     * @throws QueryException
     * @throws ServiceException
     * @throws SPException
     */
    public function testRefreshNotFound()
    {
        $id = self::$faker->randomNumber();

        $this->publicLinkRepository
            ->expects(self::once())
            ->method('getById')
            ->with($id)
            ->willReturn(new QueryResult([]));

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('Link not found');

        $this->publicLink->refresh($id);
    }

    /**
     * Refreshing mints a working link to the account's current password, as creating one does, so
     * a profile that may not view passwords cannot refresh one either — it could otherwise revive
     * an expired link somebody else had made and read the password through it.
     *
     * @throws SPException
     */
    public function testRefreshRequiresViewPassPermission()
    {
        $this->mayViewPasswords = false;

        $this->publicLinkRepository->expects(self::never())->method('getById');
        $this->publicLinkRepository->expects(self::never())->method('refresh');
        $this->accountService->expects(self::never())->method('getDataForLink');

        $this->expectException(AccountPermissionException::class);

        $this->publicLink->refresh(self::$faker->randomNumber());
    }

    /**
     * @return void
     * @throws EnvironmentIsBrokenException
     */
    public function testGetPublicLinkKey()
    {
        $hash = self::$faker->sha1();

        $actual = $this->publicLink->getPublicLinkKey($hash);

        $this->assertEquals($hash, $actual->getHash());
        $this->assertNotEmpty($actual->getKey());
    }

    /**
     * @return void
     * @throws EnvironmentIsBrokenException
     */
    public function testGetPublicLinkKeyWithoutHash()
    {
        $actual = $this->publicLink->getPublicLinkKey();

        $this->assertNotEmpty($actual->getHash());
        $this->assertNotEmpty($actual->getKey());
    }

    /**
     * @return void
     * @throws SPException
     * @throws NoSuchItemException
     */
    public function testGetById()
    {
        $itemId = self::$faker->randomNumber();
        $builPublicLinkList = PublicLinkDataGenerator::factory()->buildPublicLinkList();

        $this->publicLinkRepository
            ->expects(self::once())
            ->method('getById')
            ->with($itemId)
            ->willReturn(new QueryResult([new Simple($builPublicLinkList->toArray())]));

        $actual = $this->publicLink->getById($itemId);

        $this->assertEquals($builPublicLinkList->toArray(), $actual->toArray());
    }

    /**
     * @return void
     * @throws SPException
     * @throws NoSuchItemException
     */
    public function testGetByIdNotFound()
    {
        $itemId = self::$faker->randomNumber();

        $this->publicLinkRepository
            ->expects(self::once())
            ->method('getById')
            ->with($itemId)
            ->willReturn(new QueryResult([]));

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('Link not found');

        $this->publicLink->getById($itemId);
    }

    /**
     * @throws SPException
     */
    public function testGetAllBasic()
    {
        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('Not implemented');

        $this->publicLink->getAll();
    }

    public function testGetUseInfo()
    {
        $hash = self::$faker->sha1();
        $who = self::$faker->ipv4();
        $userAgent = self::$faker->userAgent();

        $request = $this->createMock(RequestService::class);

        $request->expects(self::once())
                ->method('getClientAddress')
                ->with(true)
                ->willReturn($who);

        $request->expects(self::once())
                ->method('getHeader')
                ->with('User-Agent')
                ->willReturn($userAgent);

        $request->expects(self::once())
                ->method('isHttps')
                ->willReturn(true);

        $actual = PublicLink::getUseInfo($hash, $request);

        $this->assertArrayHasKey('who', $actual);
        $this->assertArrayHasKey('time', $actual);
        $this->assertArrayHasKey('hash', $actual);
        $this->assertArrayHasKey('agent', $actual);
        $this->assertArrayHasKey('https', $actual);
        $this->assertEquals($who, $actual['who']);
        $this->assertEquals($hash, $actual['hash']);
        $this->assertEquals($userAgent, $actual['agent']);
        $this->assertTrue($actual['https']);
    }

    /**
     * @return void
     * @throws CryptoException
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function testCreate()
    {
        $publicLinkData = PublicLinkDataGenerator::factory()->buildPublicLink();
        $result = new QueryResult(null, 0, self::$faker->randomNumber());

        $this->publicLinkRepository
            ->expects(self::once())
            ->method('create')
            ->with(
                new Callback(function (PublicLinkModel $actual) use ($publicLinkData) {
                    $filter = ['hash', 'dateExpire', 'maxCountViews', 'data'];

                    return $actual->toArray(null, $filter) === $publicLinkData->toArray(null, $filter)
                           && !empty($actual->getHash())
                           && !empty($actual->getDateExpire())
                           && !empty($actual->getMaxCountViews())
                           && !empty($actual->getData());
                })
            )
            ->willReturn($result);

        $passData = ['pass' => self::$faker->password(), 'key' => self::$faker->sha1()];

        $this->accountService
            ->expects(self::once())
            ->method('getDataForLink')
            ->with($publicLinkData->getItemId())
            ->willReturn(new Simple($passData));

        $this->crypt
            ->expects(self::once())
            ->method('decrypt')
            ->with(
                $passData['pass'],
                $passData['key'],
                $this->context->getTrasientKey(Context::MASTER_PASSWORD_KEY)
            )
            ->willReturn(self::$faker->password());

        $actual = $this->publicLink->create($publicLinkData);

        $this->assertEquals($result->getLastId(), $actual);
        $this->assertSame([AclActionsInterface::ACCOUNT_VIEW_PASS], $this->aclAskedFor);
    }

    /**
     * A public link is the account's password, handed to whoever has the URL, so a user whose
     * profile may not view passwords cannot mint one — whatever `PUBLICLINK_CREATE` says.
     *
     * @throws CryptoException
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function testCreateIsRefusedToAUserWhoMayNotViewPasswords()
    {
        $this->mayViewPasswords = false;

        $this->publicLinkRepository->expects(self::never())->method('create');
        $this->accountService->expects(self::never())->method('getDataForLink');
        $this->crypt->expects(self::never())->method('decrypt');

        $this->expectException(AccountPermissionException::class);

        $this->publicLink->create(PublicLinkDataGenerator::factory()->buildPublicLink());
    }

    /**
     * A link created without an explicit owner must be assigned to the session user.
     * PublicLink::getUserId() casts a missing owner to 0 (never null), so the fallback
     * has to treat 0 as "unset" — a regression here persists links with userId = 0.
     */
    public function testCreateAssignsSessionUserWhenOwnerMissing()
    {
        $publicLinkData = PublicLinkDataGenerator::factory()
            ->buildPublicLink()
            ->mutate(['userId' => null]);
        $result = new QueryResult(null, 0, self::$faker->randomNumber());

        $sessionUserId = $this->context->getUserData()->id;

        $this->publicLinkRepository
            ->expects(self::once())
            ->method('create')
            ->with(
                new Callback(
                    static fn(PublicLinkModel $actual) => $actual->getUserId() === $sessionUserId
                )
            )
            ->willReturn($result);

        $this->accountService
            ->method('getDataForLink')
            ->willReturn(new Simple(['pass' => self::$faker->password(), 'key' => self::$faker->sha1()]));

        $this->crypt
            ->method('decrypt')
            ->willReturn(self::$faker->password());

        $actual = $this->publicLink->create($publicLinkData);

        $this->assertEquals($result->getLastId(), $actual);
    }

    public function testCalcDateExpire()
    {
        $expireDate = time() + $this->config->getConfigData()->getPublinksMaxTime();

        $this->assertEqualsWithDelta($expireDate, PublicLink::calcDateExpire($this->config), 2);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->publicLinkRepository = $this->createMock(PublicLinkRepository::class);
        $request = $this->createStub(RequestService::class);
        $request->method('getClientAddress')
                ->willReturn(self::$faker->ipv4());
        $request->method('getHeader')
                ->willReturn(self::$faker->userAgent());
        $request->method('isHttps')
                ->willReturn(self::$faker->boolean());

        $this->accountService = $this->createMock(AccountService::class);
        $this->crypt = $this->createMock(CryptInterface::class);

        // Read when called rather than when configured, so each test can say who is signed in.
        $acl = $this->createStub(AclInterface::class);
        $acl->method('checkUserAccess')
            ->willReturnCallback(function (int $actionId) {
                $this->aclAskedFor[] = $actionId;

                return $actionId === AclActionsInterface::ACCOUNT_VIEW_PASS && $this->mayViewPasswords;
            });

        $this->context->setTrasientKey(Context::MASTER_PASSWORD_KEY, self::$faker->password());
        $this->config->getConfigData()->setPublinksEnabled(true);

        $this->publicLink =
            new PublicLink(
                $this->application,
                $this->publicLinkRepository,
                $request,
                $this->accountService,
                $this->crypt,
                $acl
            );
    }

    /**
     * With public links off there is no making one, nor renewing one.
     *
     * @throws Exception
     */
    #[TestWith(['create'])]
    #[TestWith(['refresh'])]
    public function testNothingIsIssuedWhenPublicLinksAreOff(string $method)
    {
        $this->config->getConfigData()->setPublinksEnabled(false);
        $this->publicLinkRepository->expects(self::never())->method('create');
        $this->publicLinkRepository->expects(self::never())->method('refresh');

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('Public links disabled');

        $this->publicLink->$method($method === 'create' ? new PublicLinkModel(['itemId' => 1]) : 1);
    }

    /**
     * The link of a linked account gave the password that the account had before, and not the one
     * that it shows.
     */
    public function testTheLinkOfALinkedAccountHasThePasswordOfTheOther(): void
    {
        $this->accountService->method('getDataForLink')
                             ->willReturn(new Simple(['pass' => 'own', 'key' => 'own_key', 'parentId' => 5]));
        $this->accountService->expects(self::once())->method('getPasswordForId')->with(5)
                             ->willReturn(new AccountPassItemWithIdAndName(['pass' => 'parent', 'key' => 'parent_key']));
        $this->crypt->expects(self::once())->method('decrypt')->with('parent', 'parent_key')->willReturn('clear');
        $this->publicLinkRepository->method('create')->willReturn(new QueryResult(null, 0, 3));

        self::assertSame(3, $this->publicLink->create(PublicLinkDataGenerator::factory()->buildPublicLink()));
    }
}
