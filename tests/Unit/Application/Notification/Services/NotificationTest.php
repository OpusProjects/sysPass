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

namespace SP\Tests\Unit\Application\Notification\Services;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\MockObject;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Notification\Models\Notification as NotificationModel;
use SP\Domain\Notification\Ports\NotificationRepository;
use SP\Application\Notification\Services\Notification;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Domain\Common\Dtos\QueryResult;
use SP\Tests\Support\Generators\NotificationDataGenerator;
use SP\Tests\Support\Generators\UserDataGenerator;
use SP\Tests\Support\UnitaryTestCase;

/**
 * Class NotificationTest
 */
#[Group('unitary')]
class NotificationTest extends UnitaryTestCase
{

    private NotificationRepository|MockObject $notificationRepository;
    private Notification                      $notification;

    public function testSearchForUserId()
    {
        $itemSearchData = new ItemSearchDto();

        $this->notificationRepository
            ->expects($this->once())
            ->method('searchForUserId')
            ->with($itemSearchData, 100);

        $this->notification->searchForUserId($itemSearchData, 100);
    }

    /**
     * @throws Exception
     */
    public function testGetAll()
    {
        $queryResult = $this->createMock(QueryResult::class);
        $queryResult->expects($this->once())
                    ->method('getDataAsArray')
                    ->with(NotificationModel::class)
                    ->willReturn([1]);

        $this->notificationRepository
            ->expects($this->once())
            ->method('getAll')
            ->willReturn($queryResult);

        $out = $this->notification->getAll();

        $this->assertEquals([1], $out);
    }

    /**
     * @throws SPException
     */
    public function testSearchWithAdmin()
    {
        $userDto = UserDto::fromModel(
            UserDataGenerator::factory()
                             ->buildUserData()
                             ->mutate(
                                 [
                                     'isAdminApp' => true,
                                 ]
                             )
        );

        $this->context->setUserData($userDto);

        $itemSearchData = new ItemSearchDto();

        $this->notificationRepository
            ->expects($this->once())
            ->method('searchForAdmin')
            ->with($itemSearchData, $userDto->id);

        $this->notification->search($itemSearchData);
    }

    public function testSearchWithNoAdmin()
    {
        $userDto = $this->context->getUserData();

        $itemSearchData = new ItemSearchDto();

        $this->notificationRepository
            ->expects($this->once())
            ->method('searchForUserId')
            ->with($itemSearchData, $userDto->id);

        $this->notification->search($itemSearchData);
    }

    /**
     * @throws ConstraintException
     * @throws NoSuchItemException
     * @throws QueryException
     * @throws Exception
     */
    public function testSetCheckedById()
    {
        $userId = $this->context->getUserData()->id;
        $ownedNotification = new NotificationModel(['userId' => $userId]);

        $getByIdResult = $this->createMock(QueryResult::class);
        $getByIdResult->expects($this->once())->method('getNumRows')->willReturn(1);
        $getByIdResult->expects($this->once())->method('getData')->with(NotificationModel::class)->willReturn($ownedNotification);

        $this->notificationRepository
            ->expects($this->once())
            ->method('getById')
            ->with(100)
            ->willReturn($getByIdResult);

        $this->notificationRepository
            ->expects($this->once())
            ->method('setCheckedById')
            ->with(100)
            ->willReturn(1);

        $this->notification->setCheckedById(100);
    }

    /**
     * @throws ConstraintException
     * @throws NoSuchItemException
     * @throws QueryException
     * @throws Exception
     */
    public function testSetCheckedByIdWithException()
    {
        $userId = $this->context->getUserData()->id;
        $ownedNotification = new NotificationModel(['userId' => $userId]);

        $getByIdResult = $this->createMock(QueryResult::class);
        $getByIdResult->expects($this->once())->method('getNumRows')->willReturn(1);
        $getByIdResult->expects($this->once())->method('getData')->with(NotificationModel::class)->willReturn($ownedNotification);

        $this->notificationRepository
            ->expects($this->once())
            ->method('getById')
            ->with(100)
            ->willReturn($getByIdResult);

        $this->notificationRepository
            ->expects($this->once())
            ->method('setCheckedById')
            ->with(100)
            ->willReturn(0);

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('Notification not found');

        $this->notification->setCheckedById(100);
    }

