#!/usr/bin/env python3
"""
Sanctum Calendar v1 — Cross-Skin Playwright Functional & Visual E2E Smoke.

Run:
  /root/projects/sanctum-tasks/.venv/bin/python tools/design-smoke/verify.py [--out /tmp/sanctum-calendar-smoke]

Starts an ephemeral `php -S 127.0.0.1:<free_port> -t public` child process against a
fresh temporary SQLite database and tears it down in `finally` (never leaves a listener).
"""

from __future__ import annotations

import argparse
import http.cookiejar
import json
import os
import socket
import sqlite3
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request
from datetime import datetime, timedelta, timezone
from pathlib import Path
from typing import Any, Dict, List, Optional

from playwright.sync_api import sync_playwright

REPO_ROOT = Path(__file__).resolve().parents[2]
SKINS = ("hey", "ledger", "brutalist", "obsidian")


def _seed_calendar_days() -> tuple[str, str]:
    """Return (Wednesday, Tuesday) at least a week ahead so holds stay future and mid-week."""
    today = datetime.now(timezone.utc).date()
    days_until_wed = (2 - today.weekday()) % 7  # Wednesday == 2
    if days_until_wed < 7:
        days_until_wed += 7
    main = today + timedelta(days=days_until_wed)
    prev = main - timedelta(days=1)
    return main.isoformat(), prev.isoformat()


SEED_DAY, SEED_PREV_DAY = _seed_calendar_days()


def _req_json(
    opener: urllib.request.OpenerDirector,
    url: str,
    body: Optional[Dict[str, Any]] = None,
    headers: Optional[Dict[str, str]] = None,
) -> Dict[str, Any]:
    hdr = {"Content-Type": "application/json"}
    if headers:
        hdr.update(headers)
    data = json.dumps(body).encode("utf-8") if body is not None else None
    req = urllib.request.Request(
        url,
        data=data,
        headers=hdr,
        method="POST" if data is not None else "GET",
    )
    try:
        with opener.open(req, timeout=10) as resp:
            return json.loads(resp.read().decode("utf-8"))
    except urllib.error.HTTPError as exc:
        raise RuntimeError(f"{url} -> HTTP {exc.code}: {exc.read().decode('utf-8', 'replace')}") from exc


def _free_port() -> int:
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as s:
        s.bind(("127.0.0.1", 0))
        return int(s.getsockname()[1])


