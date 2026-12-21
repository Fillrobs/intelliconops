import unittest
from types import SimpleNamespace

from intelliconops_worker.errors import provider_error


class ProviderErrorTest(unittest.TestCase):
    def test_extracts_azure_code_headers_and_nested_details(self) -> None:
        exception = FakeAzureError()

        diagnostic = provider_error(exception)

        self.assertEqual("SkuNotAvailable", diagnostic["code"])
        self.assertEqual(409, diagnostic["http_status"])
        self.assertEqual("request-123", diagnostic["request_id"])
        self.assertEqual("correlation-456", diagnostic["correlation_id"])
        self.assertEqual("client-789", diagnostic["client_request_id"])
        self.assertEqual("CapacityRestriction", diagnostic["details"][0]["code"])

    def test_value_error_has_a_stable_fallback_code(self) -> None:
        diagnostic = provider_error(ValueError("Subnet is required."))

        self.assertEqual("ValueError", diagnostic["code"])
        self.assertEqual("Subnet is required.", diagnostic["message"])
        self.assertIsNone(diagnostic["request_id"])


class FakeAzureError(Exception):
    def __init__(self) -> None:
        super().__init__("formatted SDK error")
        self.status_code = 409
        self.response = SimpleNamespace(headers={
            "X-MS-REQUEST-ID": "request-123",
            "x-ms-correlation-request-id": "correlation-456",
            "x-ms-client-request-id": "client-789",
        })
        self.error = SimpleNamespace(
            code="SkuNotAvailable",
            message="The selected size is unavailable.",
            target="vmSize",
            details=[SimpleNamespace(
                code="CapacityRestriction",
                message="No capacity remains.",
                target="uksouth",
            )],
        )


if __name__ == "__main__":
    unittest.main()