    /**
     * Non-admin user calling setCheckedById for a notification they do not own
     * must receive NoSuchItemException (not a permission error, to prevent id enumeration).
     *
     * @throws Exception
     */
    public function testSetCheckedByIdDeniedForNonOwner()
    {
        // Default context user is non-admin. Use a notification owned by a different user.
        $userId = $this->context->getUserData()->id;
        $otherUserId = ($userId ?? 0) + 1;
        $foreignNotification = new NotificationModel(['userId' => $otherUserId]);

        $getByIdResult = $this->createMock(QueryResult::class);
        $getByIdResult->expects($this->once())->method('getNumRows')->willReturn(1);
        $getByIdResult->expects($this->once())->method('getData')->with(NotificationModel::class)->willReturn($foreignNotification);

        $this->notificationRepository
            ->expects($this->once())
            ->method('getById')
            ->with(100)
            ->willReturn($getByIdResult);

        $this->notificationRepository
            ->expects($this->never())
            ->method('setCheckedById');

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('Notification not found');

        $this->notification->setCheckedById(100);
    }

    /**
     * Deleting somebody else's notification is refused, the way marking one read already was.
     *
     * `NOTIFICATION_DELETE` is not an administrator's permission, and `delete()` went straight to
     * the repository, where the only condition is `sticky = 0` — so any signed-in user could
     * remove any other user's notification by its id. The REST door happened to be safe because it
     * reads the row first to build its event message; the web's called through.
     *
     * @throws Exception
     */
    public function testDeleteDeniedForNonOwner()
    {
        // Default context user is non-admin. Use a notification owned by a different user.
        $userId = $this->context->getUserData()->id;
        $foreignNotification = new NotificationModel(['userId' => ($userId ?? 0) + 1]);

        $getByIdResult = $this->createMock(QueryResult::class);
        $getByIdResult->expects($this->once())->method('getNumRows')->willReturn(1);
        $getByIdResult->expects($this->once())
                      ->method('getData')
                      ->with(NotificationModel::class)
                      ->willReturn($foreignNotification);

        $this->notificationRepository
            ->expects($this->once())
            ->method('getById')
            ->with(100)
            ->willReturn($getByIdResult);

        $this->notificationRepository->expects($this->never())->method('delete');

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('Notification not found');

        $this->notification->delete(100);
    }

    /**
     * And a selection is the same door: one id in it that belongs to somebody else refuses the
     * whole thing, before anything has been removed.
     *
     * @throws Exception
     */
    public function testDeleteByIdBatchDeniedWhenOneIdBelongsToSomebodyElse()
    {
        $userId = $this->context->getUserData()->id;
        $mine = new NotificationModel(['userId' => $userId]);
        $theirs = new NotificationModel(['userId' => ($userId ?? 0) + 1]);

        $this->notificationRepository
            ->method('getById')
            ->willReturnCallback(
                function (int $id) use ($mine, $theirs) {
                    $result = $this->createStub(QueryResult::class);
                    $result->method('getNumRows')->willReturn(1);
                    $result->method('getData')->willReturn($id === 100 ? $mine : $theirs);

                    return $result;
                }
            );

        $this->notificationRepository->expects($this->never())->method('deleteByIdBatch');

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('Notification not found');

        $this->notification->deleteByIdBatch([100, 101]);
    }


    /**
     * @throws Exception
     * @throws SPException
     */
    public function testGetAllActiveForCurrentUserWithAdmin()
    {
        $userDto = UserDto::fromModel(
            UserDataGenerator::factory()
                             ->buildUserData()
                             ->mutate(
                                 [
                                     'isAdminApp' => true,
                                 ]
                             )
        );
        $this->context->setUserData($userDto);

        $queryResult = $this->createMock(QueryResult::class);
        $queryResult->expects($this->once())
                    ->method('getDataAsArray')
                    ->with(NotificationModel::class)
                    ->willReturn([1]);

        $this->notificationRepository
            ->expects($this->once())
            ->method('getAllActiveForAdmin')
            ->with($userDto->id)
            ->willReturn($queryResult);

        $out = $this->notification->getAllActiveForCurrentUser();

        $this->assertEquals([1], $out);
    }

