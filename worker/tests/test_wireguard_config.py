import unittest

from intelliconops_worker.wireguard_config import normalize_client_config


class WireGuardClientConfigTests(unittest.TestCase):
    def test_removes_interface_listen_port(self) -> None:
        config = """[Interface]
Address = 10.99.0.1/24
ListenPort = 51820
PrivateKey = secret

[Peer]
PublicKey = public
Endpoint = 192.0.2.10:51820
AllowedIPs = 10.0.0.0/16
"""

        normalized = normalize_client_config(config)

        self.assertNotIn("ListenPort", normalized)
        self.assertIn("Endpoint = 192.0.2.10:51820", normalized)

    def test_does_not_remove_an_unrelated_peer_setting(self) -> None:
        config = """[Interface]
Address = 10.99.0.1/24

[Peer]
ListenPortHint = 51820
"""

        self.assertIn("ListenPortHint = 51820", normalize_client_config(config))


if __name__ == "__main__":
    unittest.main()
