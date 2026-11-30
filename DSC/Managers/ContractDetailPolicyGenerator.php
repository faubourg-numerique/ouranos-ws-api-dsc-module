<?php

namespace API\Modules\DSC\Managers;

use API\Managers\EntityManager;
use API\Managers\PropertyManager;
use API\Managers\TypeManager;
use API\Modules\DSC\Models\Contract;
use API\Modules\DSC\Models\ContractDetail;
use API\Modules\DataServices\Managers\DataActionManager;
use API\Modules\DataServices\Managers\DataServiceAccessManager;
use API\Modules\DataServices\Managers\DataServiceActionManager;
use API\Modules\DataServices\Managers\DataServiceManager;
use API\Modules\DataServices\Managers\DataServicePropertyManager;
use API\Modules\WoT\Managers\WoTActionManager;
use API\Modules\WoT\Managers\WoTPropertyManager;
use API\Modules\WoT\Managers\WoTThingDescriptionManager;
use DomainException;

class ContractDetailPolicyGenerator
{
    private RoleManager $roleManager;
    private DataServiceAccessManager $dataServiceAccessManager;
    private DataServiceManager $dataServiceManager;
    private DataServiceActionManager $dataServiceActionManager;
    private DataServicePropertyManager $dataServicePropertyManager;
    private DataActionManager $dataActionManager;
    private TypeManager $typeManager;
    private PropertyManager $propertyManager;
    private WoTThingDescriptionManager $thingDescriptionManager;
    private WoTPropertyManager $woTPropertyManager;
    private WoTActionManager $woTActionManager;

    public function __construct(EntityManager $entityManager)
    {
        $this->roleManager = new RoleManager($entityManager);
        $this->dataServiceAccessManager = new DataServiceAccessManager($entityManager);
        $this->dataServiceManager = new DataServiceManager($entityManager);
        $this->dataServiceActionManager = new DataServiceActionManager($entityManager);
        $this->dataServicePropertyManager = new DataServicePropertyManager($entityManager);
        $this->dataActionManager = new DataActionManager($entityManager);
        $this->typeManager = new TypeManager($entityManager);
        $this->propertyManager = new PropertyManager($entityManager);
        $this->thingDescriptionManager = new WoTThingDescriptionManager($entityManager);
        $this->woTPropertyManager = new WoTPropertyManager($entityManager);
        $this->woTActionManager = new WoTActionManager($entityManager);
    }