    /**
     * @throws Exception
     */
    public function testGetAllActiveForCurrentUserWithNoAdmin()
    {
        $userDto = $this->context->getUserData();

        $queryResult = $this->createMock(QueryResult::class);
        $queryResult->expects($this->once())
                    ->method('getDataAsArray')
                    ->with(NotificationModel::class)
                    ->willReturn([1]);

        $this->notificationRepository
            ->expects($this->once())
            ->method('getAllActiveForUserId')
            ->with($userDto->id)
            ->willReturn($queryResult);

        $out = $this->notification->getAllActiveForCurrentUser();

        $this->assertEquals([1], $out);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testCreate()
    {
        $notification = NotificationDataGenerator::factory()->buildNotification();

        $this->notificationRepository
            ->expects($this->once())
            ->method('create')
            ->with($notification)
            ->willReturn(new QueryResult(null, 0, 100));

        $out = $this->notification->create($notification);

        $this->assertEquals(100, $out);
    }

    /**
     * @throws Exception
     */
    public function testGetAllForUserId()
    {
        $queryResult = $this->createMock(QueryResult::class);
        $queryResult->expects($this->once())
                    ->method('getDataAsArray')
                    ->with(NotificationModel::class)
                    ->willReturn([1]);

        $this->notificationRepository
            ->expects($this->once())
            ->method('getAllForUserId')
            ->with(100)
            ->willReturn($queryResult);

        $out = $this->notification->getAllForUserId(100);

        $this->assertEquals([1], $out);
    }

    /**
     * @throws Exception
     */
    public function testGetByIdBatch()
    {
        $queryResult = $this->createMock(QueryResult::class);
        $queryResult->expects($this->once())
                    ->method('getDataAsArray')
                    ->with(NotificationModel::class)
                    ->willReturn([1]);

        $this->notificationRepository
            ->expects($this->once())
            ->method('getByIdBatch')
            ->with([100, 200, 300])
            ->willReturn($queryResult);

        $out = $this->notification->getByIdBatch([100, 200, 300]);

        $this->assertEquals([1], $out);
    }

    /**
     * @throws ConstraintException
     * @throws NoSuchItemException
     * @throws QueryException
     */
    /**
     * The ownership read `delete()` and `deleteByIdBatch()` now make before removing anything.
     * Answers a notification belonging to the context user, so these tests stay about what they
     * were about.
     *
     * @throws Exception
     */
    private function givenTheNotificationsAreMine(): void
    {
        $mine = new NotificationModel(['userId' => $this->context->getUserData()->id]);

        $this->notificationRepository
            ->method('getById')
            ->willReturnCallback(
                function () use ($mine) {
                    $result = $this->createStub(QueryResult::class);
                    $result->method('getNumRows')->willReturn(1);
                    $result->method('getData')->willReturn($mine);

                    return $result;
                }
            );
    }


    public function testDelete()
    {
        $this->givenTheNotificationsAreMine();

        $this->notificationRepository
            ->expects($this->once())
            ->method('delete')
            ->with(100)
            ->willReturn(new QueryResult(null, 1));

        $this->notification->delete(100);
    }

    /**
     * @throws ConstraintException
     * @throws NoSuchItemException
     * @throws QueryException
     */
    public function testDeleteWithException()
    {
        $this->givenTheNotificationsAreMine();

        $this->notificationRepository
            ->expects($this->once())
            ->method('delete')
            ->with(100)
            ->willReturn(new QueryResult(null, 0));

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('Notification not found');


        $this->notification->delete(100);
    }

    /**
     * @throws Exception
     */
    public function testGetForUserIdByDate()
    {
        $queryResult = $this->createMock(QueryResult::class);
        $queryResult->expects($this->once())
                    ->method('getDataAsArray')
                    ->with(NotificationModel::class)
                    ->willReturn([1]);

        $this->notificationRepository
            ->expects($this->once())
            ->method('getForUserIdByDate')
            ->with('test', 100)
            ->willReturn($queryResult);

        $out = $this->notification->getForUserIdByDate('test', 100);

        $this->assertEquals([1], $out);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testUpdate()
    {
        $notification = NotificationDataGenerator::factory()
                                                 ->buildNotification()
                                                 ->mutate(['userId' => $this->context->getUserData()->id]);

        // Reading it back is how ownership is established, so the update path has to go through
        // the repository's getById() first.
        $this->notificationRepository
            ->expects($this->once())
            ->method('getById')
            ->with($notification->getId())
            ->willReturn(new QueryResult([$notification], 1));

        $this->notificationRepository
            ->expects($this->once())
            ->method('update')
            ->with($notification)
            ->willReturn(100);

        $out = $this->notification->update($notification);

        $this->assertEquals(100, $out);
    }

    /**
     * An id that belongs to somebody else is refused, and refused as "not found" rather than as a
     * denial, so an id cannot be probed for existence. Without this the update is by id alone and
     * anybody who may edit their own notifications may rewrite everybody's.
     *
     * @throws Exception
     */
    public function testUpdateRefusesANotificationBelongingToSomebodyElse()
    {
        $notification = NotificationDataGenerator::factory()
                                                 ->buildNotification()
                                                 ->mutate(['userId' => $this->context->getUserData()->id + 1]);

        $this->notificationRepository
            ->expects($this->once())
            ->method('getById')
            ->willReturn(new QueryResult([$notification], 1));

        $this->notificationRepository
            ->expects($this->never())
            ->method('update');

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('Notification not found');

        $this->notification->update($notification);
    }

    /**
     * @throws NoSuchItemException
     * @throws Exception
     */
    public function testGetById()
    {
        $queryResult = $this->createMock(QueryResult::class);
        $queryResult->expects($this->once())
                    ->method('getNumRows')
                    ->willReturn(1);

        // Notification must be owned by the context user for the ownership check to pass.
        $notification = new NotificationModel(['userId' => $this->context->getUserData()->id]);

        $queryResult->expects($this->once())
                    ->method('getData')
                    ->with(NotificationModel::class)
                    ->willReturn($notification);

        $this->notificationRepository
            ->expects($this->once())
            ->method('getById')
            ->with(100)
            ->willReturn($queryResult);

        $out = $this->notification->getById(100);

        $this->assertEquals($notification, $out);
    }

    /**
     * Non-admin user calling getById for a notification they do not own must receive
     * NoSuchItemException — same message as "not found" to prevent id enumeration.
     *
     * @throws Exception
     */
    public function testGetByIdDeniedForNonOwner()
    {
        $userId = $this->context->getUserData()->id;
        $otherUserId = ($userId ?? 0) + 1;
        $foreignNotification = new NotificationModel(['userId' => $otherUserId]);

        $queryResult = $this->createMock(QueryResult::class);
        $queryResult->expects($this->once())->method('getNumRows')->willReturn(1);
        $queryResult->expects($this->once())->method('getData')->with(NotificationModel::class)->willReturn($foreignNotification);

        $this->notificationRepository
            ->expects($this->once())
            ->method('getById')
            ->with(100)
            ->willReturn($queryResult);

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('Notification not found');

        $this->notification->getById(100);
    }

    /**
     * @throws NoSuchItemException
     * @throws Exception
     */
    public function testGetByIdWithException()
    {
        $queryResult = $this->createMock(QueryResult::class);
        $queryResult->expects($this->once())
                    ->method('getNumRows')
                    ->willReturn(0);

        $queryResult->expects($this->never())
                    ->method('getData');

        $this->notificationRepository
            ->expects($this->once())
            ->method('getById')
            ->with(100)
            ->willReturn($queryResult);

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('Notification not found');

        $this->notification->getById(100);
    }

    /**
     * @throws ConstraintException
     * @throws NoSuchItemException
     * @throws QueryException
     */
    public function testDeleteAdmin()
    {
        $this->notificationRepository
            ->expects($this->once())
            ->method('deleteAdmin')
            ->with(100)
            ->willReturn(new QueryResult(null, 1));

        $this->notification->deleteAdmin(100);
    }

    /**
     * @throws ConstraintException
     * @throws NoSuchItemException
     * @throws QueryException
     */
    public function testDeleteAdminWithException()
    {
        $this->notificationRepository
            ->expects($this->once())
            ->method('deleteAdmin')
            ->with(100)
            ->willReturn(new QueryResult(null, 0));

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('Notification not found');

        $this->notification->deleteAdmin(100);
    }

    /**
     * @throws ConstraintException
     * @throws ServiceException
     * @throws QueryException
     */
    public function testDeleteByIdBatch()
    {
        $this->givenTheNotificationsAreMine();

        $this->notificationRepository
            ->expects($this->once())
            ->method('deleteByIdBatch')
            ->with([100, 200, 300])
            ->willReturn(new QueryResult(null, 3));

        $this->notification->deleteByIdBatch([100, 200, 300]);
    }

    /**
     * @throws ConstraintException
     * @throws ServiceException
     * @throws QueryException
     */
    public function testDeleteByIdBatchWithException()
    {
        $this->givenTheNotificationsAreMine();

        $this->notificationRepository
            ->expects($this->once())
            ->method('deleteByIdBatch')
            ->with([100, 200, 300])
            ->willReturn(new QueryResult(null, 1));

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('Error while deleting the notifications');

        $this->notification->deleteByIdBatch([100, 200, 300]);
    }

    /**
     * @throws ConstraintException
     * @throws ServiceException
     * @throws QueryException
     */
    public function testDeleteAdminBatch()
    {
        $this->notificationRepository
            ->expects($this->once())
            ->method('deleteAdminBatch')
            ->with([100, 200, 300])
            ->willReturn(new QueryResult(null, 3));

        $this->notification->deleteAdminBatch([100, 200, 300]);
    }

    /**
     * @throws ConstraintException
     * @throws ServiceException
     * @throws QueryException
     */
    public function testDeleteAdminBatchWithException()
    {
        $this->notificationRepository
            ->expects($this->once())
            ->method('deleteAdminBatch')
            ->with([100, 200, 300])
            ->willReturn(new QueryResult(null, 1));

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('Error while deleting the notifications');

        $this->notification->deleteAdminBatch([100, 200, 300]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->notificationRepository = $this->createMock(NotificationRepository::class);

        $this->notification = new Notification($this->application, $this->notificationRepository);
    }

    /**
     * A notification for everybody is in every user's list, so anybody can open it, and only an
     * administrator can change or remove it.
     *
     * @throws Exception
     */
    public function testANotificationForEverybodyCanBeReadAndNotDeleted()
    {
        $this->context->setUserData(
            new UserDto(id: 5, login: 'ana', userGroupId: 1, isAdminApp: false, isAdminAcc: false)
        );
        $notification = new NotificationModel(['id' => 100, 'userId' => null, 'onlyAdmin' => false]);

        $this->notificationRepository->method('getById')->willReturn(new QueryResult([$notification]));
        $this->notificationRepository->expects($this->never())->method('delete');

        $this->assertSame($notification, $this->notification->getById(100));

        $this->expectException(NoSuchItemException::class);

        $this->notification->delete(100);
    }

    /**
     * @throws Exception
     */
    public function testANotificationForAdministratorsIsNotReadByAUser()
    {
        $this->context->setUserData(
            new UserDto(id: 5, login: 'ana', userGroupId: 1, isAdminApp: false, isAdminAcc: false)
        );

        $this->notificationRepository
            ->method('getById')
            ->willReturn(new QueryResult([new NotificationModel(['id' => 100, 'onlyAdmin' => true])]));

        $this->expectException(NoSuchItemException::class);

        $this->notification->getById(100);
    }
}