def _seed(base: str, db_path: Path, opener: urllib.request.OpenerDirector) -> Dict[str, Any]:
    _req_json(opener, f"{base}/api/session-login.php", {"username": "mark", "password": "SecretPass123!"})
    me = _req_json(opener, f"{base}/api/session-me.php")
    csrf = me["csrf_token"]
    kr = _req_json(opener, f"{base}/api/create-api-key.php", {"name": "smoke-admin"}, {"X-CSRF-Token": csrf})
    admin_key = kr["api_key"]["api_key"]
    hdr = {"X-API-Key": admin_key}

    cals = _req_json(opener, f"{base}/api/list-calendars.php", headers=hdr)["calendars"]
    primary = cals[0]
    work = _req_json(
        opener,
        f"{base}/api/create-calendar.php",
        {"name": "Client Calls", "color": "ev-2", "timezone": "America/Chicago"},
        hdr,
    )["calendar"]

    # Confirmed events on SEED_PREV_DAY / SEED_DAY (always in the future)
    for ev in [
        {
            "calendar_id": primary["id"],
            "title": "Product Standup",
            "start_utc": f"{SEED_DAY}T15:00:00Z",
            "end_utc": f"{SEED_DAY}T15:45:00Z",
            "event_timezone": "America/Chicago",
            "location": "Sanctum Meet",
            "description": "Release gate check-in.",
        },
        {
            "calendar_id": work["id"],
            "title": "Loren Architecture Review",
            "start_utc": f"{SEED_DAY}T17:00:00Z",
            "end_utc": f"{SEED_DAY}T18:00:00Z",
            "event_timezone": "America/Chicago",
        },
        {
            "calendar_id": primary["id"],
            "title": "Centa Dev Demo",
            "start_utc": f"{SEED_PREV_DAY}T16:00:00Z",
            "end_utc": f"{SEED_PREV_DAY}T17:00:00Z",
            "event_timezone": "America/Chicago",
        },
    ]:
        _req_json(opener, f"{base}/api/create-event.php", ev, hdr)

    # Default weekly availability schedule (Mon-Sun 09:00-17:00 Chicago so public /book.php always has slots)
    rules = [
        {"day_of_week": d, "start": "09:00", "end": "17:00"}
        for d in range(7)
    ]
    sched = _req_json(
        opener,
        f"{base}/api/save-availability.php",
        {"name": "Standard Hours", "timezone": "America/Chicago", "is_default": True, "rules": rules},
        hdr,
    )["schedule"]

    # Booking type
    bt = _req_json(
        opener,
        f"{base}/api/create-booking-type.php",
        {
            "calendar_id": primary["id"],
            "schedule_id": sched["id"],
            "slug": "intro-30",
            "title": "30-Min Intro Call",
            "duration_minutes": 30,
            "description": "Quick intro call with Mark.",
            "min_notice_minutes": 60,
            "max_advance_days": 30,
            "is_active": True,
        },
        hdr,
    )["booking_type"]

    # Agent + policy + 2 tentative hold proposals
    amy = _req_json(
        opener,
        f"{base}/api/create-user.php",
        {
            "username": "amy",
            "email": "amy@agents.invalid",
            "password": "AgentPass123!",
            "role": "user",
            "account_type": "agent",
            "timezone": "America/Chicago",
        },
        hdr,
    )["user"]
    amy_key = _req_json(
        opener,
        f"{base}/api/create-api-key.php",
        {"user_id": amy["id"], "name": "amy-agent"},
        hdr,
    )["api_key"]["api_key"]
    _req_json(
        opener,
        f"{base}/api/upsert-agent-policy.php",
        {"agent_user_id": amy["id"], "calendar_id": primary["id"], "access_level": "propose_hold"},
        hdr,
    )
    prop = _req_json(
        opener,
        f"{base}/api/propose-event.php",
        {
            "calendar_id": primary["id"],
            "action": "create",
            "title": "Intro Call w/ Jason",
            "start_utc": f"{SEED_DAY}T19:00:00Z",
            "end_utc": f"{SEED_DAY}T19:45:00Z",
            "event_timezone": "America/Chicago",
            "create_hold": True,
            "reason": "Jason asked via email for Friday afternoon.",
            "source_type": "crm",
            "source_ref": "CRM #4821",
        },
        {"X-API-Key": amy_key},
    )["proposal"]

    # External busy block + set mark timezone
    conn = sqlite3.connect(str(db_path))
    conn.execute("UPDATE users SET timezone='America/Chicago', skin_slug='hey' WHERE username='mark'")
    cur = conn.execute(
        "INSERT INTO external_feeds (owner_user_id, name, url_ciphertext, url_masked, include_in_freebusy, is_active, last_status, last_synced_at, created_at, updated_at) "
        f"VALUES (1, 'Personal Google', 'enc', 'https://calendar.google.com/***', 1, 1, 'ok', '{SEED_DAY}T06:00:00Z', '{SEED_DAY}T00:00:00Z', '{SEED_DAY}T00:00:00Z')"
    )
    fid = cur.lastrowid
    conn.execute(
        "INSERT INTO external_busy_blocks (feed_id, event_uid, starts_at, ends_at, summary, transparency, synced_at) "
        f"VALUES (?, 'ext-1', '{SEED_DAY}T21:00:00Z', '{SEED_DAY}T22:00:00Z', 'Dentist', 'opaque', '{SEED_DAY}T00:00:00Z')",
        (fid,),
    )
    conn.commit()
    conn.close()

    return {"admin_key": admin_key, "primary_id": primary["id"], "proposal_id": prop["id"], "slug": bt["slug"]}


