import threading
import unittest
from pathlib import Path
from tempfile import TemporaryDirectory
from unittest.mock import patch

from intelliconops_worker.ansible import (
    _load_declared_outputs,
    _project_vm_facts,
    AutomationCancelledError,
    AutomationConnectivityError,
    TargetMissingError,
    run_playbook,
    validate_playbook_policy,
    validate_automation_target,
    wait_for_guest,
)
from intelliconops_worker.providers.azure import AzureProvider
from intelliconops_worker.callback_plugins.intellicon_outputs import CallbackModule


class AutomationSafetyTest(unittest.TestCase):
    def test_callback_captures_only_the_reserved_output_fact(self):
        with TemporaryDirectory() as directory:
            path = Path(directory) / "outputs.json"
            callback = CallbackModule()
            result = type("Result", (), {"_result": {"ansible_facts": {
                "intellicon_outputs": {"hostname": "web-01"},
                "unrelated_fact": "not-exported",
            }}})()
            with patch.dict("os.environ", {"INTELLICON_OUTPUTS_FILE": str(path)}):
                callback.v2_runner_on_ok(result)

            self.assertEqual({"hostname": "web-01"}, _load_declared_outputs(path))

    def test_declared_ansible_outputs_are_loaded_as_a_bounded_json_object(self):
        with TemporaryDirectory() as directory:
            path = Path(directory) / "outputs.json"
            path.write_text('{"hostname":"web-01","changed":true}', encoding="utf-8")
            self.assertEqual(
                {"hostname": "web-01", "changed": True},
                _load_declared_outputs(path),
            )

            path.write_text('["not", "an", "object"]', encoding="utf-8")
            with self.assertRaisesRegex(ValueError, "JSON object"):
                _load_declared_outputs(path)

    def test_declared_ansible_outputs_are_size_limited(self):
        with TemporaryDirectory() as directory:
            path = Path(directory) / "outputs.json"
            path.write_text('{"value":"' + ('x' * 65536) + '"}', encoding="utf-8")
            with self.assertRaisesRegex(ValueError, "64 KiB"):
                _load_declared_outputs(path)

    def test_vm_fact_projection_is_allowlisted_and_bounded(self):
        projected = _project_vm_facts({
            "ansible_hostname": "example-vm",
            "ansible_fqdn": "example-vm.internal",
            "ansible_distribution": "Ubuntu",
            "ansible_distribution_version": "24.04",
            "ansible_processor_vcpus": 4,
            "ansible_memtotal_mb": 8192,
            "ansible_default_ipv4": {"address": "10.0.0.8", "interface": "eth0", "password": "must-not-pass"},
            "ansible_mounts": [{"device": "/dev/sda1", "mount": "/", "fstype": "ext4", "uuid": "not-exported"}],
            "environment": {"TOKEN": "secret"},
            "custom_secret": "not-exported",
        })

        self.assertEqual(4, projected["vcpus"])
        self.assertEqual("Ubuntu 24.04", projected["operating_system"])
        self.assertNotIn("password", projected["default_ipv4"])
        self.assertNotIn("uuid", projected["mounts"][0])
        self.assertNotIn("environment", projected)
        self.assertNotIn("custom_secret", projected)

    def test_day2_policy_rejects_shell_and_unapproved_command_binaries(self):
        with self.assertRaisesRegex(ValueError, "approved fully-qualified module"):
            validate_playbook_policy("""---
- hosts: all
  tasks:
    - name: unsafe
      ansible.builtin.shell: rm -rf /tmp/example
""")

        with self.assertRaisesRegex(ValueError, "not approved"):
            validate_playbook_policy("""---
- hosts: all
  tasks:
    - name: unsafe command
      ansible.builtin.command:
        argv: [\"rm\", \"-rf\", \"/tmp/example\"]
""")

        with self.assertRaisesRegex(ValueError, "not approved"):
            validate_playbook_policy("""---
- hosts: all
  tasks:
    - name: disguised mutation
      ansible.builtin.command:
        argv: [\"systemctl\", \"stop\", \"ssh\"]
""")

    def test_day2_policy_accepts_idempotent_modules_and_read_only_argv(self):
        validate_playbook_policy("""---
- hosts: all
  become: true
  tasks:
    - name: install package
      ansible.builtin.apt:
        name: nginx
        state: present
    - name: inspect disk
      ansible.builtin.command:
        argv: [\"df\", \"-h\"]
      changed_when: false
""")

    def test_day2_policy_allows_only_read_only_audit_rule_listing(self):
        validate_playbook_policy("""---
- hosts: all
  become: true
  tasks:
    - name: Inspect active audit rules
      ansible.builtin.command:
        argv: ["auditctl", "-l"]
      changed_when: false
""")

        for arguments in (["auditctl", "-s"], ["auditctl", "-e", "0"], ["auditctl", "-D"]):
            with self.subTest(arguments=arguments):
                playbook = """---
- hosts: all
  become: true
  tasks:
    - name: Reject non-listing auditctl operation
      ansible.builtin.command:
        argv: %s
      changed_when: false
""" % arguments
                with self.assertRaisesRegex(ValueError, "not approved"):
                    validate_playbook_policy(playbook)

        with self.assertRaisesRegex(ValueError, "literal argv"):
            validate_playbook_policy("""---
- hosts: all
  become: true
  tasks:
    - name: Reject scalar auditctl command
      ansible.builtin.command: auditctl -l
      changed_when: false
""")

    def test_day2_policy_accepts_fact_collection_and_safe_file_test(self):
        validate_playbook_policy("""---
- hosts: all
  tasks:
    - name: collect facts
      ansible.builtin.setup:
        gather_subset: [min, hardware, network, virtual]
    - name: verify output
      ansible.builtin.command:
        argv: ["test", "-f", "/tmp/vm_stats.json"]
      changed_when: false
""")

        with self.assertRaisesRegex(ValueError, "not approved"):
            validate_playbook_policy("""---
- hosts: all
  tasks:
    - name: unsafe expression
      ansible.builtin.command:
        argv: ["test", "!", "-f", "/tmp/vm_stats.json"]
""")

    def test_policy_allows_only_the_reserved_structured_output_fact(self):
        validate_playbook_policy("""---
- hosts: all
  tasks:
    - name: Publish stable outputs
      ansible.builtin.set_fact:
        intellicon_outputs:
          hostname: "{{ ansible_hostname }}"
          package_manager: apt
""")

        with self.assertRaisesRegex(ValueError, "only the reserved"):
            validate_playbook_policy("""---
- hosts: all
  tasks:
    - name: Set an arbitrary fact
      ansible.builtin.set_fact:
        arbitrary_fact: unsafe
""")

        with self.assertRaisesRegex(ValueError, "appears sensitive"):
            validate_playbook_policy("""---
- hosts: all
  tasks:
    - name: Publish a secret
      ansible.builtin.set_fact:
        intellicon_outputs:
          api_token: unsafe
""")

    @patch.dict("os.environ", {}, clear=True)
    def test_private_target_requires_explicit_worker_network_configuration(self):
        with self.assertRaisesRegex(AutomationConnectivityError, "Private target 10.0.0.5"):
            validate_automation_target("10.0.0.5", False)

    @patch.dict("os.environ", {"AUTOMATION_ALLOW_PRIVATE_TARGETS": "true"}, clear=True)
    def test_ansible_target_requires_an_existing_private_key(self):
        with self.assertRaisesRegex(AutomationConnectivityError, "ANSIBLE_PRIVATE_KEY_FILE is not configured"):
            validate_automation_target("10.0.0.5", True)

        with TemporaryDirectory() as directory:
            with patch.dict("os.environ", {"ANSIBLE_PRIVATE_KEY_FILE": str(Path(directory) / "missing-key")}):
                with self.assertRaisesRegex(AutomationConnectivityError, "does not exist"):
                    validate_automation_target("10.0.0.5", True)

    def test_guest_wait_stops_when_job_is_cancelled(self):
        cancelled = threading.Event()
        cancelled.set()

        with self.assertRaisesRegex(AutomationCancelledError, "cancelled by an operator"):
            wait_for_guest("127.0.0.1", 22, 10, cancelled=cancelled.is_set)

    def test_guest_wait_fails_when_azure_vm_disappears(self):
        with self.assertRaisesRegex(TargetMissingError, "deleted"):
            wait_for_guest("127.0.0.1", 22, 10, target_exists=lambda: False)

    def test_cancellation_terminates_an_active_ansible_process(self):
        class RunningProcess:
            returncode = None
            terminated = False

            def poll(self):
                return None

            def terminate(self):
                self.terminated = True

            def wait(self, timeout=None):
                self.returncode = -15
                return self.returncode

        process = RunningProcess()
        with TemporaryDirectory() as directory:
            key = Path(directory) / "id_test"
            key.write_text("test")
            with (
                patch.dict("os.environ", {"ANSIBLE_PRIVATE_KEY_FILE": str(key)}),
                patch("subprocess.Popen", return_value=process),
            ):
                with self.assertRaisesRegex(AutomationCancelledError, "Ansible execution was cancelled"):
                    run_playbook(
                        "192.0.2.1", "ubuntu", "---\n- hosts: all", {}, 30,
                        known_host_key="ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAITestHostKey",
                        cancelled=lambda: True,
                    )

        self.assertTrue(process.terminated)

    def test_ansible_host_key_verification_modes(self):
        class CompletedProcess:
            returncode = 0

            def poll(self):
                return 0

            def wait(self, timeout=None):
                return 0

        with TemporaryDirectory() as directory:
            key = Path(directory) / "id_test"
            key.write_text("test")

            # Without an enrolled host key, first-connection acceptance is used
            # (traffic already flows over the encrypted WireGuard tunnel).
            with (
                patch.dict("os.environ", {"ANSIBLE_PRIVATE_KEY_FILE": str(key)}),
                patch("subprocess.Popen", return_value=CompletedProcess()) as popen,
            ):
                run_playbook("192.0.2.1", "ubuntu", "---\n- hosts: all", {}, 30)
            command = popen.call_args[0][0]
            environment = popen.call_args.kwargs["env"]
            ssh_args = " ".join(command)
            self.assertNotIn("--ssh-common-args", command)
            self.assertTrue(any(value.startswith("--ssh-common-args=-o ") for value in command))
            self.assertIn("StrictHostKeyChecking=accept-new", ssh_args)
            self.assertEqual("intellicon_outputs", environment["ANSIBLE_CALLBACKS_ENABLED"])
            self.assertTrue(environment["INTELLICON_OUTPUTS_FILE"].endswith("declared_outputs.json"))

            # With an enrolled host key, strict verification against a pinned
            # known_hosts file is used.
            with (
                patch.dict("os.environ", {"ANSIBLE_PRIVATE_KEY_FILE": str(key)}),
                patch("subprocess.Popen", return_value=CompletedProcess()) as popen,
            ):
                run_playbook(
                    "192.0.2.1", "ubuntu", "---\n- hosts: all", {}, 30,
                    known_host_key="ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAITestHostKey",
                )
            command = popen.call_args[0][0]
            ssh_args = " ".join(command)
            self.assertNotIn("--ssh-common-args", command)
            self.assertTrue(any(value.startswith("--ssh-common-args=-o ") for value in command))
            self.assertIn("StrictHostKeyChecking=yes", ssh_args)
            self.assertIn("UserKnownHostsFile=", ssh_args)

    def test_azure_host_key_is_enrolled_through_run_command(self):
        class Poller:
            def result(self):
                return type("Result", (), {
                    "value": [type("Value", (), {
                        "message": "Enable succeeded:\n[stdout]\nssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAITestHostKey root@test\n[stderr]"
                    })()]
                })()

        class VirtualMachines:
            def begin_run_command(self, resource_group, vm_name, payload):
                self.call = (resource_group, vm_name, payload)
                return Poller()

        provider = AzureProvider.__new__(AzureProvider)
        provider.compute = type("Compute", (), {"virtual_machines": VirtualMachines()})()

        key = provider.ssh_host_public_key("rg-test", "vm-test")

        self.assertEqual("ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAITestHostKey", key)


if __name__ == "__main__":
    unittest.main()
