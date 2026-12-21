import ipaddress
import json
import os
import re
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.request
from pathlib import Path
from typing import Any

import yaml


class AutomationCancelledError(RuntimeError):
    pass


class AutomationConnectivityError(RuntimeError):
    pass


class TargetMissingError(RuntimeError):
    pass


_ALLOWED_MODULES = {
    "ansible.builtin.apt", "ansible.builtin.package", "ansible.builtin.service",
    "ansible.builtin.copy", "ansible.builtin.file", "ansible.builtin.lineinfile",
    "ansible.builtin.command", "ansible.builtin.service_facts", "ansible.builtin.wait_for",
    "ansible.builtin.stat", "ansible.builtin.assert", "ansible.builtin.package_facts",
    "ansible.builtin.setup", "ansible.builtin.set_fact",
    "community.docker.docker_container",
}
def validate_playbook_policy(playbook: str) -> None:
    """Reject modules and command forms outside the Day-2 execution contract."""
    try:
        documents = list(yaml.safe_load_all(playbook))
    except yaml.YAMLError as exception:
        raise ValueError(f"Ansible YAML is invalid: {exception}") from exception
    if not documents or any(not isinstance(document, list) for document in documents if document is not None):
        raise ValueError("The Day-2 playbook must contain a YAML list of plays.")

    for document in documents:
        for play in document or []:
            if not isinstance(play, dict) or play.get("hosts") in {"localhost", "127.0.0.1"}:
                raise ValueError("Day-2 playbooks must target the selected remote host.")
            if play.get("connection") == "local":
                raise ValueError("Local Ansible connections are forbidden for Day-2 operations.")
            for section in ("pre_tasks", "tasks", "post_tasks", "handlers"):
                _validate_tasks(play.get(section, []), section)


def _validate_tasks(tasks: Any, path: str) -> None:
    if tasks is None:
        return
    if not isinstance(tasks, list):
        raise ValueError(f"{path} must be a list.")
    for index, task in enumerate(tasks):
        if not isinstance(task, dict):
            raise ValueError(f"{path}[{index}] must be an object.")
        if task.get("delegate_to") in {"localhost", "127.0.0.1"}:
            raise ValueError("Delegation to the worker is forbidden.")
        modules = [key for key in task if key.startswith("ansible.") or key.startswith("community.")]
        if len(modules) != 1 or modules[0] not in _ALLOWED_MODULES:
            raise ValueError(f"{path}[{index}] must use exactly one approved fully-qualified module.")
        if modules[0] == "ansible.builtin.command":
            config = task[modules[0]]
            argv = config.get("argv") if isinstance(config, dict) else None
            if not isinstance(argv, list) or not argv or not all(isinstance(value, str) for value in argv):
                raise ValueError("Command tasks must use a literal argv list.")
            if not _approved_command_argv(argv):
                raise ValueError(f"Command binary '{Path(argv[0]).name}' is not approved.")
        if modules[0] == "ansible.builtin.set_fact":
            config = task[modules[0]]
            if not isinstance(config, dict) or set(config) != {"intellicon_outputs"}:
                raise ValueError("set_fact may define only the reserved intellicon_outputs object.")
            outputs = config["intellicon_outputs"]
            if not isinstance(outputs, dict) or len(outputs) > 50:
                raise ValueError("intellicon_outputs must be an object containing at most 50 declared values.")
            for key in outputs:
                if not isinstance(key, str) or re.fullmatch(r"[a-z][a-z0-9_]{0,63}", key) is None:
                    raise ValueError("intellicon_outputs names must use lowercase letters, digits, and underscores.")
                if re.search(r"password|passwd|token|secret|private.?key|credential|access.?key", key, re.IGNORECASE):
                    raise ValueError(f"intellicon_outputs name '{key}' appears sensitive and is not allowed.")


