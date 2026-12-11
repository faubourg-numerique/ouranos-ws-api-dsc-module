<?php

namespace API\Modules\DSC\Models;

use API\Enums\NgsiLdAttributeType;
use API\Models\Entity;
use API\Traits\Updatable;
use Core\Model;

class ContractDetail extends Model
{
    use Updatable;

    const TYPE = "ContractDetail";

    public string $id;
    public string $hasRole;
    public string $hasContract;
    public string $hasWorkspace;
    public bool $synchronized = false;
    public ?string $scopeType = null;
    public ?string $scopeEntity = null;
    public ?string $roleScopeName = null;

    public function toEntity(): Entity
    {
        $entity = new Entity([
            "synchronized" => ["type" => NgsiLdAttributeType::Property->value, "value" => $this->synchronized]
        ]);
        $entity->setId($this->id);
        $entity->setType(self::TYPE);
        $entity->setRelationship("hasRole", $this->hasRole);
        $entity->setRelationship("hasContract", $this->hasContract);
        $entity->setRelationship("hasWorkspace", $this->hasWorkspace);
        if (!is_null($this->scopeType)) {
            $entity->setRelationship("scopeType", $this->scopeType);
        }
        if (!is_null($this->scopeEntity)) {
            $entity->setRelationship("scopeEntity", $this->scopeEntity);
        }
        if (!is_null($this->roleScopeName)) {
            $entity->setProperty("roleScopeName", $this->roleScopeName);
        }
        return $entity;
    }

    public function fromEntity(Entity $entity): void
    {
        $this->id = $entity->getId();
        $this->synchronized = $entity->getProperty("synchronized") ?? false;
        $this->hasRole = $entity->getRelationship("hasRole");
        $this->hasContract = $entity->getRelationship("hasContract");
        $this->hasWorkspace = $entity->getRelationship("hasWorkspace");
        if ($entity->relationshipExists("scopeType")) {
            $this->scopeType = $entity->getRelationship("scopeType");
        }
        if ($entity->relationshipExists("scopeEntity")) {
            $this->scopeEntity = $entity->getRelationship("scopeEntity");
        }
        if ($entity->propertyExists("roleScopeName")) {
            $this->roleScopeName = $entity->getProperty("roleScopeName");
        }
    }
}
