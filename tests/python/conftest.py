"""Shared fixtures: an ephemeral `php -S` Sanctum Calendar server backed by a temp SQLite DB."""

from __future__ import annotations

import json
import os
import shutil
import socket
import subprocess
import sys
import tempfile
import time
from dataclasses import dataclass
from datetime import datetime, timedelta, timezone
from pathlib import Path
from typing import Dict, Iterator

import pytest
import requests

REPO_ROOT = Path(__file__).resolve().parents[2]
PLUGIN_DIR = REPO_ROOT / "smcp_plugin" / "calendar"
for _p in (str(REPO_ROOT), str(PLUGIN_DIR)):
    if _p not in sys.path:
        sys.path.insert(0, _p)

from calendar_sdk import CalendarClient  # noqa: E402

ADMIN_USERNAME = "admin"
ADMIN_EMAIL = "admin@example.test"
ADMIN_PASSWORD = "correct-horse-battery"


@dataclass
class PhpServer:
    base_url: str
    admin_key: str
    admin_id: int
    env: Dict[str, str]
    workdir: Path


def _free_port() -> int:
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as s:
        s.bind(("127.0.0.1", 0))
        return s.getsockname()[1]


_MINT_KEY = r"""
require_once %(root)r . '/public/includes/database.php';
require_once %(root)r . '/public/includes/auth.php';
$u = calGetDb()->query("SELECT id FROM users WHERE username = 'admin'")->fetchColumn();
$k = calCreateApiKey((int)$u, 'pytest', []);
echo json_encode(['id' => (int)$u, 'key' => $k['api_key'] ?? $k['key'] ?? null]);
"""


@pytest.fixture(scope="session")
def php_server() -> Iterator[PhpServer]:
    workdir = Path(tempfile.mkdtemp(prefix="sanctum-cal-pytest-"))
    env = dict(os.environ)
    env["CALENDAR_DB_PATH"] = str(workdir / "db" / "calendar.db")
    env["CALENDAR_CRYPTO_KEY"] = "pytest-crypto-key"
    proc = None
    log = None
    try:
        subprocess.run(
            ["php", str(REPO_ROOT / "tools" / "bootstrap-admin.php"), f"--username={ADMIN_USERNAME}",
             f"--email={ADMIN_EMAIL}", f"--password={ADMIN_PASSWORD}"],
            env=env, check=True, capture_output=True, timeout=60,
        )
        minted = subprocess.run(
            ["php", "-r", _MINT_KEY % {"root": str(REPO_ROOT)}],
            env=env, check=True, capture_output=True, timeout=60, text=True,
        )
        info = json.loads(minted.stdout.strip().splitlines()[-1])
        assert info["key"], minted.stdout

        port = _free_port()
        log = open(workdir / "php-server.log", "wb")
        proc = subprocess.Popen(
            ["php", "-S", f"127.0.0.1:{port}", "-t", str(REPO_ROOT / "public")],
            env=env, stdout=log, stderr=subprocess.STDOUT, cwd=str(workdir),
        )
        base = f"http://127.0.0.1:{port}"
        deadline = time.time() + 20
        while True:
            if proc.poll() is not None:
                raise RuntimeError("php -S exited early: " + (workdir / "php-server.log").read_text())
            try:
                if requests.get(base + "/api/health.php", timeout=2).status_code == 200:
                    break
            except requests.RequestException:
                pass
            if time.time() > deadline:
                raise RuntimeError("php -S did not become ready")
            time.sleep(0.1)
        yield PhpServer(base_url=base, admin_key=info["key"], admin_id=info["id"], env=env, workdir=workdir)
    finally:
        if proc is not None:
            proc.terminate()
            try:
                proc.wait(timeout=5)
            except subprocess.TimeoutExpired:
                proc.kill()
                proc.wait(timeout=5)
        if log is not None:
            log.close()
        shutil.rmtree(workdir, ignore_errors=True)


@pytest.fixture(scope="session")
def admin(php_server: PhpServer) -> CalendarClient:
    return CalendarClient(api_key=php_server.admin_key, base_url=php_server.base_url)


@pytest.fixture(scope="session")
def anon(php_server: PhpServer) -> CalendarClient:
    return CalendarClient(base_url=php_server.base_url)


@pytest.fixture(scope="session")
def agent(php_server: PhpServer, admin: CalendarClient):
    """(client, user_id) for an agent account with its own API key."""
    created = admin.create_user("pytest-agent", "pytest-agent@example.test", account_type="agent")
    uid = created["user"]["id"]
    key = admin.create_api_key("agent key", user_id=uid)["api_key"]["api_key"]
    return CalendarClient(api_key=key, base_url=php_server.base_url), uid


@pytest.fixture(scope="session")
def calendar_id(admin: CalendarClient) -> int:
    return admin.list_calendars()["calendars"][0]["id"]


def future(days: int, hour: int = 15, minute: int = 0) -> str:
    """A UTC instant `days` from now on the next Wednesday on/after that offset (inside Mon-Fri 9-17 Chicago hours)."""
    d = datetime.now(timezone.utc).replace(hour=hour, minute=minute, second=0, microsecond=0) + timedelta(days=days)
    while d.weekday() != 2:
        d += timedelta(days=1)
    return d.strftime("%Y-%m-%dT%H:%M:%SZ")


def plus(iso: str, minutes: int) -> str:
    d = datetime.strptime(iso, "%Y-%m-%dT%H:%M:%SZ") + timedelta(minutes=minutes)
    return d.strftime("%Y-%m-%dT%H:%M:%SZ")