def _approved_command_argv(argv: list[str]) -> bool:
    binary, arguments = Path(argv[0]).name, argv[1:]
    if binary == "auditctl":
        # Runtime audit-rule inspection is read-only. Keep every mutating or
        # configuration-changing auditctl form outside the execution contract.
        return arguments == ["-l"]
    if binary == "cloud-init":
        return arguments == ["status", "--wait"]
    if binary == "df":
        return len(arguments) == 1 and arguments[0] in {"-h", "-i"}
    if binary == "free":
        return len(arguments) == 1 and arguments[0] in {"-m", "-h"}
    if binary == "uptime":
        return not arguments
    if binary == "vmstat":
        return arguments == ["1", "5"]
    if binary == "iostat":
        return arguments == ["-xz", "1", "3"]
    if binary == "ss":
        return len(arguments) == 1 and arguments[0] in {"-tulpen", "-s"}
    if binary == "ps":
        return arguments == ["aux"] or (
            len(arguments) == 2 and arguments[0] == "-eo"
            and re.fullmatch(r"[a-zA-Z0-9_,%:-]+", arguments[1]) is not None
        )
    if binary == "systemctl":
        return arguments in (["--failed", "--no-pager"], ["--failed", "--no-pager", "list-units"]) or (
            len(arguments) == 2 and arguments[0] == "is-active"
            and re.fullmatch(r"[a-zA-Z0-9_.@-]+", arguments[1]) is not None
        )
    if binary == "journalctl":
        return (
            len(arguments) == 5 and arguments[:4] == ["--no-pager", "-p", "warning", "-n"]
            and arguments[4].isdigit() and int(arguments[4]) <= 500
        )
    if binary == "test":
        return (
            len(arguments) == 2 and arguments[0] in {"-e", "-f", "-d"}
            and arguments[1].startswith("/") and ".." not in arguments[1]
            and not arguments[1].startswith(("/etc/shadow", "/etc/gshadow", "/root/.ssh", "/proc/", "/sys/", "/dev/"))
        )
    return False


def run_baseline(host: str) -> None:
    key_path = os.getenv("ANSIBLE_PRIVATE_KEY_FILE")
    if not key_path:
        raise ValueError("ANSIBLE_PRIVATE_KEY_FILE is required when run_ansible is enabled.")

    subprocess.run(
        [
            "ansible-playbook",
            "-i",
            f"{host},",
            "/workspace/ansible/playbooks/vm_baseline.yml",
            "--private-key",
            key_path,
            "--user",
            os.getenv("ANSIBLE_REMOTE_USER", "intelliconops"),
            "--extra-vars",
            f"intelliconops_target={host}",
        ],
        check=True,
        timeout=600,
    )


def _redact(output: str) -> str:
    output = re.sub(r"(?i)(password|token|secret)(\s*[=:]\s*)[^\s,]+", r"\1\2[REDACTED]", output)
    output = re.sub(r"/tmp/intelliconops-(?:validate|run)-[^/\s]+/playbook\.yml", "playbook.yml", output)
    return output[-20000:]


def validate_playbook(playbook: str) -> str:
    validate_playbook_policy(playbook)
    with tempfile.TemporaryDirectory(prefix="intelliconops-validate-") as workspace:
        playbook_path = Path(workspace) / "playbook.yml"
        playbook_path.write_text(playbook, encoding="utf-8")
        result = subprocess.run(
            ["ansible-playbook", "--syntax-check", "-i", "localhost,", str(playbook_path)],
            capture_output=True,
            check=False,
            text=True,
            timeout=30,
            env={**os.environ, "ANSIBLE_NOCOLOR": "1"},
        )
        output = _redact(f"{result.stdout}\n{result.stderr}".strip())
        if result.returncode != 0:
            raise ValueError(output or "Ansible syntax validation failed.")
        return "Ansible playbook syntax is valid."


def validate_automation_target(host: str, requires_ssh_key: bool) -> None:
    errors: list[str] = []
    try:
        private_target = ipaddress.ip_address(host).is_private
    except ValueError:
        private_target = False

    allow_private = os.getenv("AUTOMATION_ALLOW_PRIVATE_TARGETS", "false").lower() in {"1", "true", "yes", "on"}
    if private_target and not allow_private:
        errors.append(
            f"Private target {host} is not reachable by this worker configuration. "
            "Deploy the worker in or route it to the Azure VNet, then set AUTOMATION_ALLOW_PRIVATE_TARGETS=true."
        )

    if requires_ssh_key:
        key_path = os.getenv("ANSIBLE_PRIVATE_KEY_FILE")
        if not key_path:
            errors.append("ANSIBLE_PRIVATE_KEY_FILE is not configured for guest automation.")
        elif not Path(key_path).is_file():
            errors.append("The configured ANSIBLE_PRIVATE_KEY_FILE does not exist in the worker container.")

    if errors:
        raise AutomationConnectivityError(" ".join(errors))


