"""PTY transport primitives for the browser SSH console.

OpenSSH must itself run inside a local pseudo-terminal.  Passing ``-tt`` while
connecting its standard streams to pipes requests a remote PTY, but leaves the
client without a terminal type, usable dimensions, or a SIGWINCH resize path.
"""

from __future__ import annotations

import asyncio
import errno
import fcntl
import json
import os
import pty
import signal
import struct
import termios
from dataclasses import dataclass
from typing import Mapping, Sequence


TERM_TYPE = "xterm-256color"
DEFAULT_ROWS = 24
DEFAULT_COLS = 80
MIN_ROWS = 2
MAX_ROWS = 500
MIN_COLS = 2
MAX_COLS = 1000


@dataclass(frozen=True)
class TerminalDimensions:
    rows: int
    cols: int


@dataclass(frozen=True)
class ClientEvent:
    kind: str
    data: bytes = b""
    dimensions: TerminalDimensions | None = None


def terminal_dimensions(rows: object, cols: object) -> TerminalDimensions:
    try:
        parsed_rows = int(rows)
        parsed_cols = int(cols)
    except (TypeError, ValueError, OverflowError) as exc:
        raise ValueError("terminal rows and columns must be integers") from exc
    return TerminalDimensions(
        rows=max(MIN_ROWS, min(MAX_ROWS, parsed_rows)),
        cols=max(MIN_COLS, min(MAX_COLS, parsed_cols)),
    )


def set_pty_size(fd: int, dimensions: TerminalDimensions) -> None:
    packed = struct.pack("HHHH", dimensions.rows, dimensions.cols, 0, 0)
    fcntl.ioctl(fd, termios.TIOCSWINSZ, packed)


def get_pty_size(fd: int) -> TerminalDimensions:
    packed = fcntl.ioctl(fd, termios.TIOCGWINSZ, struct.pack("HHHH", 0, 0, 0, 0))
    rows, cols, _, _ = struct.unpack("HHHH", packed)
    return TerminalDimensions(rows=rows, cols=cols)


def terminal_environment(base: Mapping[str, str] | None = None) -> dict[str, str]:
    environment = dict(os.environ if base is None else base)
    environment["TERM"] = TERM_TYPE
    environment.setdefault("COLORTERM", "truecolor")
    return environment


def build_ssh_command(user: str, host: str, private_key: str) -> list[str]:
    return [
        "ssh", "-tt", "-i", private_key,
        "-o", "StrictHostKeyChecking=accept-new",
        "-o", "UserKnownHostsFile=/dev/null",
        f"{user}@{host}",
    ]


def parse_client_event(*, text: str | None = None, data: bytes | None = None) -> ClientEvent | None:
    if data is not None:
        return ClientEvent(kind="input", data=data)
    if text is None:
        return None
    try:
        payload = json.loads(text)
    except json.JSONDecodeError:
        return ClientEvent(kind="input", data=text.encode("utf-8"))
    if not isinstance(payload, dict):
        return ClientEvent(kind="input", data=text.encode("utf-8"))
    if payload.get("type") == "input" and isinstance(payload.get("data"), str):
        return ClientEvent(kind="input", data=payload["data"].encode("utf-8"))
    if payload.get("type") == "resize":
        try:
            dimensions = terminal_dimensions(payload.get("rows"), payload.get("cols"))
        except ValueError:
            return None
        return ClientEvent(kind="resize", dimensions=dimensions)
    return None


async def _wait_for_fd(fd: int, *, writable: bool) -> None:
    loop = asyncio.get_running_loop()
    ready = loop.create_future()

    def mark_ready() -> None:
        if not ready.done():
            ready.set_result(None)

    register = loop.add_writer if writable else loop.add_reader
    unregister = loop.remove_writer if writable else loop.remove_reader
    register(fd, mark_ready)
    try:
        await ready
    finally:
        unregister(fd)


class PtyProcess:
    def __init__(self, process: asyncio.subprocess.Process, master_fd: int):
        self.process = process
        self.master_fd = master_fd
        self._closed = False

    @classmethod
    async def spawn(
        cls,
        command: Sequence[str],
        *,
        dimensions: TerminalDimensions,
        environment: Mapping[str, str] | None = None,
    ) -> "PtyProcess":
        master_fd, slave_fd = pty.openpty()
        try:
            set_pty_size(slave_fd, dimensions)
            process = await asyncio.create_subprocess_exec(
                *command,
                stdin=slave_fd,
                stdout=slave_fd,
                stderr=slave_fd,
                env=dict(environment) if environment is not None else None,
                start_new_session=True,
            )
        except BaseException:
            os.close(master_fd)
            raise
        finally:
            os.close(slave_fd)
        os.set_blocking(master_fd, False)
        return cls(process, master_fd)

    async def read(self, size: int = 4096) -> bytes:
        while not self._closed:
            try:
                return os.read(self.master_fd, size)
            except BlockingIOError:
                await _wait_for_fd(self.master_fd, writable=False)
            except OSError as exc:
                if exc.errno in (errno.EIO, errno.EBADF):
                    return b""
                raise
        return b""

    async def write(self, data: bytes) -> None:
        remaining = memoryview(data)
        while remaining and not self._closed:
            try:
                written = os.write(self.master_fd, remaining)
                remaining = remaining[written:]
            except BlockingIOError:
                await _wait_for_fd(self.master_fd, writable=True)
            except OSError as exc:
                if exc.errno in (errno.EIO, errno.EBADF):
                    return
                raise

    def resize(self, dimensions: TerminalDimensions) -> None:
        if self._closed:
            return
        set_pty_size(self.master_fd, dimensions)
        if self.process.returncode is None:
            try:
                os.kill(self.process.pid, signal.SIGWINCH)
            except ProcessLookupError:
                pass

    async def close(self) -> None:
        if self._closed:
            return
        self._closed = True
        if self.process.returncode is None:
            try:
                self.process.terminate()
            except ProcessLookupError:
                pass
            try:
                await asyncio.wait_for(self.process.wait(), timeout=3)
            except asyncio.TimeoutError:
                try:
                    self.process.kill()
                except ProcessLookupError:
                    pass
                await self.process.wait()
        try:
            os.close(self.master_fd)
        except OSError:
            pass