def run_smoke(out_dir: Path) -> Dict[str, Any]:
    out_dir.mkdir(parents=True, exist_ok=True)
    screenshots: List[str] = []
    checks: List[str] = []
    console_errors: List[str] = []

    with tempfile.TemporaryDirectory(prefix="cal-smoke-") as tmp:
        db_path = Path(tmp) / "cal.db"
        env = os.environ.copy()
        env["CALENDAR_DB_PATH"] = str(db_path)
        env["CALENDAR_AMY_BRIDGE_POLL_SECRET"] = "smoke-amy-secret"
        env["CALENDAR_CRYPTO_KEY"] = "smoke-crypto-key"

        subprocess.run(
            [
                "php",
                str(REPO_ROOT / "tools/bootstrap-admin.php"),
                "--username=mark",
                "--email=mark@example.com",
                "--password=SecretPass123!",
            ],
            env=env,
            check=True,
            stdout=subprocess.DEVNULL,
        )

        port = _free_port()
        proc = subprocess.Popen(
            ["php", "-S", f"127.0.0.1:{port}", "-t", str(REPO_ROOT / "public")],
            env=env,
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
        )
        try:
            base = f"http://127.0.0.1:{port}"
            cj = http.cookiejar.CookieJar()
            opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(cj))
            for _ in range(50):
                try:
                    _req_json(opener, f"{base}/api/health.php")
                    break
                except Exception:
                    time.sleep(0.1)
            else:
                raise RuntimeError("Ephemeral php -S server did not become healthy")

            seeded = _seed(base, db_path, opener)

            chrome = "/usr/bin/google-chrome"
            launch_kwargs: Dict[str, Any] = {"headless": True, "args": ["--no-sandbox", "--disable-gpu"]}
            if Path(chrome).exists():
                launch_kwargs["executable_path"] = chrome

            with sync_playwright() as p:
                browser = p.chromium.launch(**launch_kwargs)
                try:
                    # 1. Desktop (1280x800) full admin journey
                    ctx = browser.new_context(viewport={"width": 1280, "height": 800})
                    page = ctx.new_page()
                    page.on("pageerror", lambda e: console_errors.append(f"desktop pageerror: {e}"))
                    page.on(
                        "console",
                        lambda m: console_errors.append(f"desktop console.{m.type}: {m.text}")
                        if m.type == "error"
                        else None,
                    )

                    # Login
                    page.goto(f"{base}/admin/login.php", wait_until="networkidle")
                    page.fill('input[name="username"]', "mark")
                    page.fill('input[name="password"]', "SecretPass123!")
                    page.click('button[type="submit"]')
                    page.wait_for_load_state("networkidle")
                    assert "/admin/index.php" in page.url or page.url.rstrip("/").endswith("/admin"), page.url
                    checks.append("login_redirect_ok")

                    # Cross-skin Calendar verification (all 4 skins)
                    for skin in SKINS:
                        page.goto(
                            f"{base}/admin/index.php?view=week&date={SEED_DAY}&preview_skin={skin}",
                            wait_until="networkidle",
                        )
                        page.wait_for_selector(".cal-ev", timeout=8000)
                        attr = page.locator("html").get_attribute("data-skin-comp")
                        assert attr == skin, f"Expected skin {skin}, got {attr}"
                        shot = out_dir / f"desktop-calendar-week-{skin}.png"
                        page.screenshot(path=str(shot), full_page=False)
                        screenshots.append(str(shot))
                    checks.append("all_4_skins_calendar_ok")

                    # Ask Amy bubble: open -> send -> mock worker reply -> verify visible -> close
                    page.goto(f"{base}/admin/index.php?view=week&date={SEED_DAY}", wait_until="networkidle")
                    page.wait_for_function("typeof window.calOpenAmy === 'function'", timeout=8000)
                    page.click(".cal-amy-bubble")
                    page.wait_for_selector("#cal-drawer.show .cal-amy-form textarea", timeout=8000)
                    page.fill(".cal-amy-form textarea", "What is on my schedule Friday?")
                    page.click('.cal-amy-form button[type="submit"]')
                    time.sleep(0.5)
                    # Poll & reply as Amy worker
                    polled = _req_json(
                        opener,
                        f"{base}/amy-bridge/poll.php",
                        headers={"Authorization": "Bearer smoke-amy-secret"},
                    )
                    msgs = polled.get("messages") or []
                    assert len(msgs) >= 1, f"Expected pending Amy message, got {polled}"
                    _req_json(
                        opener,
                        f"{base}/amy-bridge/reply.php",
                        {
                            "thread_id": msgs[0]["thread_id"],
                            "in_reply_to_id": msgs[0].get("message_id") or msgs[0].get("id"),
                            "body": "You have Product Standup at 9 AM and Loren Review at 11 AM.",
                        },
                        {"Authorization": "Bearer smoke-amy-secret"},
                    )
                    page.wait_for_function(
                        "document.body.innerText.includes('Product Standup at 9 AM')",
                        timeout=10000,
                    )
                    shot = out_dir / "desktop-ask-amy-open.png"
                    page.screenshot(path=str(shot), full_page=False)
                    screenshots.append(str(shot))
                    page.click('#cal-drawer .btn-close')
                    page.wait_for_function("document.body.dataset.calOverlay === 'closed'", timeout=5000)
                    checks.append("ask_amy_roundtrip_ok")

                    # Create event via Event Drawer (+ New) & verify Ask Amy hides when drawer opens
                    page.click("#cal-new-btn")
                    page.wait_for_selector("#cal-drawer.show .cal-editor__title", timeout=5000)
                    overlay_state = page.locator("body").get_attribute("data-cal-overlay")
                    assert overlay_state == "open", f"Expected data-cal-overlay=open, got {overlay_state}"
                    page.fill("#cal-drawer .cal-editor__title", "Playwright E2E Event")
                    page.click('#cal-drawer button[type="submit"]')
                    page.wait_for_function(
                        "document.body.innerText.includes('Playwright E2E Event')",
                        timeout=8000,
                    )
                    checks.append("create_event_drawer_ok")

                    # Proposals inbox -> 1-click Approve
                    page.goto(f"{base}/admin/proposals.php", wait_until="networkidle")
                    page.wait_for_function("document.body.innerText.includes('Intro Call w/ Jason')", timeout=8000)
                    shot = out_dir / "desktop-proposals-before-approve.png"
                    page.screenshot(path=str(shot), full_page=False)
                    screenshots.append(str(shot))
                    page.locator("#cal-proposals-list .cal-proposal button", has_text="Approve").first.click()
                    page.wait_for_function(
                        "document.querySelectorAll('#cal-proposals-list .cal-proposal').length === 0",
                        timeout=8000,
                    )
                    checks.append("proposal_1click_approve_ok")

                    # Agents, Booking Types, Feeds, Settings pages render cleanly
                    for slug, path in [
                        ("agents", "/admin/agents.php"),
                        ("booking-types", "/admin/booking-types.php"),
                        ("feeds", "/admin/feeds.php"),
                        ("settings", "/admin/settings.php"),
                    ]:
                        page.goto(f"{base}{path}", wait_until="networkidle")
                        assert page.locator("main#cal-main").count() == 1, f"Missing main on {path}"
                        checks.append(f"page_{slug}_ok")

                    # 2. Public Booking Page (/book.php?slug=intro-30) — neutral brand, full guest booking!
                    pctx = browser.new_context(viewport={"width": 1280, "height": 800})
                    ppage = pctx.new_page()
                    ppage.on("pageerror", lambda e: console_errors.append(f"public pageerror: {e}"))
                    ppage.on(
                        "console",
                        lambda m: console_errors.append(f"public console.{m.type}: {m.text}")
                        if m.type == "error"
                        else None,
                    )
                    ppage.goto(f"{base}/book.php?slug={seeded['slug']}", wait_until="networkidle")
                    assert ppage.locator(".cal-amy-bubble").count() == 0, "Ask Amy leaked onto public /book.php!"
                    assert ppage.locator("html").get_attribute("data-skin-comp") is None, "Admin skin leaked onto /book.php!"
                    ppage.wait_for_selector("button.book-slot", timeout=10000)
                    ppage.locator("button.book-slot").first.click()
                    ppage.wait_for_selector("button.book-slot-confirm", timeout=5000)
                    ppage.locator("button.book-slot-confirm").first.click()
                    ppage.fill('input[name="guest_name"]', "Alex Guest")
                    ppage.fill('input[name="guest_email"]', "alex@example.com")
                    ppage.click('button[type="submit"]')
                    ppage.wait_for_selector('[data-done="who"]', timeout=10000)
                    shot = out_dir / "desktop-public-book-confirmed.png"
                    ppage.screenshot(path=str(shot), full_page=False)
                    screenshots.append(str(shot))
                    checks.append("public_booking_e2e_ok")
                    pctx.close()

                    # 3. Mobile (390x844) across all 4 skins + zero horizontal overflow
                    mctx = browser.new_context(viewport={"width": 390, "height": 844})
                    mpage = mctx.new_page()
                    mpage.on("pageerror", lambda e: console_errors.append(f"mobile pageerror: {e}"))
                    mpage.on(
                        "console",
                        lambda m: console_errors.append(f"mobile console.{m.type}: {m.text}")
                        if m.type == "error"
                        else None,
                    )
                    mpage.goto(f"{base}/admin/login.php", wait_until="networkidle")
                    mpage.fill('input[name="username"]', "mark")
                    mpage.fill('input[name="password"]', "SecretPass123!")
                    mpage.click('button[type="submit"]')
                    mpage.wait_for_load_state("networkidle")

                    for skin in SKINS:
                        mpage.goto(
                            f"{base}/admin/index.php?date={SEED_DAY}&preview_skin={skin}",
                            wait_until="networkidle",
                        )
                        mpage.wait_for_selector(".cal-agenda", timeout=8000)
                        overflow = mpage.evaluate("document.documentElement.scrollWidth - document.documentElement.clientWidth")
                        assert overflow <= 2, f"Mobile horizontal overflow ({overflow}px) on skin {skin}"
                        shot = out_dir / f"mobile-agenda-{skin}.png"
                        mpage.screenshot(path=str(shot), full_page=False)
                        screenshots.append(str(shot))
                    checks.append("mobile_all_4_skins_no_overflow_ok")
                    mctx.close()
                    ctx.close()
                finally:
                    browser.close()
        finally:
            proc.terminate()
            try:
                proc.wait(timeout=3)
            except subprocess.TimeoutExpired:
                proc.kill()

    if console_errors:
        raise RuntimeError(f"Console/page errors detected: {console_errors}")

    return {
        "ok": True,
        "checks": checks,
        "screenshots": screenshots,
        "console_errors": console_errors,
    }


def main() -> int:
    parser = argparse.ArgumentParser(description="Sanctum Calendar cross-skin Playwright E2E smoke")
    parser.add_argument("--out", default="/tmp/sanctum-calendar-smoke", help="Directory for PNG screenshots")
    args = parser.parse_args()
    result = run_smoke(Path(args.out))
    print(json.dumps(result, indent=2))
    return 0


if __name__ == "__main__":
    sys.exit(main())
