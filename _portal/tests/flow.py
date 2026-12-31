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
        style = "button returning-client" if available else "button"
        assert f'class="{style}" href="#add-sessions"' in html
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
    assert html.index('id="upcoming"') < html.index('id="previous"') < html.index('id="purchases"')
    assert "No previous sessions yet." in section(html, "Previous sessions")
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


def check_refunds(client, other, coach, db):
    # One of the three sessions on plan 1 is scheduled, so only two qualify.
    invalid = (422,)
    other.post("request_refund", id=1, quantity=1, expected=invalid)
    for quantity in (0, 3):
        client.post("request_refund", id=1, quantity=quantity, expected=invalid)
    client.post("request_refund", id=1, quantity=2)
    client.post("request_refund", id=1, quantity=1, expected=invalid)
    log = Path(db.execute("PRAGMA database_list").fetchone()[2]).with_name("refund-mail.log")
    mail = log.read_text(encoding="utf-8")
    assert mail.count("jenny@simplybayan.com") == 1 and "purchase #1" in mail and "$170 USD" in mail
    assert db.execute("SELECT email_queued FROM refund_requests WHERE plan_id=1").fetchone() == (1,)
    other.post("withdraw_refund", id=1, expected=invalid)
    assert "Refund requested · 2 sessions" in section(client.visit(), "Purchase history")
    assert "First Tester" in section(coach.visit(), "Refund requests")
    client.balance(3, 1, 2)
    client.post("withdraw_refund", id=1)
    assert "Refund requested" not in section(client.visit(), "Purchase history")
    assert "Refund requests" not in coach.visit()
    client.balance(3, 1, 2)

    # The window starts at payment, even when the plan record was created today.
    db.execute("UPDATE simulated_payments SET paid_at = ? WHERE plan_id = 1", (int(time.time()) - 31 * 86400,))
    db.commit()
    client.post("request_refund", id=1, quantity=1, expected=invalid)
    client.balance(3, 1, 2)
    assert log.read_text(encoding="utf-8") == mail
    print("Passed refund requests, ownership, quantity, withdrawal and expiry checks.")


def check_discovery_changes(client, other, db, slot, replacement):
    call = db.execute("SELECT id FROM discovery_calls WHERE slot_id=?", (slot,)).fetchone()[0]
    invalid = (422,)
    other.post("move_discovery", call=call, id=replacement, expected=(403, 422))
    other.post("cancel_discovery", id=call, expected=(403, 422))
    client.post("move_discovery", call=call, id=replacement)
    assert db.execute("SELECT slot_id FROM discovery_calls WHERE id=?", (call,)).fetchone() == (int(replacement),)
    assert db.execute("SELECT id FROM unbooked_slots WHERE id=?", (slot,)).fetchone()
    client.balance(0, 0, 0)

    # Move the test call inside the notice period and into the past, then restore it to cancel.
    starts = db.execute("SELECT starts FROM slots WHERE id=?", (replacement,)).fetchone()[0]
    db.execute("UPDATE slots SET starts=? WHERE id=?", (int(time.time()) + 11 * 3600, replacement))
    db.commit()
    client.post("move_discovery", call=call, id=slot, expected=invalid)
    client.post("cancel_discovery", id=call, expected=invalid)
    db.execute("UPDATE slots SET starts=? WHERE id=?", (int(time.time()) - 3600, replacement))
    db.commit()
    dashboard = client.visit()
    previous = section(dashboard, "Previous sessions")
    assert "Free discovery call" in previous and "No previous sessions yet." not in previous
    assert 'value="cancel_discovery"' not in previous and 'value="move_discovery"' not in previous
    assert "Free discovery call" not in section(dashboard, "Upcoming sessions")
    assert "Free discovery call" not in section(other.visit(), "Previous sessions")
    client.balance(0, 0, 0)
    db.execute("UPDATE slots SET starts=? WHERE id=?", (starts, replacement))
    db.commit()
    client.post("cancel_discovery", id=call)
    assert db.execute("SELECT id FROM unbooked_slots WHERE id=?", (replacement,)).fetchone()
    assert "Free discovery call" not in client.visit()
    client.balance(0, 0, 0)


def discovery_code(client, db, email):
    log = Path(db.execute("PRAGMA database_list").fetchone()[2]).with_name("discovery-mail.log")
    before = log.read_text(encoding="utf-8") if log.exists() else ""
    prompt = client.post("send_discovery_code", email="override@example.test")
    assert 'value="claim_discovery"' in prompt and 'name="code"' in prompt
    message = log.read_text(encoding="utf-8")[len(before):]
    assert email in message and "override@example.test" not in message
    code = re.search(r"\b[0-9]{8}\b", message)[0]
    assert code not in prompt
    return code