def wait_for_guest(
    host: str,
    port: int,
    timeout: int,
    cancelled: Any | None = None,
    target_exists: Any | None = None,
) -> dict[str, Any]:
    deadline = time.monotonic() + timeout
    next_existence_check = 0.0
    last_error = "Guest did not become reachable."
    while time.monotonic() < deadline:
        if cancelled and cancelled():
            raise AutomationCancelledError("Guest readiness was cancelled by an operator.")
        if target_exists and time.monotonic() >= next_existence_check:
            if not target_exists():
                raise TargetMissingError("The Azure VM was deleted while IntelliconOps was waiting for guest readiness.")
            next_existence_check = time.monotonic() + 10
        try:
            with socket.create_connection((host, port), timeout=min(5, timeout)):
                return {"host": host, "port": port, "reachable": True}
        except OSError as exception:
            last_error = str(exception)
            for _ in range(4):
                if cancelled and cancelled():
                    raise AutomationCancelledError("Guest readiness was cancelled by an operator.")
                time.sleep(0.5)
    raise TimeoutError(last_error)


def run_playbook(
    host: str,
    remote_user: str,
    playbook: str,
    variables: dict[str, Any],
    timeout: int,
    known_host_key: str | None = None,
    cancelled: Any | None = None,
    private_key_path: str | None = None,
) -> dict[str, Any]:
    validate_playbook_policy(playbook)
    key_path = private_key_path or os.getenv("ANSIBLE_PRIVATE_KEY_FILE")
    if not key_path:
        raise ValueError("ANSIBLE_PRIVATE_KEY_FILE is required for Ansible workflow execution.")

    with tempfile.TemporaryDirectory(prefix="intelliconops-run-") as workspace:
        playbook_path = Path(workspace) / "playbook.yml"
        variables_path = Path(workspace) / "variables.json"
        known_hosts_path = Path(workspace) / "known_hosts"
        declared_outputs_path = Path(workspace) / "declared_outputs.json"
        playbook_path.write_text(playbook, encoding="utf-8")
        variables_path.write_text(json.dumps(variables), encoding="utf-8")
        if not known_host_key:
            # Non-Azure providers: accept the host key on first connection.
            # Traffic already flows over the encrypted WireGuard tunnel.
            ssh_common_args = "-o StrictHostKeyChecking=accept-new"
        else:
            known_hosts_path.write_text(f"{host} {known_host_key.strip()}\n", encoding="utf-8")
            known_hosts_path.chmod(0o600)
            ssh_common_args = f"-o UserKnownHostsFile={known_hosts_path} -o StrictHostKeyChecking=yes"
        command = [
            "ansible-playbook", "-i", f"{host},", str(playbook_path),
            "--private-key", key_path, "--user", remote_user,
            "--extra-vars", f"@{variables_path}",
            f"--ssh-common-args={ssh_common_args}",
        ]
        with tempfile.TemporaryFile(mode="w+", encoding="utf-8") as output_file:
            process = subprocess.Popen(
                command,
                stdout=output_file,
                stderr=subprocess.STDOUT,
                text=True,
                env={
                    **os.environ,
                    "ANSIBLE_NOCOLOR": "1",
                    "ANSIBLE_CALLBACKS_ENABLED": "intellicon_outputs",
                    "ANSIBLE_CALLBACK_WHITELIST": "intellicon_outputs",
                    "ANSIBLE_CALLBACK_PLUGINS": str(Path(__file__).with_name("callback_plugins")),
                    "INTELLICON_OUTPUTS_FILE": str(declared_outputs_path),
                },
            )
            deadline = time.monotonic() + timeout
            while process.poll() is None:
                if cancelled and cancelled():
                    process.terminate()
                    try:
                        process.wait(timeout=5)
                    except subprocess.TimeoutExpired:
                        process.kill()
                        process.wait()
                    raise AutomationCancelledError("Ansible execution was cancelled by an operator.")
                if time.monotonic() >= deadline:
                    process.terminate()
                    try:
                        process.wait(timeout=5)
                    except subprocess.TimeoutExpired:
                        process.kill()
                        process.wait()
                    raise subprocess.TimeoutExpired(command, timeout)
                time.sleep(0.25)

            output_file.seek(0)
            output = _redact(output_file.read().strip())
        if process.returncode != 0:
            raise RuntimeError(output or "Ansible execution failed.")
        return {
            "output": output,
            "changed": "changed=0" not in output,
            "declared_outputs": _load_declared_outputs(declared_outputs_path),
        }


