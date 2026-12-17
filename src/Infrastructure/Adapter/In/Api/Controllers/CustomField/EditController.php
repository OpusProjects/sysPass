<?php

namespace SP\Infrastructure\Adapter\In\Api\Controllers\CustomField;

use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Api\Dtos\ApiResponse;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\CustomField\Models\CustomFieldDefinition;

use function SP\__;
use function SP\__u;

final class EditController extends CustomFieldBase
{
    public function editAction(): ApiResponse
    {
        $this->setupApi(AclActionsInterface::CUSTOMFIELD_EDIT);

        // What the caller does not send keeps its stored value, as editing a user does. It used to
        // be written as empty, so changing a name erased the rest. Sent empty, it is cleared.
        $stored = $this->customFieldService->getById((int)$this->apiService->getParamInt('id', true));

        $fieldData = $stored->mutate([
            'name'        => $this->apiService->getParamString('name', true),
            'typeId'      => $this->apiService->getParamInt('typeId', true),
            'moduleId'    => $this->apiService->getParamInt('moduleId', true),
            'required'    => $this->apiService->getParamInt('required') ?? (int)$stored->getRequired(),
            'help'        => $this->apiService->getParamString('help') ?? $stored->getHelp(),
            'showInList'  => $this->apiService->getParamInt('showInList') ?? (int)$stored->getShowInList(),
            'isEncrypted' => $this->apiService->getParamInt('isEncrypted') ?? (int)$stored->getIsEncrypted(),
        ]);

        $this->customFieldService->update($fieldData);

        $this->eventDispatcher->notify(new Event(
            'edit.customField',
            $this,
            EventMessage::build()
                ->addDescription(__u('Custom field updated'))
                ->addDetail(__u('Name'), $fieldData->getName())
                ->addDetail('ID', $fieldData->getId())
        ));

        return ApiResponse::makeSuccess($fieldData, __('Custom field updated'), $fieldData->getId());
    }
}