def email_change_code(browser, log, password, target):
    before = log.read_text(encoding="utf-8") if log.exists() else ""
    prompt = browser.post("send_email_code", password=password, new_email=target.upper())
    message = log.read_text(encoding="utf-8")[len(before):]
    assert target in message and 'value="change_email"' in prompt
    code = re.search(r"\b[0-9]{8}\b", message)[0]
    assert code not in prompt
    return code


def check_settings(client, coach, db, email, password):
    # Start a new rate-limit window for the paid client with a linked discovery call.
    db.execute("DELETE FROM attempts")
    db.commit()
    invalid = (422,)
    other = Browser(client.url)
    settings = "/?view=settings"
    assert 'href="/?view=settings"' in client.visit()
    page = client.visit(settings)
    coach_page = coach.visit(settings)
    assert "Account settings" in page and email in page and email not in other.visit(settings)
    assert 'name="new_email"' in page and 'name="new_email"' in coach_page
    assert 'value="delete_empty"' not in page and 'value="delete_empty"' not in coach_page
    call = db.execute("SELECT id FROM discovery_calls WHERE email=?", (email,)).fetchone()[0]
    owner, recovery = db.execute("SELECT id, recovery FROM users WHERE email=?", (email,)).fetchone()
    other.post("login", email=email, password=password)
    new_password = secrets.token_urlsafe(24)
    change = dict(password=password, new_password=new_password, confirm_password=new_password)
    client.post("change_password", **dict(change, password="wrong"), expected=invalid)
    client.post("change_password", **dict(change, new_password="short", confirm_password="short"), expected=invalid)
    client.post("change_password", **dict(change, confirm_password=password), expected=invalid)
    client.post("change_password", **change, csrf="invalid", expected=(403,))
    other.balance(4, 0, 4)
    updated = client.post("change_password", **change)
    password_recovery = re.search(r"<code>([0-9a-f]+)</code>", updated)[1]
    assert hashlib.sha256(password_recovery.encode()).hexdigest() != recovery
    assert password_recovery not in client.visit(settings)
    assert email not in other.visit(settings)
    other.post("login", email=email, password=password, expected=invalid)
    other.post("login", email=email, password=new_password)
    client.balance(4, 0, 4)

    target = "updated@example.test"
    log = Path(db.execute("PRAGMA database_list").fetchone()[2]).with_name("email-mail.log")

    client.post("send_email_code", password=password, new_email=target, expected=invalid)
    for address in ("invalid", "FIRST@example.test", "Jenny@simplybayan.com"):
        client.post("send_email_code", password=new_password, new_email=address, expected=invalid)
    coach.post("send_email_code", password="wrong", new_email=target, expected=invalid)
    assert not log.exists()
    cancelled = email_change_code(client, log, new_password, target)
    client.post("cancel_email")
    client.post("change_email", code=cancelled, expected=invalid)
    code = email_change_code(client, log, new_password, target)
    other.post("change_email", code=code, expected=invalid)
    client.post("change_email", code="00000000", expected=invalid)
    assert db.execute("SELECT email FROM users WHERE id=?", (owner,)).fetchone() == (email,)
    assert db.execute("SELECT email FROM discovery_calls WHERE id=?", (call,)).fetchone() == (email,)
    other.balance(4, 0, 4)
    updated = client.post("change_email", code=code, new_email="override@example.test")
    email_recovery = re.search(r"<code>([0-9a-f]+)</code>", updated)[1]
    assert email_recovery != password_recovery and email_recovery not in client.visit(settings)
    assert db.execute("SELECT email FROM users WHERE id=?", (owner,)).fetchone() == (target,)
    assert db.execute("SELECT email FROM discovery_calls WHERE id=?", (call,)).fetchone() == (target,)
    assert 'id="available"' not in other.visit()
    client.post("change_email", code=code, expected=invalid)
    other.post("login", email=email, password=new_password, expected=invalid)
    other.post("recover", email=target, code=password_recovery, password=password, expected=invalid)
    other.post("login", email=target, password=new_password)
    for browser in (client, other):
        browser.balance(4, 0, 4)
        assert "Free discovery call" in section(browser.visit(), "Upcoming sessions")
    print("Passed settings changes, recovery rotation, email confirmation, session invalidation and booking retention.")


