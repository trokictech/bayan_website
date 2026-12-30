"""Run the portal against a disposable local database with python _portal/tests/flow.py [php]."""

import hashlib
import re
import secrets
import shutil
import socket
import sqlite3
import subprocess
import sys
import tempfile
import time
from datetime import date, timedelta
from http.cookiejar import CookieJar
from pathlib import Path
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import HTTPCookieProcessor, HTTPRedirectHandler, ProxyHandler, build_opener


class LocalOnly(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        if urlsplit(newurl).netloc != req.host:
            raise ValueError("Unexpected external redirect")
        return super().redirect_request(req, fp, code, msg, headers, newurl)


class Browser:
    def __init__(self, url):
        self.url = url
        self.opener = build_opener(ProxyHandler({}), LocalOnly(), HTTPCookieProcessor(CookieJar()))

    def visit(self, path="/", data=None, expected=(200,)):
        try:
            response = self.opener.open(self.url + path, data, timeout=10)
        except HTTPError as error:
            response = error
        with response:
            assert response.status in expected, f"{path} returned {response.status}, expected {expected}"
            assert "no-store" in response.headers.get("Cache-Control", ""), "Client data must not be cached"
            return response.read().decode()

    def post(self, action, expected=(200,), **values):
        csrf = re.search(r'name="csrf" value="([^"]+)"', self.visit())
        assert csrf, "Missing CSRF token"
        data = {"csrf": csrf[1], "action": action, **values}
        try:
            return self.visit(data=urlencode(data).encode(), expected=expected)
        except AssertionError as error:
            raise AssertionError(f"{action} failed. {error}") from None

    def balance(self, purchased, scheduled, available, completed=0):
        html = self.visit()
        for key, value in dict(purchased=purchased, scheduled=scheduled, completed=completed, available=available).items():
            assert f'<dd id="{key}">{value}</dd>' in html, f"Expected {value} {key}"


ADD_SESSIONS = re.compile(r'<dialog\b([^>]*)>(.*?)</dialog>', re.S)


def checkout_dialog(html, *, opened):
    dialogs = ADD_SESSIONS.findall(html)
    assert len(dialogs) == 1, "Expected a single checkout dialog"
    attrs, body = dialogs[0]
    assert 'id="add-sessions"' in attrs
    assert bool(re.search(r'\sopen(?:\s|=|$)', attrs)) == opened
    page = ADD_SESSIONS.sub("", html)
    assert 'id="available"' in page and 'href="#add-sessions"' in page
    assert 'name="plan"' not in page and "Review package" not in page
    assert 'value="simulate_payment"' not in page and 'value="cancel_checkout"' not in page
    token = re.search(r'name="csrf" value="([^"]+)"', page)[1]
    assert f'name="csrf" value="{token}"' in body
    return body


def section(html, title):
    html = ADD_SESSIONS.sub("", html)
    blocks = re.split(r"<h2\b[^>]*>", html)[1:]
    for block in blocks:
        heading, body = block.split("</h2>", 1)
        if re.sub(r"<[^>]+>", "", heading).strip() == title:
            return body
    raise AssertionError(f"Missing heading {title}")


def check_dashboard(client, has_package):
    html = client.visit()
    assert "Review package" in checkout_dialog(html, opened=False)
    label = "Add more sessions" if has_package else "Add sessions"
    assert re.search(r'<a\b[^>]*href="#add-sessions"[^>]*>[^<]*' + label, html)
    choices = checkout_dialog(client.visit("/?view=add"), opened=True)
    assert "Review package" in choices and 'name="action" value="checkout"' in choices
    for count in (1, 3, 6):
        assert f'name="plan" value="{count}"' in choices
    selected = checkout_dialog(client.visit("/?plan=3"), opened=True)
    assert "Review package" in selected
    assert re.search(r'<input\b[^>]*name="plan" value="3"[^>]*\bchecked\b', selected)


def check_future_month(coach, client):
    day = date.today() + timedelta(days=40)
    coach.post("add_slot", starts=f"{day}T11:00")
    marker = f'class="day" data-date="{day}"'
    available = section(client.visit(), "Schedule a session")
    assert 'class="calendar"' in available and marker in available
    times = available.split(marker, 1)[1].split("</div>", 1)[0]
    slot = re.search(r'type="radio" name="id" value="(\d+)"', times)[1]
    client.post("book", id=slot)
    client.balance(3, 1, 2)
    booked = client.visit()
    assert marker not in section(booked, "Schedule a session")
    upcoming = section(booked, "Upcoming sessions")
    assert f"{day:%a, %b} {day.day}, {day.year}" in upcoming and "11:00 am" in upcoming
    booking = re.search(r'name="id" value="(\d+)"', upcoming)[1]
    client.post("cancel", id=booking)
    client.balance(3, 0, 3)
    restored = section(client.visit(), "Schedule a session")
    assert marker in restored and f'name="id" value="{slot}"' in restored


def check(url, code, db):
    first, second, coach = Browser(url), Browser(url), Browser(url)
    password = secrets.token_urlsafe(24)
    client = dict(name="First Tester", email="first@example.test", password=password, age=33)
    other = dict(name="Second Tester", email="second@example.test", password=password, age=46)
    invalid = (422,)
    forbidden = (403, 422)
    for count, price in [(1, 95), (3, 255), (6, 480)]:
        login = first.visit(f"/?view=login&plan={count}")
        register = first.visit(f"/?plan={count}")
        assert f"${price} USD" in login and 'name="age"' not in login
        assert f'name="plan" value="{count}"' in register and 'name="age"' in register
    first.post("register", **client, plan=3, csrf="bad-token", expected=(403,))
    first.post("register", **dict(client, age=""), expected=invalid)
    first.post("register", **dict(client, email="Jenny@simplybayan.com"), expected=invalid)
    registered = first.post("register", **client, plan=3, role="coach")
    checkout = checkout_dialog(registered, opened=True)
    assert 'Simulate payment' in checkout and '$255 USD' in checkout
    recovery = re.search(r"<code>([0-9a-f]+)</code>", registered)[1]
    assert recovery not in first.visit()
    assert 'name="age"' not in registered
    first.balance(0, 0, 0)
    second.post("register", **other)
    check_dashboard(second, has_package=False)
    second.post("checkout", plan=99, expected=invalid)
    second.post("cancel_checkout", id=1, expected=invalid)
    second.post("simulate_payment", id=1, expected=invalid)
    assert client["email"] not in second.visit("/?client=1", expected=(200, 403, 422))

    coach.post("activate", code="wrong", password=password, expected=forbidden)
    coach.post("activate", code=code, password=password)
    coach_detail = coach.visit("/?client=1")
    assert client["email"] in coach_detail and 'Confirm package' not in coach_detail
    assert other["email"] in coach.visit("/?client=2")
    for actor in (first, coach):
        actor.post("approve", id=1, expected=(403,))
        actor.post("decline", id=1, expected=(403,))
    coach.post("checkout", plan=3, expected=(403,))
    coach.post("simulate_payment", id=1, expected=(403,))
    coach.post("cancel_checkout", id=1, expected=(403,))
    paid = first.post("simulate_payment", id=1, plan=6, amount=1)
    assert "Review package" in checkout_dialog(paid, opened=False)
    assert 'Your package is active' in paid and '$255 USD' in paid
    assert 'Simulate payment' not in paid and 'Simulated payment' in paid
    assert "$255 USD" in section(paid, "Purchase history")
    assert "Cancel session" not in section(paid, "Upcoming sessions")
    assert 'name="action" value="book"' not in section(paid, "Schedule a session")
    check_dashboard(first, has_package=True)
    first.post("simulate_payment", id=1, expected=invalid)
    first.post("cancel_checkout", id=1, expected=invalid)
    first.balance(3, 0, 3)
    second.balance(0, 0, 0)
    day = date.today() + timedelta(days=5)
    first.post("add_slot", starts=f"{day}T12:00", expected=forbidden)
    coach.post("add_slot", starts=f"{day}T12:00")
    coach.post("add_slot", starts=f"{day}T12:30", expected=invalid)
    available = section(first.visit(), "Schedule a session")
    assert 'name="action" value="book"' in available and "Schedule session" in available
    assert re.search(r'<input\b(?=[^>]*name="id")(?=[^>]*type="radio")[^>]*value="1"', available)
    second.post("book", id=1, expected=invalid)
    first.post("book", id=1)
    first.balance(3, 1, 2)
    assert "Cancel session" in section(first.visit(), "Upcoming sessions")
    review = checkout_dialog(second.post("checkout", plan=1), opened=True)
    assert 'Simulate payment' in review and '$95 USD' in review
    second.balance(0, 0, 0)
    second.post("simulate_payment", id=2)
    second.balance(1, 0, 1)
    second.post("book", id=1, expected=invalid)
    second.post("cancel", id=1, expected=forbidden)
    coach.post("complete", id=1, expected=invalid)
    first.balance(3, 1, 2)
    first.post("cancel", id=1)
    first.balance(3, 0, 3)
    cancelled = first.visit()
    upcoming = section(cancelled, "Upcoming sessions")
    assert "Cancel session" not in upcoming and "Cancelled" not in upcoming
    assert "Cancelled" in section(cancelled, "Session history")
    second.post("book", id=1)
    second.balance(1, 1, 0)
    coach.post("add_slot", starts=f"{day}T14:00")
    second.post("book", id=2, expected=invalid)
    # Age the booking in this disposable database to test attendance without waiting.
    past = int(time.time()) - 7200
    db.execute("UPDATE slots SET starts = ? WHERE id = 1", (past,))
    db.execute("UPDATE bookings SET starts = ? WHERE slot_id = 1", (past,))
    db.commit()
    second.post("complete", id=2, expected=forbidden)
    coach.post("complete", id=2)
    second.balance(1, 0, 0, completed=1)
    completed = second.visit()
    assert "Completed" not in section(completed, "Upcoming sessions")
    assert "Completed" in section(completed, "Session history")
    second.post("checkout", plan=6)
    closed = second.post("cancel_checkout", id=3)
    assert "Review package" in checkout_dialog(closed, opened=False)
    second.post("simulate_payment", id=3, expected=invalid)
    second.balance(1, 0, 0, completed=1)
    purchases = section(second.visit(), "Purchase history")
    assert "$95 USD" in purchases and "$480 USD" not in purchases
    second.post("checkout", plan=6)
    second.post("simulate_payment", id=4)
    second.post("simulate_payment", id=4, expected=invalid)
    second.balance(7, 0, 6, completed=1)
    first.post("logout")
    assert 'id="available"' not in first.visit()
    first.post("login", email=client["email"], password=password)
    first.balance(3, 0, 3)
    first.post("delete_empty", expected=invalid)
    reset = Browser(url)
    new_password = secrets.token_urlsafe(24)
    reset.post("recover", email=client["email"], code=recovery, password=new_password)
    reset.balance(3, 0, 3)
    assert 'id="available"' not in first.visit()
    first.post("recover", email=client["email"], code=recovery, password=password, expected=invalid)
    first.post("login", email=client["email"], password=password, expected=invalid)
    login = first.post("login", email=client["email"], password=new_password, plan=6)
    review = checkout_dialog(login, opened=True)
    assert 'Simulate payment' in review and '$480 USD' in review
    first.post("cancel_checkout", id=5)
    first.balance(3, 0, 3)
    check_future_month(coach, first)
    coach.post("logout")
    coach.post("activate", code=code, password=password, expected=forbidden)
    empty = Browser(url)
    empty.post("register", **dict(client, email="empty@example.test"))
    empty.post("delete_empty")
    empty.post("login", email="empty@example.test", password=password, expected=invalid)
    print("Passed registration, access controls, simulated checkout, booking, cancellation, attendance and recovery.")


def run(root, php):
    public = root / "public"
    shutil.copytree(Path(__file__).resolve().parents[1] / "public", public)
    code = secrets.token_urlsafe(32)
    digest = hashlib.sha256(code.encode()).hexdigest()
    (public / "bootstrap.php").write_text(f'<?php return "{digest}";', encoding="utf-8")
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        host = sock.getsockname()
    address = f"{host[0]}:{host[1]}"
    server = subprocess.Popen(
        [php, "-d", f'session.save_path="{root}"', "-S", address, "-t", str(public)],
        cwd=root, stderr=subprocess.DEVNULL, creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0),
    )
    try:
        for _ in range(60):
            try:
                socket.create_connection(host, timeout=1).close()
                break
            except OSError:
                if server.poll() is not None:
                    raise RuntimeError("PHP server exited at startup") from None
                time.sleep(.05)
        (root / "private").mkdir()
        db = sqlite3.connect(root / "private" / "sessions.sqlite")
        try:
            check(f"http://{address}", code, db)
        finally:
            db.close()
    finally:
        server.terminate()
        server.wait(timeout=5)


if __name__ == "__main__":
    binary = shutil.which(sys.argv[1] if len(sys.argv) > 1 else "php")
    if not binary:
        sys.exit("Provide a PHP executable with PDO SQLite enabled.")
    with tempfile.TemporaryDirectory(dir=Path(__file__).resolve().parents[1]) as tmp:
        run(Path(tmp), str(Path(binary).resolve()))