    public function generateRego(Contract $contract, ContractDetail $detail, ?string $clientId): string
    {
        if ($contract->validToTime <= $contract->validFromTime) {
            throw new DomainException("The contract must have a valid time interval");
        }
        if (!$clientId) {
            throw new DomainException("Configure the client ID of the workspace service");
        }
        $role = $this->roleManager->readOne($detail->hasRole);
        if ($role->hasWorkspace !== $detail->hasWorkspace || !$role->name) {
            throw new DomainException("The contract detail must reference a named role in this workspace");
        }

        $client = json_encode($clientId, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $roleName = json_encode($role->name, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return <<<REGO
        package system

        import rego.v1

        default allow := false

        main := {"allow": allow}

        allow if {
            access_token := input.request.headers["x-access-token"]
            [_, payload, _] := io.jwt.decode(access_token)
            roles := payload.resource_access[{$client}].roles
            is_array(roles)
            {$roleName} in roles
            now := time.now_ns() / 1000000000
            now >= {$contract->validFromTime}
            now < {$contract->validToTime}
        }

        REGO;
    }

    public function generateOdrl(Contract $contract, ContractDetail $detail, string $serviceType, ?EntityManager $workspaceEntityManager): object
    {
        if (!$contract->stakeholderDid || $contract->validToTime <= $contract->validFromTime) {
            throw new DomainException("The contract must have a stakeholder and a valid time interval");
        }
        $scopes = array_values(array_unique(array_filter([$contract->scopeEntity, $detail->scopeEntity])));
        $thingId = null;
        $thingType = null;
        if ($serviceType === "WoT") {
            $scopeId = $detail->scopeEntity ?: $contract->scopeEntity;
            if (!$scopeId) {
                throw new DomainException("Set a contract scope that identifies the Web of Things object");
            }
            $thing = $workspaceEntityManager->readOne($scopeId);
            $thingId = $thing->getProperty("wotObjectId") ?? $thing->getProperty("name");
            if (!is_string($thingId) || $thingId === "" || in_array($thingId, [".", ".."], true)) {
                throw new DomainException("The scope entity must define a Web of Things object identifier or name");
            }
            $entityId = $thing->getProperty("ngsiLdEntityId");
            $thingType = $entityId ? $workspaceEntityManager->readOne($entityId)->getType() : $thing->getType();
        }

        $workspaceQuery = "hasWorkspace==" . json_encode($detail->hasWorkspace, JSON_THROW_ON_ERROR);
        $query = $workspaceQuery . ";hasRole==" . json_encode($detail->hasRole, JSON_THROW_ON_ERROR);
        $permissions = [];
        $dataActions = $this->dataActionManager->readMultiple(null, true);
        foreach ($this->dataServiceAccessManager->readMultiple($query) as $access) {
            $service = $this->dataServiceManager->readOne($access->hasDataService);
            $type = $this->typeManager->readOne($service->hasEntityType);
            if ($service->hasWorkspace !== $detail->hasWorkspace || $type->hasWorkspace !== $detail->hasWorkspace) {
                continue;
            }
            if ($thingId !== null && $type->name !== $thingType && $type->url !== $thingType) {
                continue;
            }

            $query = $workspaceQuery . ";hasDataService==" . json_encode($service->id, JSON_THROW_ON_ERROR);
            $actions = [];
            foreach ($this->dataServiceActionManager->readMultiple($query) as $action) {
                if (isset($dataActions[$action->hasDataAction])) {
                    $actions[] = $dataActions[$action->hasDataAction]->name;
                }
            }
            $methods = array_values(array_intersect(["GET", "POST", "PUT", "PATCH", "DELETE"], $actions));
            if (!$methods) {
                continue;
            }
            $propertyIds = array_column($this->dataServicePropertyManager->readMultiple($query), "hasProperty");

            if ($thingId !== null) {
                $permissions = array_merge($permissions, $this->getWoTPermissions($workspaceQuery, $thingId, $type->id, $methods, $propertyIds));
            } else {
                $attributes = [];
                foreach ($propertyIds as $propertyId) {
                    $attributes[] = $this->propertyManager->readOne($propertyId)->name;
                }
                foreach ($methods as $method) {
                    $permissions[] = ["method" => $method, "type" => $type->name, "scopes" => $scopes, "attributes" => $attributes];
                }
            }
        }

        if (!$permissions) {
            throw new DomainException("The role does not grant access to any resources for the selected API");
        }
        return $this->toOdrl($contract, $detail, $serviceType, $permissions);
    }

    private function getWoTPermissions(string $workspaceQuery, string $thingId, string $typeId, array $methods, array $propertyIds): array
    {
        $query = $workspaceQuery . ";hasType==" . json_encode($typeId, JSON_THROW_ON_ERROR);
        $basePath = "/" . rawurlencode($thingId);
        $permissions = [];
        foreach ($this->thingDescriptionManager->readMultiple($query) as $description) {
            $query = $workspaceQuery . ";hasWoTThingDescription==" . json_encode($description->id, JSON_THROW_ON_ERROR);
            foreach ($this->woTPropertyManager->readMultiple($query) as $property) {
                if ($propertyIds && !in_array($property->hasProperty, $propertyIds, true)) {
                    continue;
                }
                $name = $this->propertyManager->readOne($property->hasProperty)->name;
                $path = $basePath . "/properties/" . rawurlencode($name);
                if (in_array("GET", $methods, true)) {
                    $permissions[] = ["method" => "GET", "path" => $path];
                }
                if (!$property->readonly && in_array("PUT", $methods, true)) {
                    $permissions[] = ["method" => "PUT", "path" => $path];
                }
            }
            if (in_array("POST", $methods, true)) {
                foreach ($this->woTActionManager->readMultiple($query) as $action) {
                    $permissions[] = ["method" => "POST", "path" => $basePath . "/actions/" . rawurlencode($action->name)];
                }
            }
        }
        return $permissions;
    }

    private function toOdrl(Contract $contract, ContractDetail $detail, string $serviceType, array $permissions): object
    {
        $rules = [];
        $actions = ["GET" => "read", "POST" => $serviceType === "WoT" ? "use" : "modify", "PUT" => "modify", "PATCH" => "modify", "DELETE" => "delete"];
        foreach ($permissions as $permission) {
            $refinements = [];
            if ($serviceType === "WoT") {
                $refinements[] = $this->odrlConstraint("http:path", "eq", $permission["path"]);
            } else {
                $refinements[] = $this->odrlConstraint("ngsi-ld:entityType", "eq", $permission["type"]);
                foreach ($permission["scopes"] as $scope) {
                    $refinements[] = $this->odrlConstraint("ouranos:scopeEntity", "hasPart", $scope);
                }
                if ($permission["attributes"]) {
                    $refinements[] = $this->odrlConstraint("ouranos:attribute", "isPartOf", $permission["attributes"]);
                }
            }
            $rules[] = [
                "odrl:assignee" => ["@id" => $contract->stakeholderDid],
                "odrl:action" => ["@id" => "odrl:" . $actions[$permission["method"]]],
                "odrl:target" => [
                    "@type" => "odrl:AssetCollection",
                    "odrl:source" => "urn:asset",
                    "odrl:refinement" => $refinements,
                ],
                "odrl:constraint" => [
                    $this->odrlConstraint("http:methodName", "eq", $permission["method"]),
                    $this->odrlConstraint("odrl:dateTime", "gteq", ["@value" => $contract->validFromTime * 1000, "@type" => "xsd:integer"]),
                    $this->odrlConstraint("odrl:dateTime", "lt", ["@value" => $contract->validToTime * 1000, "@type" => "xsd:integer"]),
                ],
            ];
        }

        return (object) [
            "@context" => [
                "odrl" => "http://www.w3.org/ns/odrl/2/",
                "http" => "http://www.w3.org/2011/http#",
                "ngsi-ld" => "https://uri.etsi.org/ngsi-ld/",
                "ouranos" => "https://ngsi-ld.ouranos-ws.com/",
                "xsd" => "http://www.w3.org/2001/XMLSchema#",
            ],
            "@id" => $detail->id . ":" . strtolower($serviceType) . ":odrl",
            "@type" => "odrl:Policy",
            "odrl:permission" => $rules,
        ];
    }

    private function odrlConstraint(string $operand, string $operator, string|array $value): array
    {
        return ["odrl:leftOperand" => $operand, "odrl:operator" => "odrl:{$operator}", "odrl:rightOperand" => $value];
    }
}
