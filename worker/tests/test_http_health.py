import unittest
from unittest.mock import MagicMock, patch

from intelliconops_worker.ansible import check_http


class HttpHealthCheckTests(unittest.TestCase):
    @staticmethod
    def response(body: str, status: int = 200) -> MagicMock:
        response = MagicMock()
        response.status = status
        response.read.return_value = body.encode()
        response.__enter__.return_value = response
        return response

    @patch("urllib.request.urlopen")
    def test_expected_content_must_be_present(self, urlopen: MagicMock) -> None:
        urlopen.return_value = self.response("<h1>Original title</h1>")

        with self.assertRaisesRegex(RuntimeError, "expected content"):
            check_http("10.0.0.7", "/", 80, 200, 30, "tweaked title")

    @patch("urllib.request.urlopen")
    def test_expected_content_passes_when_present(self, urlopen: MagicMock) -> None:
        urlopen.return_value = self.response("<h1>tweaked title</h1>")

        result = check_http("10.0.0.7", "/", 80, 200, 30, "tweaked title")

        self.assertEqual(200, result["status"])
        self.assertEqual(200, result["http_status"])
        self.assertTrue(result["content_confirmed"])


if __name__ == "__main__":
    unittest.main()
