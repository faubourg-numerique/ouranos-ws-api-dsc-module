<?php

namespace API\Modules\DSC\Controllers;

use API\Enums\MimeType;
use API\Managers\WorkspaceManager;
use API\Modules\DSC\Managers\ContractDetailManager;
use API\Modules\DSC\Managers\ContractPolicyManager;
use API\Modules\DSC\Models\ContractDetail;
use API\Modules\DataServices\Controllers\PolicyController;
use API\Modules\DataServices\Models\PolicyOperation;
use API\StaticClasses\Utils;
use Core\API;
use Core\HttpResponseStatusCodes;

class ContractDetailController extends PolicyController
{
    private WorkspaceManager $workspaceManager;
    private ContractDetailManager $contractDetailManager;

    public function __construct()
    {
        global $systemEntityManager;
        $this->workspaceManager = new WorkspaceManager($systemEntityManager);
        $this->contractDetailManager = new ContractDetailManager($systemEntityManager);
    }

    public function index(string $workspaceId): void
    {
        $workspace = $this->workspaceManager->readOne($workspaceId);

        $query = "hasWorkspace==\"{$workspace->id}\"";
        $contractDetails = $this->contractDetailManager->readMultiple($query);

        API::response()->setStatusCode(HttpResponseStatusCodes::HTTP_OK);
        API::response()->setHeader("Content-Type", MimeType::Json->value);
        API::response()->setJsonBody($contractDetails, JSON_UNESCAPED_SLASHES);
        API::response()->send();
    }

    public function store(string $workspaceId): void
    {
        $this->change($workspaceId, "create", Utils::generateUniqueNgsiLdUrn(ContractDetail::TYPE));
    }

    public function show(string $workspaceId, string $id): void
    {
        $workspace = $this->workspaceManager->readOne($workspaceId);

        $contractDetail = $this->contractDetailManager->readOne($id);

        //if ($contractDetail->hasWorkspace !== $workspace->id) {
        //    throw new ContractDetailControllerException\BadWorkspaceException();
        //}

        API::response()->setStatusCode(HttpResponseStatusCodes::HTTP_OK);
        API::response()->setHeader("Content-Type", MimeType::Json->value);
        API::response()->setJsonBody($contractDetail, JSON_UNESCAPED_SLASHES);
        API::response()->send();
    }

    public function update(string $workspaceId, string $id): void
    {
        $this->change($workspaceId, "update", $id);
    }

    public function destroy(string $workspaceId, string $id): void
    {
        $this->change($workspaceId, "delete", $id);
    }

    private function change(string $workspaceId, string $action, string $id): void
    {
        global $systemEntityManager;
        $operation = new PolicyOperation($workspaceId, $action, ContractDetail::TYPE, $id);
        $manager = new ContractPolicyManager($systemEntityManager, $operation);
        $data = $action === "delete" ? null : API::request()->getDecodedJsonBody();
        $this->runPolicyOperation($operation, fn ($workspace, $policies) => $manager->change($workspace, $policies, $data));
    }
}
