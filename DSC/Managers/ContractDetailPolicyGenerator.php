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
    }

    public function generateRego(Contract $contract, ContractDetail $detail, ?EntityManager $woTEntityManager = null): string
    {
        if ($contract->validToTime <= $contract->validFromTime) {
            throw new DomainException("The contract must have a valid time interval");
        }
        $role = $this->roleManager->readOne($detail->hasRole);
        if ($role->hasWorkspace !== $detail->hasWorkspace || !$role->name) {
            throw new DomainException("The contract detail must reference a named role in this workspace");
        }

        $path = "/ngsi-ld/v1/entities";
        if ($woTEntityManager !== null) {
            if (!$contract->scopeEntity) {
                throw new DomainException("Set a scope entity on the contract to generate a WoT policy");
            }
            $scopeEntity = $woTEntityManager->readOne($contract->scopeEntity);
            $wotUrl = $scopeEntity->getProperty("wotUrl");
            $url = is_string($wotUrl) ? parse_url($wotUrl) : false;
            $path = rtrim(rawurldecode($url["path"] ?? ""), "/");
            if (empty($url["host"]) || !in_array(strtolower($url["scheme"] ?? ""), ["http", "https"], true) || $path === "") {
                throw new DomainException("The contract scope entity must have a wotUrl with an HTTP or HTTPS path");
            }
        }

        $methods = [];
        foreach ($this->readRoleAccesses($detail) as [, , $serviceMethods]) {
            $methods = array_merge($methods, $serviceMethods);
        }
        $methods = array_values(array_unique($methods));
        if (!$methods) {
            throw new DomainException("The role does not grant any HTTP methods for the selected API");
        }
        $methodCondition = count($methods) === 1
            ? "== " . json_encode($methods[0], JSON_THROW_ON_ERROR)
            : "in " . json_encode($methods, JSON_THROW_ON_ERROR);
        $pathPrefix = json_encode($path . "/", JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $roleName = json_encode($role->name, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return <<<REGO
        package system

        import rego.v1

        default allow := false

        main := {"allow": allow}

        allow if {
            access_token := input.request.headers["x-access-token"]
            [_, payload, _] := io.jwt.decode(access_token)
            roles := payload.resource_access["ouranos-ws-wot"].roles
            is_array(roles)
            {$roleName} in roles
            now := time.now_ns() / 1000000000
            now >= {$contract->validFromTime}
            now < {$contract->validToTime}
            input.request.method {$methodCondition}
            startswith(concat("", [input.request.path, "/"]), {$pathPrefix})
        }

        REGO;
    }

    public function generateOdrl(Contract $contract, ContractDetail $detail): object
    {
        if (!$contract->stakeholderDid || $contract->validToTime <= $contract->validFromTime) {
            throw new DomainException("The contract must have a stakeholder and a valid time interval");
        }
        $scopes = array_values(array_unique(array_filter([$contract->scopeEntity, $detail->scopeEntity])));

        $permissions = [];
        foreach ($this->readRoleAccesses($detail) as [$type, $query, $methods]) {
            $propertyIds = array_column($this->dataServicePropertyManager->readMultiple($query), "hasProperty");
            $attributes = [];
            foreach ($propertyIds as $propertyId) {
                $attributes[] = $this->propertyManager->readOne($propertyId)->name;
            }
            foreach ($methods as $method) {
                $permissions[] = ["method" => $method, "type" => $type->name, "scopes" => $scopes, "attributes" => $attributes];
            }
        }

        if (!$permissions) {
            throw new DomainException("The role does not grant access to any resources for the selected API");
        }
        return $this->toOdrl($contract, $detail, $permissions);
    }

    private function readRoleAccesses(ContractDetail $detail): iterable
    {
        $workspaceQuery = "hasWorkspace==" . json_encode($detail->hasWorkspace, JSON_THROW_ON_ERROR);
        $query = $workspaceQuery . ";hasRole==" . json_encode($detail->hasRole, JSON_THROW_ON_ERROR);
        $dataActions = $this->dataActionManager->readMultiple(null, true);
        foreach ($this->dataServiceAccessManager->readMultiple($query) as $access) {
            $service = $this->dataServiceManager->readOne($access->hasDataService);
            $type = $this->typeManager->readOne($service->hasEntityType);
            if ($service->hasWorkspace !== $detail->hasWorkspace || $type->hasWorkspace !== $detail->hasWorkspace) {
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
            if ($methods) {
                yield [$type, $query, $methods];
            }
        }
    }

    private function toOdrl(Contract $contract, ContractDetail $detail, array $permissions): object
    {
        $rules = [];
        $actions = ["GET" => "read", "POST" => "modify", "PUT" => "modify", "PATCH" => "modify", "DELETE" => "delete"];
        foreach ($permissions as $permission) {
            $refinements = [$this->odrlConstraint("ngsi-ld:entityType", "eq", $permission["type"])];
            foreach ($permission["scopes"] as $scope) {
                $refinements[] = $this->odrlConstraint("ouranos:scopeEntity", "hasPart", $scope);
            }
            if ($permission["attributes"]) {
                $refinements[] = $this->odrlConstraint("ouranos:attribute", "isPartOf", $permission["attributes"]);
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
            "@id" => $detail->id . ":ngsi-ld:odrl",
            "@type" => "odrl:Policy",
            "odrl:permission" => $rules,
        ];
    }

    private function odrlConstraint(string $operand, string $operator, string|array $value): array
    {
        return ["odrl:leftOperand" => $operand, "odrl:operator" => "odrl:{$operator}", "odrl:rightOperand" => $value];
    }
}
