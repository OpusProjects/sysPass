<?php

namespace SP\Infrastructure\Adapter\In\Api\Controllers\Notification;

use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Api\Dtos\ApiResponse;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Notification\Models\Notification;

use function SP\__;
use function SP\__u;

final class EditController extends NotificationBase
{
    public function editAction(): ApiResponse
    {
        $this->setupApi(AclActionsInterface::NOTIFICATION_EDIT);

        // What the caller does not send keeps its stored value, as editing a user does. It used to
        // be written as empty, so changing a text sent it to everybody. Sent empty, it is cleared.
        $stored = $this->notificationService->getById((int)$this->apiService->getParamInt('id', true));

        $notification = $stored->mutate([
            'type'        => $this->apiService->getParamString('type', true),
            'component'   => $this->apiService->getParamString('component', true),
            'description' => $this->apiService->getParamString('description', true),
            'userId'      => $this->apiService->getParamInt('userId') ?? $stored->getUserId(),
            'sticky'      => $this->mayBroadcast()
                             && (bool)($this->apiService->getParamInt('sticky') ?? $stored->isSticky()),
            'onlyAdmin'   => $this->mayBroadcast()
                             && (bool)($this->apiService->getParamInt('onlyAdmin') ?? $stored->isOnlyAdmin()),
        ]);

        $this->notificationService->update($notification);

        $this->eventDispatcher->notify(new Event(
            'edit.notification',
            $this,
            EventMessage::build()
                ->addDescription(__u('Notification updated'))
                ->addDetail('ID', $notification->getId())
        ));

        return ApiResponse::makeSuccess($notification, __('Notification updated'), $notification->getId());
    }
}
