<?php

namespace API\Modules\DSC\Managers;

use API\Managers\EntityManager;
use API\Modules\DSC\Models\ContractDetailCredential;
use API\StaticClasses\Utils;

class ContractDetailCredentialManager
{
    private EntityManager $entityManager;

    public function __construct(EntityManager $entityManager)
    {
        $this->entityManager = $entityManager;
    }

    public function create(ContractDetailCredential $credential): void
    {
        $this->entityManager->create($credential->toEntity());
    }

    public function readOne(string $id): ?ContractDetailCredential
    {
        $entities = $this->entityManager->readMultiple($id, ContractDetailCredential::TYPE, limit: 1, offset: 0);
        if (!isset($entities[0]) || $entities[0]->getId() !== $id) {
            return null;
        }

        $credential = new ContractDetailCredential();
        $credential->fromEntity($entities[0]);
        return $credential;
    }

    public function readMultiple(string $query): array
    {
        $entities = $this->entityManager->readMultiple(null, ContractDetailCredential::TYPE, $query);

        $credentials = [];
        foreach ($entities as $entity) {
            $credential = new ContractDetailCredential();
            $credential->fromEntity($entity);
            $credentials[] = $credential;
        }

        return $credentials;
    }

    public function hasForContractDetail(string $contractDetailId): bool
    {
        $query = "hasContractDetail==" . json_encode($contractDetailId, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        return (bool) $this->entityManager->readMultiple(null, ContractDetailCredential::TYPE, $query, 1, 0);
    }

    public function readForContractDetail(string $contractDetailId): array
    {
        $query = "hasContractDetail==" . json_encode($contractDetailId, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        return array_values(array_filter(
            $this->readMultiple($query),
            fn (ContractDetailCredential $credential) => $credential->hasContractDetail === $contractDetailId
        ));
    }

    public function storePolicy(string $contractDetailId, string $credentialType, string $serviceType, string|object $policy): ContractDetailCredential
    {
        foreach ($this->readForContractDetail($contractDetailId) as $credential) {
            if ($credential->credentialType === $credentialType && $credential->serviceType === $serviceType) {
                $credential->serializedCredential = $policy;
                $this->update($credential);
                return $credential;
            }
        }

        $name = $contractDetailId . "/credentials/" . rawurlencode($credentialType) . "/" . rawurlencode($serviceType);
        $credential = new ContractDetailCredential([
            "id" => Utils::generateUniqueNgsiLdUrn(ContractDetailCredential::TYPE, $name),
            "hasContractDetail" => $contractDetailId,
            "credentialType" => $credentialType,
            "serviceType" => $serviceType,
            "serializedCredential" => $policy,
        ]);
        $this->entityManager->update($credential->toEntity(), allowCreation: true);
        return $credential;
    }

    public function update(ContractDetailCredential $credential): void
    {
        $this->entityManager->update($credential->toEntity());
    }

    public function delete(ContractDetailCredential $credential): void
    {
        $this->entityManager->delete($credential->toEntity());
    }
}
