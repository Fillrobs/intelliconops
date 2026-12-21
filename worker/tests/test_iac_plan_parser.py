import json
import unittest
from pathlib import Path

from intelliconops_worker.iac.plan_parser import PlanParser


FIXTURE = json.loads(
    (Path(__file__).parent / "fixtures" / "opentofu" / "plan" / "changes.json").read_text()
)


class PlanParserTest(unittest.TestCase):
    def test_parses_counts_resources_and_risk_without_values(self) -> None:
        result = PlanParser().parse(FIXTURE)

        self.assertEqual({"add": 2, "change": 1, "destroy": 1, "replace": 1}, result["summary"])
        self.assertEqual("critical", result["risk"]["level"])
        self.assertEqual("create", result["resources"][0]["action"])
        self.assertEqual("aws", result["resources"][0]["provider"])
        self.assertEqual(["description", "ingress"], result["resources"][1]["key_changes"])
        self.assertNotIn("must-never-appear", json.dumps(result))
        self.assertNotIn("web-01", json.dumps(result))

    def test_unknown_action_is_explicit_and_high_risk(self) -> None:
        payload = {
            "resource_changes": [
                {"address": "example.thing", "type": "example", "change": {"actions": ["future-action"]}}
            ]
        }

        result = PlanParser().parse(payload)

        self.assertEqual("unknown", result["resources"][0]["action"])
        self.assertEqual("high", result["risk"]["level"])


if __name__ == "__main__":
    unittest.main()
