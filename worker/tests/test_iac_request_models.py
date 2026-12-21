import unittest

from pydantic import ValidationError

from intelliconops_worker.models import (
    IacApplyRequest,
    IacDestroyApplyRequest,
    IacDestroyPlanRequest,
    IacDriftRequest,
    IacPlanRequest,
)


class IacRequestModelTest(unittest.TestCase):
    def test_plan_request_rejects_raw_hcl_and_commands(self) -> None:
        base = {
            "tenant_id": "tenant",
            "deployment_id": "deployment",
            "run_id": "run",
            "module_key": "core/validation",
            "module_version": "1.0.0",
            "provider": "mock",
        }
        for forbidden in ({"files": {"main.tf": "resource {}"}}, {"command": "tofu apply"}):
            with self.assertRaises(ValidationError):
                IacPlanRequest(**base, **forbidden)

    def test_apply_request_requires_hash_and_rejects_commands(self) -> None:
        base = {
            "tenant_id": "tenant",
            "deployment_id": "deployment",
            "plan_run_id": "plan-run",
            "apply_run_id": "apply-run",
            "module_key": "core/test-resource",
            "module_version": "1.0.0",
            "provider": "mock",
            "expected_plan_hash": "a" * 64,
            "saved_plan_reference": "iac-artifact://tenant/deployment/runs/plan-run/tfplan.enc",
        }

        request = IacApplyRequest(**base)
        self.assertEqual("a" * 64, request.expected_plan_hash)
        with self.assertRaises(ValidationError):
            IacApplyRequest(**base, command="tofu apply")

    def test_plan_request_accepts_structured_module_inputs_only(self) -> None:
        request = IacPlanRequest(
            tenant_id="tenant",
            deployment_id="deployment",
            run_id="run",
            module_key="aws/linux_vm",
            module_version="1.0.0",
            provider="aws",
            inputs={"region": "eu-west-2"},
        )

        self.assertEqual({"region": "eu-west-2"}, request.inputs)

    def test_drift_request_rejects_raw_hcl_and_commands(self) -> None:
        base = {
            "tenant_id": "tenant",
            "deployment_id": "deployment",
            "run_id": "drift-run",
            "module_key": "core/validation",
            "module_version": "1.0.0",
            "provider": "mock",
        }
        request = IacDriftRequest(**base)
        self.assertEqual("drift-run", request.run_id)
        with self.assertRaises(ValidationError):
            IacDriftRequest(**base, command="tofu apply")

    def test_destroy_requests_reuse_structured_exact_plan_contracts(self) -> None:
        plan = IacDestroyPlanRequest(
            tenant_id="tenant", deployment_id="deployment", run_id="destroy-plan",
            module_key="core/validation", module_version="1.0.0", provider="mock",
        )
        self.assertEqual("destroy-plan", plan.run_id)
        apply = IacDestroyApplyRequest(
            tenant_id="tenant", deployment_id="deployment", plan_run_id="destroy-plan",
            apply_run_id="destroy", module_key="core/validation", module_version="1.0.0",
            provider="mock", expected_plan_hash="a" * 64,
            saved_plan_reference="iac-artifact://tenant/deployment/runs/destroy-plan/tfplan.enc",
        )
        self.assertEqual("a" * 64, apply.expected_plan_hash)
        with self.assertRaises(ValidationError):
            IacDestroyPlanRequest(**plan.model_dump(), command="tofu destroy")


if __name__ == "__main__":
    unittest.main()
