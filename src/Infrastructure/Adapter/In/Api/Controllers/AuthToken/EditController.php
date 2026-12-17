<?php

namespace SP\Infrastructure\Adapter\In\Api\Controllers\AuthToken;

use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Api\Dtos\ApiResponse;
use SP\Domain\Auth\Models\AuthToken;
use SP\Domain\Core\Acl\AclActionsInterface;

use function SP\__;
use function SP\__u;

final class EditController extends AuthTokenBase
{
    public function editAction(): ApiResponse
    {
        $this->setupApi(AclActionsInterface::AUTHTOKEN_EDIT);

        $actionId = $this->apiService->getParamInt('actionId', true);
        $password = $this->apiService->getParamRaw('password');

        $this->prepareSecureToken($actionId, $password);

        $tokenData = new AuthToken([
            'id'       => $this->apiService->getParamInt('id', true),
            'userId'   => $this->apiService->getParamInt('userId', true),
            'actionId' => $actionId,
            'hash'     => $password,
        ]);

        $this->authTokenService->update($tokenData);

        // As it was stored: what was sent has the password of the token as it was typed.
        $tokenData = $this->authTokenService->getById((int)$tokenData->getId());

        $this->eventDispatcher->notify(new Event(
            'edit.authToken',
            $this,
            EventMessage::build()
                ->addDescription(__u('Authorization updated'))
                ->addDetail('ID', $tokenData->getId())
        ));

        return ApiResponse::makeSuccess(self::withoutSecrets($tokenData), __('Authorization updated'), $tokenData->getId());
    }
}
