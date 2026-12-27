from types import SimpleNamespace
from unittest.mock import MagicMock

from intelliconops_worker.models import Credentials, DriftDetectRequest, DriftDetectResponse
from intelliconops_worker.providers.azure import AzureProvider


def test_azure_observation_requires_matching_provider_identity():
    resource_id = "/subscriptions/example/resourceGroups/group/providers/Microsoft.Compute/virtualMachines/vm"
    request = DriftDetectRequest(
        provider="azure", credentials=Credentials(), external_id=resource_id,
        resource_group="group", vm_name="vm", desired_state={"size": "Standard_B2s"},
    )
    provider = object.__new__(AzureProvider)
    provider.compute = MagicMock()
    vm = SimpleNamespace(
        id=resource_id.upper(), name="vm", location="uksouth",
        hardware_profile=SimpleNamespace(vm_size="Standard_B2s"),
        storage_profile=None, network_profile=None,
    )
    provider.compute.virtual_machines.get.return_value = vm
    provider.compute.virtual_machines.instance_view.return_value = SimpleNamespace(
        statuses=[SimpleNamespace(code="PowerState/running")],
    )

    matching = DriftDetectResponse.model_validate(provider.detect_drift(request))
    assert matching.ok and matching.identity_verified
    assert matching.observed_state["status"] == "running"

    vm.id = resource_id.replace("/example/", "/other/")
    mismatched = DriftDetectResponse.model_validate(provider.detect_drift(request))
    assert not mismatched.ok and not mismatched.identity_verified
    assert mismatched.drift_status == "unknown"
    assert mismatched.observed_state == {}
