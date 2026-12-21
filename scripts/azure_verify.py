#!/usr/bin/env python3
"""Read-only verification of the Azure resources required by IntelliconOps."""

import argparse
import json
import sys
from typing import Any

from azure.identity import AzureCliCredential
from azure.mgmt.authorization import AuthorizationManagementClient
from azure.mgmt.compute import ComputeManagementClient
from azure.mgmt.network import NetworkManagementClient
from azure.mgmt.resource import ResourceManagementClient


def arguments() -> argparse.Namespace:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--subscription-id", required=True)
    parser.add_argument("--resource-group", required=True, help="Resource group containing the VNet")
    parser.add_argument("--vnet", required=True)
    parser.add_argument("--subnet", required=True)
    parser.add_argument("--location", required=True)
    parser.add_argument("--vm-size", required=True)
    parser.add_argument("--service-principal-object-id", required=True)
    return parser.parse_args()


def role_name(client: AuthorizationManagementClient, scope: str, role_definition_id: str) -> str:
    definition_id = role_definition_id.rsplit("/", 1)[-1]
    try:
        return client.role_definitions.get(scope, definition_id).role_name
    except Exception:
        return definition_id


def main() -> int:
    args = arguments()
    credential = AzureCliCredential()
    subscription_scope = f"/subscriptions/{args.subscription_id}"
    resources = ResourceManagementClient(credential, args.subscription_id)
    network = NetworkManagementClient(credential, args.subscription_id)
    compute = ComputeManagementClient(credential, args.subscription_id)
    authorization = AuthorizationManagementClient(credential, args.subscription_id)

    vnet = network.virtual_networks.get(args.resource_group, args.vnet)
    subnet = network.subnets.get(args.resource_group, args.vnet, args.subnet)
    provider_states = {
        namespace: resources.providers.get(namespace).registration_state
        for namespace in ("Microsoft.Compute", "Microsoft.Network", "Microsoft.Resources")
    }
    assignments = list(
        authorization.role_assignments.list_for_scope(
            subscription_scope,
            filter=f"principalId eq '{args.service_principal_object_id}'",
        )
    )
    roles = [
        {
            "name": role_name(authorization, subscription_scope, assignment.role_definition_id),
            "scope": assignment.scope,
        }
        for assignment in assignments
    ]
    matching_skus = [
        sku
        for sku in compute.resource_skus.list(filter=f"location eq '{args.location}'")
        if sku.resource_type == "virtualMachines" and sku.name == args.vm_size
    ]
    sku = matching_skus[0] if matching_skus else None
    sku_restrictions = [
        {"type": restriction.type, "reason": restriction.reason_code}
        for restriction in (sku.restrictions if sku else [])
    ]
    usage = next(
        (
            item
            for item in compute.usage.list(args.location)
            if sku and item.name.value.casefold() == (sku.family or "").casefold()
        ),
        None,
    )

    report: dict[str, Any] = {
        "subscription_id": args.subscription_id,
        "providers": provider_states,
        "vnet": {
            "name": vnet.name,
            "location": vnet.location,
            "provisioning_state": vnet.provisioning_state,
            "address_prefixes": vnet.address_space.address_prefixes,
        },
        "subnet": {
            "name": subnet.name,
            "id": subnet.id,
            "provisioning_state": subnet.provisioning_state,
            "address_prefixes": subnet.address_prefixes or ([subnet.address_prefix] if subnet.address_prefix else []),
        },
        "service_principal": {
            "object_id": args.service_principal_object_id,
            "roles_at_subscription": roles,
        },
        "compute": {
            "location": args.location,
            "vm_size": args.vm_size,
            "family": sku.family if sku else None,
            "restrictions": sku_restrictions,
            "quota": {
                "current": usage.current_value,
                "limit": usage.limit,
            } if usage else None,
        },
    }
    print(json.dumps(report, indent=2))

    providers_ready = all(state == "Registered" for state in provider_states.values())
    network_ready = vnet.provisioning_state == "Succeeded" and subnet.provisioning_state == "Succeeded"
    role_ready = any(role["name"] == "Contributor" for role in roles)
    compute_ready = bool(sku) and not sku_restrictions and bool(usage) and usage.limit > usage.current_value
    if providers_ready and network_ready and role_ready and compute_ready:
        print("\nIntelliconOps Azure prerequisites: READY")
        return 0

    print("\nIntelliconOps Azure prerequisites: NOT READY", file=sys.stderr)
    return 1


if __name__ == "__main__":
    raise SystemExit(main())