def check_coach_settings(coach, db, password):
    target = "coach@example.test"
    new_password = secrets.token_urlsafe(24)
    log = Path(db.execute("PRAGMA database_list").fetchone()[2]).with_name("email-mail.log")
    coach.post("change_password", password=password, new_password=new_password, confirm_password=new_password)
    code = email_change_code(coach, log, new_password, target)
    coach.post("change_email", code=code)
    assert db.execute("SELECT email FROM users WHERE role='coach'").fetchall() == [(target,)]
    coach.post("logout")
    coach.post("login", email="jenny@simplybayan.com", password=new_password, expected=(422,))
    dashboard = coach.post("login", email=target, password=new_password)
    assert "First Tester" in section(dashboard, "Clients")
    assert "mailto:jenny@simplybayan.com" in dashboard


def check_public_checkout(url, coach, db, other):
    call = "/checkout.php?flow=call"
    buy = "/checkout.php?flow=buy"

    def submit(path, expected=(200,), origin=url, browser=None, **values):
        # Each iframe step must work without any cookies from previous requests.
        browser = browser or Browser(url)
        browser.opener.addheaders = [("Origin", origin)]
        return browser.visit(path, urlencode(values).encode(), expected)

    def key(html):
        return re.search(r'name="key" value="([^"]+)"', html)[1]

    def cancel_call():
        calls = section(coach.visit(), "Upcoming discovery calls")
        assert guest["email"] in calls
        coach.post("cancel_discovery", id=re.search(r'name="id" value="(\d+)"', calls)[1])
        assert f'name="id" value="{slot}"' in Browser(url).visit(call)

    def linked_client(html):
        assert 'data-checkout-screen="linked"' in html and "simulate_payment" not in html
        client = Browser(url)
        dashboard = submit(buy, browser=client, action="dashboard", key=key(html))
        assert "Free discovery call" in dashboard and "Guest Tester" in dashboard
        assert "No purchases yet" in section(dashboard, "Purchase history")
        assert 'value="delete_empty"' not in dashboard
        settings = client.visit("/?view=settings")
        assert "Remove my account" in settings and 'value="delete_empty"' in settings
        assert "Your discovery call will stay booked as a guest." in settings
        client.balance(0, 0, 0)
        return client

    times = Browser(url).visit(call)
    assert 'class="calendar"' in times and 'name="password"' not in times
    assert 'name="last_name"' in times and 'name="age"' in times
    slot, replacement = re.findall(r'type="radio" name="id" value="(\d+)"', times)[:2]
    guest = dict(id=slot, name="Guest", last_name="Tester", age=34, email="guest@example.test")
    submit(call, expected=(403,), origin="https://other.example", **guest)
    for field in ("last_name", "age"):
        submit(call, expected=(422,), **{k: v for k, v in guest.items() if k != field})
    for age in (17, 121):
        submit(call, expected=(422,), **dict(guest, age=age))
    submit(call, expected=(422,), **dict(guest, last_name="  "))
    booked = submit(call, **guest)
    assert 'data-checkout-screen="booked"' in booked and 'name="password"' not in booked
    assert "Create my account" in booked and "Maybe later" in booked
    submit(call, expected=(422,), **guest)
    assert f'name="id" value="{slot}"' not in Browser(url).visit(call)
    assert not db.execute("SELECT 1 FROM users WHERE email=?", (guest["email"],)).fetchone()
    cancel_call()

    # A new reservation at the same time cannot be claimed with an old or expired key.
    expired = key(submit(call, **guest))
    submit(call, action="signup", key=key(booked), expected=(422,))
    db.execute("UPDATE discovery_links SET expires=?", (int(time.time()) - 1,))
    db.commit()
    submit(call, action="signup", key=expired, expected=(422,))
    cancel_call()

    booked = submit(call, **guest)
    submit(call, action="signup", key="invalid", expected=(422,))
    signup = submit(call, action="signup", key=key(booked))
    assert 'data-checkout-screen="signup"' in signup and guest["name"] in signup and guest["email"] in signup
    assert 'name="password"' in signup
    assert not re.search(r'<input\b(?![^>]*type="hidden")[^>]*name="(?:name|last_name|age|email)"', signup)
    password = secrets.token_urlsafe(24)
    register = dict(action="register", key=key(signup), password=password)
    submit(call, **dict(register, password="short"), expected=(422,))
    assert guest["email"] in section(coach.visit(), "Upcoming discovery calls")
    assert f'name="id" value="{slot}"' not in Browser(url).visit(call)
    linked = submit(call, **register, age=77, name="Wrong", last_name="Wrong", email="wrong@example.test", plan=6)
    assert re.search(r"<code>[0-9a-f]+</code>", linked)
    assert db.execute("SELECT age FROM users WHERE email=?", (guest["email"],)).fetchone() == (guest["age"],)
    client = linked_client(linked)
    submit(call, action="signup", key=key(booked), expected=(422,))
    cancel_call()
    assert "Free discovery call" not in client.visit()

    # Booking with an existing email alone must not attach the new call.
    booked = submit(call, **guest)
    submit(call, action="register", key=key(booked), password=password, expected=(422,))
    signin = submit(call, action="signin", key=key(booked))
    assert 'name="password"' in signin and 'name="age"' not in signin and 'name="last_name"' not in signin
    submit(call, action="login", key=key(signin), password="wrong-password", expected=(422,))
    assert "Free discovery call" not in client.visit()
    login = dict(action="login", key=key(signin), password=password)
    returning = linked_client(submit(call, **login))
    submit(call, **login, expected=(422,))
    check_discovery_changes(returning, other, db, slot, replacement)
    assert guest["email"] not in section(coach.visit(), "Upcoming discovery calls")

    # A guest skips signup and registers separately after the checkout invitation is gone.
    email = "later@example.test"
    submit(call, **dict(guest, email=email))
    db.execute("DELETE FROM discovery_links WHERE client_id IS NULL")
    db.commit()
    later = Browser(url)
    dashboard = later.post("register", name="Later", last_name="Tester", age=34,
                           email=email.upper(), password=secrets.token_urlsafe(24))
    upcoming = section(dashboard, "Upcoming sessions")
    assert "Link a guest booking" in upcoming and "Guest Tester" not in dashboard
    assert 'value="cancel_discovery"' not in dashboard
    code = discovery_code(later, db, email)
    other.post("claim_discovery", email=email, code=code, expected=(422,))
    later.post("claim_discovery", code="00000000", expected=(422,))
    assert 'value="cancel_discovery"' not in later.visit()
    linked = section(later.post("claim_discovery", code=code), "Upcoming sessions")
    assert "Free discovery call" in linked and 'value="cancel_discovery"' in linked
    assert "No sessions scheduled yet." not in linked and "Link a guest booking" not in linked
    later.post("claim_discovery", code=code, expected=(422,))
    later.balance(0, 0, 0)
    call_id = db.execute("SELECT id FROM discovery_calls WHERE email=?", (email,)).fetchone()[0]
    later.post("cancel_discovery", id=call_id)

    submit(call, **guest)
    expired = discovery_code(returning, db, guest["email"])
    db.execute("UPDATE discovery_codes SET expires=?", (int(time.time()) - 1,))
    db.commit()
    returning.post("claim_discovery", code=expired, expected=(422,))
    locked = discovery_code(returning, db, guest["email"])
    for _ in range(5):
        returning.post("claim_discovery", code="00000000", expected=(422,))
    returning.post("claim_discovery", code=locked, expected=(422,))
    assert 'value="cancel_discovery"' not in returning.visit()

    # Only the coach can confirm a manual match, and only for the right account.
    call_id, owner = db.execute("SELECT d.id, u.id FROM discovery_calls d JOIN users u ON u.email=d.email "
                                "WHERE d.email=?", (guest["email"],)).fetchone()
    non_owner = db.execute("SELECT id FROM users WHERE email=?", (email,)).fetchone()[0]
    returning.post("link_guest", id=call_id, client=owner, verified="1", expected=(403,))
    coach.post("link_guest", id=call_id, client=owner, expected=(422,))
    coach.post("link_guest", id=call_id, client=non_owner, verified="1", expected=(422,))
    assert 'value="cancel_discovery"' not in returning.visit()
    coach.post("link_guest", id=call_id, client=owner, verified="1")
    assert "Free discovery call" in section(returning.visit(), "Upcoming sessions")
    coach.post("link_guest", id=call_id, client=owner, verified="1", expected=(422,))
    cancel_call()

    user = dict(email="modal@example.test", password=secrets.token_urlsafe(24))
    choices = Browser(url).visit(buy)
    for count, price in [(1, 95), (3, 255), (6, 480)]:
        assert f'name="plan" value="{count}"' in choices
        assert f"${price} USD" in Browser(url).visit(f"{buy}&plan={count}")
    for action, count, price, total in [("register", 3, 255, 3), ("login", 1, 95, 4)]:
        path = f"{buy}&plan={count}&view={action}"
        form = Browser(url).visit(path)
        for field in ("age", "last_name"):
            assert (f'name="{field}"' in form) == (action == "register")
        signup = dict(name="Modal", last_name="Tester", age=32) if action == "register" else {}
        if action == "register":
            submit(path, action=action, **user, **dict(signup, last_name=""), expected=(422,))
        review = submit(path, action=action, **user, **signup)
        assert 'data-checkout-screen="review"' in review and f"${price} USD" in review
        payment = dict(action="simulate_payment", key=key(review))
        submit(buy, expected=(403,), origin="https://other.example", **payment)
        paid = submit(buy, plan=6, amount=1, **payment)
        assert 'data-checkout-screen="paid"' in paid and f"${price} USD" in paid
        submit(buy, expected=(422,), **payment)
        handoff = dict(action="dashboard", key=key(paid))
        client = Browser(url)
        dashboard = submit(buy, browser=client, **handoff)
        assert "Modal Tester" in dashboard
        assert f"${price} USD" in section(dashboard, "Purchase history")
        client.balance(total, 0, total)
        submit(buy, expected=(422,), **handoff)

    # A paid client can also claim a guest call. The original signup link is then spent.
    booked = submit(call, **dict(guest, email=user["email"]))
    assert 'value="cancel_discovery"' not in client.visit()
    code = discovery_code(client, db, user["email"])
    client.post("claim_discovery", code=code)
    assert "Free discovery call" in section(client.visit(), "Upcoming sessions")
    submit(call, action="signin", key=key(booked), expected=(422,))
    client.balance(4, 0, 4)
    print("Passed later signup, guest call verification, code ownership, expiry, replay and coach linking.")
    print("Passed guest calls, optional signup and sign-in, cookie-free checkout, replay checks and dashboard handoff.")
    check_settings(client, coach, db, **user)


