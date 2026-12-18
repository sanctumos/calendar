"""Import helper for smcp_plugin/calendar/cli.py (the plugin dir is named `calendar`, so load it by path)."""

from __future__ import annotations

import importlib.util
import sys
from pathlib import Path

CLI_PATH = Path(__file__).resolve().parents[2] / "smcp_plugin" / "calendar" / "cli.py"


def load_cli():
    if "calendar_smcp_cli" in sys.modules:
        return sys.modules["calendar_smcp_cli"]
    spec = importlib.util.spec_from_file_location("calendar_smcp_cli", CLI_PATH)
    mod = importlib.util.module_from_spec(spec)
    sys.modules["calendar_smcp_cli"] = mod
    spec.loader.exec_module(mod)
    return mod
