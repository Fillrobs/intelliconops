"""Capture the reserved intellicon_outputs fact without parsing stdout."""

import json
import os
from pathlib import Path

from ansible.plugins.callback import CallbackBase


class CallbackModule(CallbackBase):
    CALLBACK_VERSION = 2.0
    CALLBACK_TYPE = "aggregate"
    CALLBACK_NAME = "intellicon_outputs"
    CALLBACK_NEEDS_ENABLED = True

    def v2_runner_on_ok(self, result, **kwargs):
        facts = result._result.get("ansible_facts", {})
        outputs = facts.get("intellicon_outputs") if isinstance(facts, dict) else None
        output_path = os.getenv("INTELLICON_OUTPUTS_FILE")
        if not isinstance(outputs, dict) or not output_path:
            return

        path = Path(output_path)
        existing = {}
        if path.exists():
            try:
                existing = json.loads(path.read_text(encoding="utf-8"))
            except (OSError, ValueError):
                existing = {}
        if not isinstance(existing, dict):
            existing = {}
        existing.update(outputs)
        temporary = path.with_suffix(".tmp")
        temporary.write_text(json.dumps(existing, ensure_ascii=False, default=str), encoding="utf-8")
        temporary.replace(path)
