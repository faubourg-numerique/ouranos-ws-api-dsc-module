<?php

namespace API\Modules\DSC\Managers;

use API\Exceptions\ManagerException;
use API\Managers\EntityManager;
use API\Models\Workspace;
use API\Modules\DataServices\Exceptions\PolicyException;
use API\Modules\DataServices\Managers\DataServiceAccessPolicyManager;
use API\Modules\DataServices\Managers\PolicyReferenceManager;
use API\Modules\DataServices\Models\PolicyOperation;
use API\Modules\DSC\Models\Contract;
use API\Modules\DSC\Models\ContractDetail;
use Throwable;

class ContractPolicyManager
{
    private ContractManager $contractManager;
    private ContractDetailManager $detailManager;
    private PolicyReferenceManager $references;

    public function __construct(EntityManager $entityManager, private PolicyOperation $operation)
    {
        $this->contractManager = new ContractManager($entityManager);
        $this->detailManager = new ContractDetailManager($entityManager);
        $this->references = new PolicyReferenceManager($entityManager);
    }

    public function change(Workspace $workspace, DataServiceAccessPolicyManager $policies, ?array $data): Contract|ContractDetail|null
    {
        $context = $this->operation->context;
        $type = $context["targetType"];
        $id = $context["targetId"];
        $action = $context["operation"];
        $isDetail = $type === ContractDetail::TYPE;
        $manager = $isDetail ? $this->detailManager : $this->contractManager;
        $this->operation->step = "save";
        $roles = [];
        $details = [];

        if ($action === "create") {
            $target = $isDetail ? new ContractDetail() : new Contract();
            $target->id = $id;
        } else {
            if (!str_starts_with($id, "urn:ngsi-ld:{$type}:")) {
                throw new PolicyException("TARGET_READ_FAILED", $context);
            }
            $target = PolicyException::attempt("TARGET_READ_FAILED", $context, fn () => $manager->readOne($id));
            if ($target->id !== $id || $target->hasWorkspace !== $workspace->id) {
                throw new PolicyException("TARGET_WORKSPACE_MISMATCH", $context);
            }
            if ($isDetail) {
                $roles[] = $target->hasRole;
            }
        }

        if ($action !== "delete") {
            if (isset($data["hasWorkspace"]) && $data["hasWorkspace"] !== $workspace->id) {
                throw new PolicyException("TARGET_WORKSPACE_MISMATCH", $context);
            }
            $data["hasWorkspace"] = $workspace->id;
            if ($isDetail) {
                $data["synchronized"] = false;
                foreach (["hasRole", "hasContract"] as $relationship) {
                    if (empty($data[$relationship]) || !is_string($data[$relationship])) {
                        throw new PolicyException("REFERENCE_ID_MISSING", [
                            "entityType" => $type, "entityId" => $id, "relationship" => $relationship
                        ]);
                    }
                }
            }
            $target->update($data);
            if ($isDetail) {
                $this->references->read($target, "hasRole", "Role");
                $this->references->read($target, "hasContract", "Contract");
                if ($roles && $roles[0] !== $target->hasRole) {
                    $this->operation->context += ["previousRoleId" => $roles[0], "newRoleId" => $target->hasRole];
                }
                $roles[] = $target->hasRole;
            }
        }

        $this->operation->context["contractId"] = $isDetail ? $target->hasContract : $id;
        if ($isDetail) {
            $this->operation->context["contractDetailId"] = $id;
            $this->operation->context["targetContractId"] = $target->hasContract;
        } else {
            $query = "hasWorkspace==" . json_encode($workspace->id, JSON_THROW_ON_ERROR) .
                ";hasContract==" . json_encode($id, JSON_THROW_ON_ERROR);
            $details = PolicyException::attempt($action === "delete" ? "CASCADE_LIST_FAILED" : "CONTRACT_DETAILS_READ_FAILED",
                $this->operation->context, fn () => $this->detailManager->readMultiple($query, true));
            foreach ($details as $detail) {
                if ($detail->hasWorkspace !== $workspace->id || $detail->hasContract !== $id) {
                    throw new PolicyException("TARGET_WORKSPACE_MISMATCH", $context);
                }
                $roles[] = $detail->hasRole;
            }
        }

        if (!$isDetail && $action === "delete" && $details) {
            $this->deleteContract($target, $details);
        } else {
            try {
                $manager->$action($target);
                $this->operation->state = "applied";
            } catch (Throwable $exception) {
                if (!$this->unconfirmed($exception)) {
                    $code = match ($action) {
                        "create" => "TARGET_CREATE_FAILED",
                        "update" => "TARGET_UPDATE_FAILED",
                        "delete" => "TARGET_DELETE_FAILED"
                    };
                    throw new PolicyException($code, $context, $exception);
                }
                $this->operation->state = "unknown";
                $this->operation->addError(new PolicyException("TARGET_WRITE_UNCONFIRMED", $context, $exception));
            }
        }

        if ($this->operation->state !== "not_applied") {
            $policies->synchronize(
                $workspace,
                $roles,
                $isDetail && $action !== "delete" ? $target : null,
                !$isDetail && $action === "update" ? $details : []
            );
        }
        return $action === "delete" ? null : $target;
    }

    private function unconfirmed(Throwable $exception): bool
    {
        return $exception instanceof ManagerException && (!$exception->statusCode || $exception->statusCode < 400);
    }

    private function deleteContract(Contract $contract, array $details): void
    {
        $deleted = [];
        $context = ["contractId" => $contract->id];
        foreach ($details as $detail) {
            try {
                $this->detailManager->delete($detail);
                $deleted[] = $detail->id;
                $this->operation->state = "partial";
            } catch (Throwable $exception) {
                $context += [
                    "contractDetailId" => $detail->id,
                    "deletedContractDetailIds" => $deleted,
                    "unprocessedContractDetailIds" => array_values(array_diff(array_keys($details), $deleted, [$detail->id]))
                ];
                if ($this->unconfirmed($exception)) {
                    $this->operation->state = "unknown";
                    $context += ["entityId" => $detail->id, "entityType" => ContractDetail::TYPE];
                    $this->operation->addError(new PolicyException("CASCADE_DELETE_UNCONFIRMED", $context, $exception));
                } else {
                    $context["failedContractDetailIds"] = [$detail->id];
                    $this->operation->addError(new PolicyException("CASCADE_DETAIL_DELETE_FAILED", $context, $exception));
                }
                return;
            }
        }

        try {
            $this->contractManager->delete($contract);
            $this->operation->state = "applied";
        } catch (Throwable $exception) {
            $context["deletedContractDetailIds"] = $deleted;
            if ($this->unconfirmed($exception)) {
                $this->operation->state = "unknown";
                $context += ["entityId" => $contract->id, "entityType" => Contract::TYPE];
                $this->operation->addError(new PolicyException("CASCADE_DELETE_UNCONFIRMED", $context, $exception));
            } else {
                $this->operation->addError(new PolicyException("CASCADE_CONTRACT_DELETE_FAILED", $context, $exception));
            }
        }
    }
}
