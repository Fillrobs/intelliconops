import asyncio
import json
import os
import pty
import unittest

from intelliconops_worker.ssh_console import (
    TERM_TYPE,
    PtyProcess,
    TerminalDimensions,
    build_ssh_command,
    get_pty_size,
    parse_client_event,
    set_pty_size,
    terminal_dimensions,
    terminal_environment,
)


class SshConsoleProtocolTest(unittest.TestCase):
    def test_ssh_command_preserves_existing_authentication_and_requests_a_pty(self) -> None:
        command = build_ssh_command("ubuntu", "10.0.0.8", "/keys/workload.pem")
        self.assertIn("-tt", command)
        self.assertEqual("/keys/workload.pem", command[command.index("-i") + 1])
        self.assertEqual("ubuntu@10.0.0.8", command[-1])
        self.assertIn("StrictHostKeyChecking=accept-new", command)

    def test_terminal_environment_advertises_xterm_256color(self) -> None:
        environment = terminal_environment({"PATH": "/usr/bin"})
        self.assertEqual(TERM_TYPE, environment["TERM"])
        self.assertEqual("truecolor", environment["COLORTERM"])

    def test_input_protocol_preserves_controls_ansi_keys_tabs_and_utf8(self) -> None:
        value = "café λ\x03\x04\x0c\t\x1b[A\x1b[B\x1b[2J"
        event = parse_client_event(text=json.dumps({"type": "input", "data": value}))
        self.assertEqual(value.encode("utf-8"), event.data)

    def test_resize_protocol_bounds_dimensions_and_raw_clients_remain_compatible(self) -> None:
        resized = parse_client_event(text=json.dumps({"type": "resize", "rows": 9999, "cols": 1}))
        raw = parse_client_event(text="clear\r")
        self.assertEqual(TerminalDimensions(rows=500, cols=2), resized.dimensions)
        self.assertEqual(b"clear\r", raw.data)
        self.assertIsNone(parse_client_event(text='{"type":"resize","rows":"bad","cols":80}'))

    def test_kernel_pty_dimensions_can_be_set_and_read(self) -> None:
        master_fd, slave_fd = pty.openpty()
        try:
            dimensions = terminal_dimensions(43, 137)
            set_pty_size(slave_fd, dimensions)
            self.assertEqual(dimensions, get_pty_size(master_fd))
        finally:
            os.close(master_fd)
            os.close(slave_fd)


class SshConsolePtyIntegrationTest(unittest.TestCase):
    def test_process_receives_term_initial_size_resize_input_and_preserves_ansi(self) -> None:
        async def exercise() -> bytes:
            session = await PtyProcess.spawn(
                [
                    "/bin/sh", "-c",
                    "printf 'TERM=%s\\n\\033[31mred\\033[0m\\n' \"$TERM\"; "
                    "stty size; IFS= read -r value; printf 'INPUT=%s\\n' \"$value\"; stty size",
                ],
                dimensions=TerminalDimensions(rows=31, cols=107),
                environment=terminal_environment(),
            )
            output = bytearray()
            try:
                while b"31 107" not in output:
                    output.extend(await asyncio.wait_for(session.read(), timeout=2))
                session.resize(TerminalDimensions(rows=46, cols=132))
                await session.write(b"browser-input\r")
                while True:
                    chunk = await asyncio.wait_for(session.read(), timeout=2)
                    if not chunk:
                        break
                    output.extend(chunk)
            finally:
                await session.close()
            return bytes(output)

        output = asyncio.run(exercise())
        self.assertIn(f"TERM={TERM_TYPE}".encode(), output)
        self.assertIn(b"\x1b[31mred\x1b[0m", output)
        self.assertIn(b"31 107", output)
        self.assertIn(b"INPUT=browser-input", output)
        self.assertIn(b"46 132", output)


if __name__ == "__main__":
    unittest.main()
