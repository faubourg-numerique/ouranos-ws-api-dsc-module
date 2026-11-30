<?php

namespace API\Modules\DSC\Controllers;

use API\Controllers\EntityController;
use API\Enums\MimeType;
use API\Managers\ServiceManager;
use API\Managers\WorkspaceManager;
use API\Models\ErrorInfo;
use API\Modules\DSC\Managers\ContractDetailCredentialManager;
use API\Modules\DSC\Managers\ContractDetailManager;
use API\Modules\DSC\Managers\ContractDetailPolicyGenerator;
use API\Modules\DSC\Managers\ContractManager;
use API\Modules\DSC\Models\ContractDetail;
use API\StaticClasses\Utils;
use Core\API;
use Core\Controller;
use Core\HttpResponseStatusCodes;
use DomainException;

class ContractDetailController extends Controller
{
    private ServiceManager $serviceManager;
    private WorkspaceManager $workspaceManager;
    private ContractDetailCredentialManager $contractDetailCredentialManager;
    private ContractDetailManager $contractDetailManager;
    private ContractManager $contractManager;
    private ContractDetailPolicyGenerator $policyGenerator;

    public function __construct()
    {
        global $systemEntityManager;
        $this->serviceManager = new ServiceManager($systemEntityManager);
        $this->workspaceManager = new WorkspaceManager($systemEntityManager);
        $this->contractDetailCredentialManager = new ContractDetailCredentialManager($systemEntityManager);
        $this->contractDetailManager = new ContractDetailManager($systemEntityManager);
        $this->contractManager = new ContractManager($systemEntityManager);
        $this->policyGenerator = new ContractDetailPolicyGenerator($systemEntityManager);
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
        $workspace = $this->workspaceManager->readOne($workspaceId);

        $data = API::request()->getDecodedJsonBody();

        //Validation::validateContractDetail($data);

        $contractDetail = new ContractDetail($data);
        $contractDetail->id = Utils::generateUniqueNgsiLdUrn(ContractDetail::TYPE);

        //if ($contractDetail->hasWorkspace !== $workspace->id) {
        //    throw new ContractDetailControllerException\BadWorkspaceException();
        //}

        $this->contractDetailManager->create($contractDetail);

        API::response()->setStatusCode(HttpResponseStatusCodes::HTTP_CREATED);
        API::response()->setHeader("Content-Type", MimeType::Json->value);
        API::response()->setJsonBody($contractDetail, JSON_UNESCAPED_SLASHES);
        API::response()->send();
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
        $workspace = $this->workspaceManager->readOne($workspaceId);

        $contractDetail = $this->contractDetailManager->readOne($id);

        $contract = $this->contractManager->readOne($contractDetail->hasContract);

        //if ($contractDetail->hasWorkspace !== $workspace->id) {
        //    throw new ContractDetailControllerException\BadWorkspaceException();
        //}

        $data = API::request()->getDecodedJsonBody();

        // Validation::validateContractDetail($data);

        $contractDetail->update($data);

        $this->contractDetailManager->update($contractDetail);

        $this->contractManager->update($contract);

        API::response()->setStatusCode(HttpResponseStatusCodes::HTTP_OK);
        API::response()->setHeader("Content-Type", MimeType::Json->value);
        API::response()->setJsonBody($contractDetail, JSON_UNESCAPED_SLASHES);
        API::response()->send();
    }

    public function destroy(string $workspaceId, string $id): void
    {
        $workspace = $this->workspaceManager->readOne($workspaceId);

        $contractDetail = $this->contractDetailManager->readOne($id);

        //if ($contractDetail->hasWorkspace !== $workspace->id) {
        //    throw new ContractDetailControllerException\BadWorkspaceException();
        //}

        if ($this->contractDetailCredentialManager->hasForContractDetail($contractDetail->id)) {
            $errorInfo = new ErrorInfo();
            $errorInfo->title = "At least one credential depends on this contract detail";

            API::response()->setStatusCode(HttpResponseStatusCodes::HTTP_BAD_REQUEST);
            API::response()->setHeader("Content-Type", MimeType::Json->value);
            API::response()->setJsonBody($errorInfo, JSON_UNESCAPED_SLASHES);
            API::response()->send();
        }

        $this->contractDetailManager->delete($contractDetail);

        API::response()->setStatusCode(HttpResponseStatusCodes::HTTP_NO_CONTENT);
        API::response()->send();
    }

    public function synchronize(string $workspaceId, string $id): void
    {
        $data = API::request()->getDecodedJsonBody();
        $credentialType = $data["credentialType"] ?? null;
        $serviceType = $data["serviceType"] ?? null;
        if (!in_array($credentialType, ["Rego", "ODRL"], true) || !in_array($serviceType, ["WoT", "NGSI-LD"], true)) {
            $this->policyError(HttpResponseStatusCodes::HTTP_BAD_REQUEST, "Choose Rego or ODRL and WoT or NGSI-LD");
        }

        $workspace = $this->workspaceManager->readOne($workspaceId);
        if (!$this->contractDetailManager->belongsToWorkspace($id, $workspace->id)) {
            $this->policyError(HttpResponseStatusCodes::HTTP_NOT_FOUND, "Contract detail not found in this workspace");
        }

        $contractDetail = $this->contractDetailManager->readOne($id);
        $contract = $this->contractManager->readOne($contractDetail->hasContract);
        if ($contract->hasWorkspace !== $workspace->id) {
            $this->policyError(HttpResponseStatusCodes::HTTP_BAD_REQUEST, "The contract does not belong to this workspace");
        }

        try {
            if ($credentialType === "Rego") {
                $clientId = $serviceType === "WoT" ? "ouranos-ws-wot" : $this->serviceManager->readOne($workspace->hasService)->clientId;
                $policy = $this->policyGenerator->generateRego($contract, $contractDetail, $clientId);
            } else {
                $entityManager = $serviceType === "WoT" ? (new EntityController())->buildEntityManager($workspace) : null;
                $policy = $this->policyGenerator->generateOdrl($contract, $contractDetail, $serviceType, $entityManager);
            }
        } catch (DomainException $exception) {
            $this->policyError(HttpResponseStatusCodes::HTTP_BAD_REQUEST, $exception->getMessage());
        }
        $credential = $this->contractDetailCredentialManager->storePolicy($contractDetail->id, $credentialType, $serviceType, $policy);

        API::response()->setStatusCode(HttpResponseStatusCodes::HTTP_OK);
        API::response()->setHeader("Content-Type", MimeType::Json->value);
        API::response()->setJsonBody($credential, JSON_UNESCAPED_SLASHES);
        API::response()->send();
    }

    private function policyError(int $statusCode, string $title): never
    {
        $errorInfo = new ErrorInfo();
        $errorInfo->title = $title;

        API::response()->setStatusCode($statusCode);
        API::response()->setHeader("Content-Type", MimeType::Json->value);
        API::response()->setJsonBody($errorInfo, JSON_UNESCAPED_SLASHES);
        API::response()->send();
    }
}