def _load_declared_outputs(path: Path) -> dict[str, Any]:
    if not path.exists():
        return {}
    if path.stat().st_size > 65536:
        raise ValueError("Declared IntelliconOps outputs cannot exceed 64 KiB.")
    try:
        outputs = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError) as exception:
        raise ValueError("Declared IntelliconOps outputs must be valid JSON.") from exception
    if not isinstance(outputs, dict):
        raise ValueError("Declared IntelliconOps outputs must be a JSON object.")
    _validate_declared_output_value(outputs)

    return outputs


def _validate_declared_output_value(value: Any, depth: int = 0) -> None:
    if depth > 8:
        raise ValueError("Declared IntelliconOps outputs exceed the maximum nesting depth.")
    if value is None or isinstance(value, (str, int, float, bool)):
        return
    if isinstance(value, list):
        if len(value) > 1000:
            raise ValueError("Declared IntelliconOps output arrays cannot contain more than 1,000 items.")
        for item in value:
            _validate_declared_output_value(item, depth + 1)
        return
    if isinstance(value, dict):
        if len(value) > 1000:
            raise ValueError("Declared IntelliconOps output objects cannot contain more than 1,000 properties.")
        for key, item in value.items():
            if not isinstance(key, str) or len(key) > 128:
                raise ValueError("Declared IntelliconOps output names must be bounded strings.")
            _validate_declared_output_value(item, depth + 1)
        return
    raise ValueError("Declared IntelliconOps outputs contain an unsupported value type.")


def collect_vm_facts(
    host: str,
    remote_user: str,
    timeout: int,
    known_host_key: str | None = None,
    cancelled: Any | None = None,
    private_key_path: str | None = None,
) -> dict[str, Any]:
    """Gather and return only the bounded vm_facts/v1 projection."""
    key_path = private_key_path or os.getenv("ANSIBLE_PRIVATE_KEY_FILE")
    if not key_path:
        raise ValueError("ANSIBLE_PRIVATE_KEY_FILE is required for VM fact collection.")

    with tempfile.TemporaryDirectory(prefix="intelliconops-facts-") as workspace:
        tree_path = Path(workspace) / "tree"
        known_hosts_path = Path(workspace) / "known_hosts"
        if known_host_key:
            known_hosts_path.write_text(f"{host} {known_host_key.strip()}\n", encoding="utf-8")
            known_hosts_path.chmod(0o600)
            ssh_common_args = f"-o UserKnownHostsFile={known_hosts_path} -o StrictHostKeyChecking=yes"
        else:
            ssh_common_args = "-o StrictHostKeyChecking=accept-new"

        command = [
            "ansible", "all", "-i", f"{host},", "-m", "ansible.builtin.setup",
            "-a", "gather_subset=!all,min,hardware,network,virtual",
            "--tree", str(tree_path), "--private-key", key_path, "--user", remote_user,
            f"--ssh-common-args={ssh_common_args}",
        ]
        with tempfile.TemporaryFile(mode="w+", encoding="utf-8") as output_file:
            process = subprocess.Popen(
                command, stdout=output_file, stderr=subprocess.STDOUT, text=True,
                env={**os.environ, "ANSIBLE_NOCOLOR": "1"},
            )
            deadline = time.monotonic() + timeout
            while process.poll() is None:
                if cancelled and cancelled():
                    process.terminate()
                    try:
                        process.wait(timeout=5)
                    except subprocess.TimeoutExpired:
                        process.kill()
                        process.wait()
                    raise AutomationCancelledError("VM fact collection was cancelled by an operator.")
                if time.monotonic() >= deadline:
                    process.terminate()
                    try:
                        process.wait(timeout=5)
                    except subprocess.TimeoutExpired:
                        process.kill()
                        process.wait()
                    raise subprocess.TimeoutExpired(command, timeout)
                time.sleep(0.25)
            output_file.seek(0)
            output = _redact(output_file.read().strip())
        if process.returncode != 0:
            raise RuntimeError(output or "VM fact collection failed.")

        result_files = list(tree_path.glob("*"))
        if len(result_files) != 1:
            raise RuntimeError("VM fact collection returned an unexpected host result count.")
        result = json.loads(result_files[0].read_text(encoding="utf-8"))
        facts = result.get("ansible_facts") if isinstance(result, dict) else None
        if not isinstance(facts, dict):
            raise RuntimeError("VM fact collection returned no structured Ansible facts.")

        return _project_vm_facts(facts)


