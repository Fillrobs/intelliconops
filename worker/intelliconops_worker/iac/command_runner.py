from __future__ import annotations

import os
import re
import subprocess
import time
from collections.abc import Callable, Mapping, Sequence
from dataclasses import dataclass
from datetime import datetime, timezone
from pathlib import Path


_ENVIRONMENT_NAME = re.compile(r"^[A-Z_][A-Z0-9_]*$")
_INHERITED_ENVIRONMENT = (
    "PATH",
    "HOME",
    "LANG",
    "LC_ALL",
    "SSL_CERT_FILE",
    "SSL_CERT_DIR",
    "HTTP_PROXY",
    "HTTPS_PROXY",
    "NO_PROXY",
    "http_proxy",
    "https_proxy",
    "no_proxy",
)


class CommandRunnerError(RuntimeError):
    """Raised when a command cannot be launched safely."""


@dataclass(frozen=True)
class CommandResult:
    command: tuple[str, ...]
    exit_code: int
    stdout: str
    stderr: str
    started_at: datetime
    finished_at: datetime
    duration_ms: int
    timed_out: bool = False
    cancelled: bool = False
    output_truncated: bool = False

    @property
    def succeeded(self) -> bool:
        return self.exit_code == 0 and not self.timed_out and not self.cancelled

    def as_dict(self) -> dict[str, object]:
        return {
            "command": list(self.command),
            "exit_code": self.exit_code,
            "stdout": self.stdout,
            "stderr": self.stderr,
            "started_at": self.started_at.isoformat(),
            "finished_at": self.finished_at.isoformat(),
            "duration_ms": self.duration_ms,
            "timed_out": self.timed_out,
            "cancelled": self.cancelled,
            "output_truncated": self.output_truncated,
        }


class CommandRunner:
    """Run one fixed executable without a shell and return redacted output."""

    def __init__(
        self,
        executable: str = "tofu",
        *,
        allowed_root: Path | None = None,
        default_timeout_seconds: int = 300,
        max_output_chars: int = 1_000_000,
    ) -> None:
        if not executable or "\x00" in executable:
            raise ValueError("A valid executable is required.")
        self.executable = executable
        self.allowed_root = allowed_root.resolve() if allowed_root else None
        self.default_timeout_seconds = default_timeout_seconds
        self.max_output_chars = max_output_chars

    def run(
        self,
        arguments: Sequence[str],
        *,
        cwd: Path,
        environment: Mapping[str, str] | None = None,
        sensitive_values: Sequence[str] = (),
        timeout_seconds: int | None = None,
        cancelled: Callable[[], bool] | None = None,
    ) -> CommandResult:
        working_directory = cwd.resolve(strict=True)
        if not working_directory.is_dir():
            raise CommandRunnerError(f"Command working directory is not a directory: {working_directory}")
        if self.allowed_root and not working_directory.is_relative_to(self.allowed_root):
            raise CommandRunnerError("Command working directory is outside the approved IaC root.")

        command = (self.executable, *self._validate_arguments(arguments))
        safe_environment = self._environment(environment or {})
        redactions = tuple(value for value in sensitive_values if value)
        safe_command = tuple(self._redact(value, redactions) for value in command)
        timeout = timeout_seconds or self.default_timeout_seconds
        if timeout < 1:
            raise ValueError("Command timeout must be at least one second.")

        started_at = datetime.now(timezone.utc)
        started_monotonic = time.monotonic()
        try:
            process = subprocess.Popen(
                command,
                cwd=working_directory,
                env=safe_environment,
                stdin=subprocess.DEVNULL,
                stdout=subprocess.PIPE,
                stderr=subprocess.PIPE,
                text=True,
                shell=False,
            )
        except OSError as exception:
            raise CommandRunnerError(f"Unable to launch {self.executable}: {exception}") from exception

        timed_out = False
        was_cancelled = False
        deadline = started_monotonic + timeout
        while True:
            try:
                stdout, stderr = process.communicate(timeout=0.1)
                break
            except subprocess.TimeoutExpired:
                if cancelled and cancelled():
                    was_cancelled = True
                    self._stop(process)
                    stdout, stderr = process.communicate()
                    break
                if time.monotonic() >= deadline:
                    timed_out = True
                    self._stop(process)
                    stdout, stderr = process.communicate()
                    break

        finished_at = datetime.now(timezone.utc)
        duration_ms = round((time.monotonic() - started_monotonic) * 1000)
        stdout, stdout_truncated = self._sanitize_output(stdout or "", redactions)
        stderr, stderr_truncated = self._sanitize_output(stderr or "", redactions)
        exit_code = process.returncode if process.returncode is not None else -1

        return CommandResult(
            command=safe_command,
            exit_code=exit_code,
            stdout=stdout,
            stderr=stderr,
            started_at=started_at,
            finished_at=finished_at,
            duration_ms=duration_ms,
            timed_out=timed_out,
            cancelled=was_cancelled,
            output_truncated=stdout_truncated or stderr_truncated,
        )

    @staticmethod
    def _validate_arguments(arguments: Sequence[str]) -> tuple[str, ...]:
        validated: list[str] = []
        for argument in arguments:
            if not isinstance(argument, str):
                raise TypeError("Command arguments must be strings.")
            if "\x00" in argument:
                raise ValueError("Command arguments cannot contain NUL bytes.")
            validated.append(argument)
        return tuple(validated)

    @staticmethod
    def _environment(additional: Mapping[str, str]) -> dict[str, str]:
        environment = {name: os.environ[name] for name in _INHERITED_ENVIRONMENT if name in os.environ}
        for name, value in additional.items():
            if not _ENVIRONMENT_NAME.fullmatch(name):
                raise ValueError(f"Invalid environment variable name: {name}")
            if not isinstance(value, str) or "\x00" in value:
                raise ValueError(f"Invalid environment value for {name}.")
            environment[name] = value
        return environment

    def _sanitize_output(self, output: str, sensitive_values: Sequence[str]) -> tuple[str, bool]:
        redacted = self._redact(output, sensitive_values)
        if len(redacted) <= self.max_output_chars:
            return redacted, False
        suffix = "\n[output truncated by IntelliconOps]"
        return redacted[: max(0, self.max_output_chars - len(suffix))] + suffix, True

    @staticmethod
    def _redact(value: str, sensitive_values: Sequence[str]) -> str:
        redacted = value
        for secret in sorted(set(sensitive_values), key=len, reverse=True):
            redacted = redacted.replace(secret, "[REDACTED]")
        return redacted

    @staticmethod
    def _stop(process: subprocess.Popen[str]) -> None:
        try:
            process.terminate()
        except ProcessLookupError:
            return
        try:
            process.wait(timeout=5)
        except subprocess.TimeoutExpired:
            try:
                process.kill()
            except ProcessLookupError:
                return
            process.wait(timeout=5)