def check(url, code, db):
    first, second, coach = Browser(url), Browser(url), Browser(url)
    password = secrets.token_urlsafe(24)
    client = dict(name="First", last_name="Tester", email="first@example.test", password=password, age=33)
    other = dict(name="Second", last_name="Tester", email="second@example.test", password=password, age=46)
    invalid = (422,)
    forbidden = (403, 422)
    for count, price in [(1, 95), (3, 255), (6, 480)]:
        login = first.visit(f"/?view=login&plan={count}")
        register = first.visit(f"/?plan={count}")
        assert f"${price} USD" in login and 'name="age"' not in login
        assert f'name="plan" value="{count}"' in register and 'name="age"' in register
        assert 'name="last_name"' in register and 'name="last_name"' not in login
    first.post("register", **client, plan=3, csrf="bad-token", expected=(403,))
    first.post("register", **dict(client, last_name="  "), expected=invalid)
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
    check_refunds(first, second, coach, db)
    first.post("cancel", id=1)
    first.balance(3, 0, 3)
    cancelled = first.visit()
    upcoming = section(cancelled, "Upcoming sessions")
    assert "Cancel session" not in upcoming and "Cancelled" not in upcoming
    assert "Cancelled" in section(cancelled, "Previous sessions")
    second.post("book", id=1)
    second.balance(1, 1, 0)
    coach.post("add_slot", starts=f"{day}T14:00")
    second.post("book", id=2, expected=invalid)
    # Age the booking in this disposable database to test attendance without waiting.
    past = int(time.time()) - 7200
    db.execute("UPDATE slots SET starts = ? WHERE id = 1", (past,))
    db.execute("UPDATE bookings SET starts = ? WHERE slot_id = 1", (past,))
    db.commit()
    assert "Awaiting attendance" in section(second.visit(), "Previous sessions")
    second.post("complete", id=2, expected=forbidden)
    coach.post("forfeit", id=2)
    assert "Forfeited" in section(second.visit(), "Previous sessions")
    coach.post("undo", id=2)
    coach.post("complete", id=2)
    second.balance(1, 0, 0, completed=1)
    completed = second.visit()
    assert "Completed" not in section(completed, "Upcoming sessions")
    assert "Completed" in section(completed, "Previous sessions")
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
    check_public_checkout(url, coach, db, second)
    check_coach_settings(coach, db, password)
    coach.post("logout")
    coach.post("activate", code=code, password=password, expected=forbidden)
    empty = Browser(url)
    empty.post("register", **dict(client, email="Jenny@simplybayan.com"), expected=invalid)
    dashboard = empty.post("register", **dict(client, email="empty@example.test"))
    assert 'value="delete_empty"' not in dashboard
    settings = empty.visit("/?view=settings")
    assert "Remove this empty account" in settings and 'value="delete_empty"' in settings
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