def _project_vm_facts(facts: dict[str, Any]) -> dict[str, Any]:
    """Reduce raw setup output to the explicit, bounded vm_facts/v1 schema."""
    def fact(name: str, default: Any = "") -> Any:
        return facts.get(name, facts.get(f"ansible_{name}", default))

    def bounded_strings(values: Any, maximum: int = 256) -> list[str]:
        if not isinstance(values, list):
            return []
        return [str(value)[:255] for value in values[:maximum] if isinstance(value, (str, int, float))]

    default_ipv4 = fact("default_ipv4", {})
    if not isinstance(default_ipv4, dict):
        default_ipv4 = {}
    default_ipv4 = {
        key: default_ipv4.get(key)
        for key in ("address", "interface", "gateway", "network", "netmask", "prefix", "type")
        if isinstance(default_ipv4.get(key), (str, int, float, bool))
    }

    mounts = []
    raw_mounts = fact("mounts", [])
    for mount in raw_mounts if isinstance(raw_mounts, list) else []:
        if not isinstance(mount, dict) or len(mounts) >= 256:
            continue
        mounts.append({
            key: mount.get(key)
            for key in ("device", "mount", "fstype", "size_total", "size_available", "options")
            if isinstance(mount.get(key), (str, int, float, bool))
        })

    distribution = str(fact("distribution", ""))[:255]
    distribution_version = str(fact("distribution_version", ""))[:255]
    return {
        "hostname": str(fact("hostname", ""))[:255],
        "fqdn": str(fact("fqdn", ""))[:255],
        "operating_system": f"{distribution} {distribution_version}".strip(),
        "kernel": str(fact("kernel", ""))[:255],
        "architecture": str(fact("architecture", ""))[:255],
        "vcpus": int(fact("processor_vcpus", fact("processor_count", 0)) or 0),
        "memory_mb": int(fact("memtotal_mb", 0) or 0),
        "default_ipv4": default_ipv4,
        "all_ipv4_addresses": bounded_strings(fact("all_ipv4_addresses", [])),
        "interfaces": bounded_strings(fact("interfaces", [])),
        "mounts": mounts,
        "virtualization_type": str(fact("virtualization_type", ""))[:255],
        "virtualization_role": str(fact("virtualization_role", ""))[:255],
    }


def check_http(
    host: str,
    path: str,
    port: int,
    expected_status: int,
    timeout: int,
    expected_content: str | None = None,
    cancelled: Any | None = None,
) -> dict[str, Any]:
    if cancelled and cancelled():
        raise AutomationCancelledError("Health check was cancelled by an operator.")
    url = f"http://{host}:{port}{path}"
    try:
        with urllib.request.urlopen(url, timeout=min(timeout, 30)) as response:
            status = response.status
            body = response.read(2048).decode("utf-8", errors="replace")
    except urllib.error.HTTPError as exception:
        status = exception.code
        body = exception.read(2048).decode("utf-8", errors="replace")
    if cancelled and cancelled():
        raise AutomationCancelledError("Health check was cancelled by an operator.")
    if status != expected_status:
        raise RuntimeError(f"Health check returned HTTP {status}; expected {expected_status}.")
    if expected_content is not None and expected_content not in body:
        raise RuntimeError("Health check response did not contain the expected content.")
    return {
        "url": url,
        "status": status,
        "http_status": status,
        "content_confirmed": expected_content is None or expected_content in body,
        "body_preview": _redact(body[:500]),
    }
