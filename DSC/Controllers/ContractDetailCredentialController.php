<?php

namespace API\Modules\DSC\Controllers;

use API\Enums\MimeType;
use API\Managers\WorkspaceManager;
use API\Models\ErrorInfo;
use API\Modules\DSC\Managers\ContractDetailCredentialManager;
use API\Modules\DSC\Managers\ContractDetailManager;
use API\Modules\DSC\Models\ContractDetail;
use API\Modules\DSC\Models\ContractDetailCredential;
use API\StaticClasses\Utils;
use Core\API;
use Core\Controller;
use Core\HttpResponseStatusCodes;
use stdClass;

class ContractDetailCredentialController extends Controller
{
    private WorkspaceManager $workspaceManager;
    private ContractDetailManager $contractDetailManager;
    private ContractDetailCredentialManager $credentialManager;

    public function __construct()
    {
        global $systemEntityManager;
        $this->workspaceManager = new WorkspaceManager($systemEntityManager);
        $this->contractDetailManager = new ContractDetailManager($systemEntityManager);
        $this->credentialManager = new ContractDetailCredentialManager($systemEntityManager);
    }

    public function index(string $workspaceId): void
    {
        $workspace = $this->workspaceManager->readOne($workspaceId);
        $contractDetailId = API::request()->getUrlQueryParameter("hasContractDetail");
        if ($contractDetailId !== null) {
            if (!is_string($contractDetailId) || !$this->contractDetailManager->belongsToWorkspace($contractDetailId, $workspace->id)) {
                $this->error(HttpResponseStatusCodes::HTTP_NOT_FOUND, "Contract detail not found in this workspace");
            }
            $this->respond(HttpResponseStatusCodes::HTTP_OK, $this->credentialManager->readForContractDetail($contractDetailId));
        }

        $query = "hasWorkspace==" . json_encode($workspace->id, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $contractDetails = $this->contractDetailManager->readMultiple($query, true);

        $credentials = [];
        foreach (array_chunk(array_keys($contractDetails), 25) as $contractDetailIds) {
            $conditions = [];
            foreach ($contractDetailIds as $contractDetailId) {
                $conditions[] = "hasContractDetail==" . json_encode($contractDetailId, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            }
            foreach ($this->credentialManager->readMultiple(implode("|", $conditions)) as $credential) {
                if (isset($contractDetails[$credential->hasContractDetail])) {
                    $credentials[$credential->id] = $credential;
                }
            }
        }

        $this->respond(HttpResponseStatusCodes::HTTP_OK, array_values($credentials));
    }

    public function store(string $workspaceId): void
    {
        $workspace = $this->workspaceManager->readOne($workspaceId);
        $data = $this->readCredentialData($workspace->id);
        $credential = new ContractDetailCredential($data);
        $credential->id = Utils::generateUniqueNgsiLdUrn(ContractDetailCredential::TYPE);
        $this->credentialManager->create($credential);

        $this->respond(HttpResponseStatusCodes::HTTP_CREATED, $credential);
    }

    public function show(string $workspaceId, string $id): void
    {
        $credential = $this->readCredential($workspaceId, $id);
        $this->respond(HttpResponseStatusCodes::HTTP_OK, $credential);
    }

    public function update(string $workspaceId, string $id): void
    {
        $credential = $this->readCredential($workspaceId, $id);
        $data = $this->readCredentialData($workspaceId) + ["serviceType" => $credential->serviceType];
        $credential->update($data);
        $this->credentialManager->update($credential);

        $this->respond(HttpResponseStatusCodes::HTTP_OK, $credential);
    }

    public function destroy(string $workspaceId, string $id): void
    {
        $credential = $this->readCredential($workspaceId, $id);
        $this->credentialManager->delete($credential);

        $this->respond(HttpResponseStatusCodes::HTTP_NO_CONTENT);
    }

    private function readCredential(string $workspaceId, string $id): ContractDetailCredential
    {
        $workspace = $this->workspaceManager->readOne($workspaceId);
        $credential = $this->credentialManager->readOne($id);
        if (!$credential || !$this->contractDetailManager->belongsToWorkspace($credential->hasContractDetail, $workspace->id)) {
            $this->error(HttpResponseStatusCodes::HTTP_NOT_FOUND, "Contract detail credential not found in this workspace");
        }

        return $credential;
    }

    private function readCredentialData(string $workspaceId): array
    {
        $body = json_decode(API::request()->getBody());
        $data = $body instanceof stdClass ? (array) $body : [];
        $serializedCredential = $data["serializedCredential"] ?? null;
        $contractDetailId = $data["hasContractDetail"] ?? null;
        if (
            !is_string($data["credentialType"] ?? null) ||
            (array_key_exists("serviceType", $data) && !is_string($data["serviceType"])) ||
            !(is_string($serializedCredential) || $serializedCredential instanceof stdClass) ||
            !is_string($contractDetailId) ||
            !str_starts_with($contractDetailId, "urn:ngsi-ld:" . ContractDetail::TYPE . ":")
        ) {
            $this->error(HttpResponseStatusCodes::HTTP_BAD_REQUEST, "Expected credentialType, serializedCredential, a valid hasContractDetail and a string when serviceType is supplied");
        }

        if (!$this->contractDetailManager->belongsToWorkspace($contractDetailId, $workspaceId)) {
            $this->error(HttpResponseStatusCodes::HTTP_BAD_REQUEST, "The contract detail does not belong to this workspace");
        }

        return $data;
    }

    private function error(int $statusCode, string $title): never
    {
        $errorInfo = new ErrorInfo();
        $errorInfo->title = $title;
        $this->respond($statusCode, $errorInfo);
    }

    private function respond(int $statusCode, mixed $data = null): never
    {
        API::response()->setStatusCode($statusCode);
        if ($data !== null) {
            API::response()->setHeader("Content-Type", MimeType::Json->value);
            API::response()->setJsonBody($data, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        }
        API::response()->send();
    }
}
