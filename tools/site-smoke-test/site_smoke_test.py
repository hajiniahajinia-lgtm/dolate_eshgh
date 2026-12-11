#!/usr/bin/env python3
"""Opt-in HTTP smoke test for the existing registration and login forms.

This tool creates persistent test-user rows. It never uses SQL and never deletes
records. A remote host must be explicitly confirmed by its exact hostname.
"""
from __future__ import annotations

import argparse
import http.cookiejar
import ipaddress
import json
import os
import secrets
import string
import sys
import time
from html.parser import HTMLParser
from pathlib import Path
from urllib.error import HTTPError, URLError
from urllib.parse import urlencode, urljoin, urlparse
from urllib.request import HTTPCookieProcessor, HTTPRedirectHandler, Request, build_opener

ACCOUNT_FILE = Path(__file__).with_name("test_accounts.local.json")
TIMEOUT_SECONDS = 20


class HiddenInputParser(HTMLParser):
    def __init__(self) -> None:
        super().__init__()
        self.hidden: dict[str, str] = {}

    def handle_starttag(self, tag: str, attrs) -> None:
        if tag.lower() != "input":
            return
        item = dict(attrs)
        if item.get("type", "").lower() == "hidden" and item.get("name"):
            self.hidden[item["name"]] = item.get("value", "")


def parse_hidden(html: str) -> dict[str, str]:
    parser = HiddenInputParser()
    parser.feed(html)
    return parser.hidden


def national_id() -> str:
    """Generate a checksum-valid 10-digit Iranian national ID."""
    while True:
        digits = [secrets.randbelow(10) for _ in range(9)]
        if len(set(digits)) == 1:
            continue
        total = sum(digits[i] * (10 - i) for i in range(9))
        remainder = total % 11
        check = remainder if remainder < 2 else 11 - remainder
        return "".join(map(str, digits)) + str(check)


def new_account() -> dict[str, str]:
    suffix = secrets.token_hex(4).upper()
    phone = "099" + "".join(secrets.choice(string.digits) for _ in range(8))
    return {
        "username": "TEST_BOT_" + suffix,
        "phone": phone,
        "national_id": national_id(),
        "password": secrets.token_urlsafe(18),
        "created_at": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()),
    }


def origin(url: str) -> tuple[str, str, int]:
    parsed = urlparse(url)
    if not parsed.scheme or not parsed.hostname:
        raise ValueError("نشانی معتبر نیست.")
    port = parsed.port or (443 if parsed.scheme == "https" else 80)
    return parsed.scheme.lower(), parsed.hostname.lower(), port


class SameOriginRedirectHandler(HTTPRedirectHandler):
    def __init__(self, expected_origin: tuple[str, str, int]) -> None:
        super().__init__()
        self.expected_origin = expected_origin

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        if origin(newurl) != self.expected_origin:
            raise URLError("هدایت به میزبان دیگر مسدود شد.")
        return super().redirect_request(req, fp, code, msg, headers, newurl)


def validate_target(base_url: str, confirmed_host: str | None) -> str:
    parsed = urlparse(base_url)
    if parsed.scheme.lower() != "https" or not parsed.hostname:
        raise ValueError("برای جلوگیری از افشای رمز، فقط نشانی HTTPS پذیرفته می‌شود.")
    if parsed.username or parsed.password:
        raise ValueError("قرار دادن اطلاعات ورود در نشانی مجاز نیست.")
    host = parsed.hostname.lower()
    is_loopback = host == "localhost"
    try:
        is_loopback = is_loopback or ipaddress.ip_address(host).is_loopback
    except ValueError:
        pass
    if not is_loopback and (confirmed_host or "").strip().lower() != host:
        raise ValueError(
            f"این میزبان راه دور است. برای تأیید آگاهانه، --confirm-remote-host {host} را وارد کنید."
        )
    return base_url.rstrip("/") + "/"


class SiteClient:
    def __init__(self, base_url: str) -> None:
        self.base_url = base_url
        expected = origin(base_url)
        redirect_handler = SameOriginRedirectHandler(expected)
        self.opener = build_opener(
            HTTPCookieProcessor(http.cookiejar.CookieJar()), redirect_handler
        )

    def request(self, path: str, data: dict[str, str] | None = None):
        url = urljoin(self.base_url, path)
        if origin(url) != origin(self.base_url):
            raise ValueError("مسیر درخواست از میزبان تأییدشده خارج است.")
        payload = urlencode(data).encode() if data is not None else None
        req = Request(
            url,
            data=payload,
            headers={
                "User-Agent": "DolateEshgh-TestRunner/1.1",
                "Accept": "text/html,application/xhtml+xml",
            },
        )
        try:
            with self.opener.open(req, timeout=TIMEOUT_SECONDS) as response:
                return (
                    response.read().decode("utf-8", errors="replace"),
                    response.geturl(),
                    response.status,
                )
        except HTTPError as exc:
            body = exc.read().decode("utf-8", errors="replace")
            return body, exc.geturl(), exc.code

    def csrf(self, page: str) -> str:
        body, _, status = self.request(page)
        if status != 200:
            raise RuntimeError(f"دریافت {page} ناموفق بود (HTTP {status}).")
        token = parse_hidden(body).get("csrf_token", "")
        if not token:
            raise RuntimeError(f"توکن امنیتی فرم {page} پیدا نشد.")
        return token

    def register(self, account: dict[str, str]) -> None:
        token = self.csrf("register.php")
        body, final_url, status = self.request("register.php", {
            "csrf_token": token,
            "username": account["username"],
            "phone": account["phone"],
            "national_id": account["national_id"],
            "password": account["password"],
        })
        if status != 200:
            raise RuntimeError(f"ثبت‌نام ناموفق بود (HTTP {status}).")
        if any(text in body for text in ("قبلاً ثبت شده", "معتبر نیست", "ثبت‌نام انجام نشد")):
            raise RuntimeError("سایت ثبت‌نام را نپذیرفت؛ جزئیات حساس نمایش داده نمی‌شود.")
        if not urlparse(final_url).path.endswith("/login.php"):
            raise RuntimeError("ثبت‌نام به صفحه ورود هدایت نشد؛ پاسخ سایت نیاز به بررسی دارد.")

    def login(self, account: dict[str, str]) -> None:
        token = self.csrf("login.php")
        _, final_url, status = self.request("login.php", {
            "csrf_token": token,
            "phone": account["phone"],
            "national_id": account["national_id"],
            "password": account["password"],
        })
        if status != 200 or not urlparse(final_url).path.endswith("/profile.php"):
            raise RuntimeError("ورود تأیید نشد؛ مقصد نهایی صفحه پروفایل نیست.")
        _, profile_url, profile_status = self.request("profile.php")
        if profile_status != 200 or not urlparse(profile_url).path.endswith("/profile.php"):
            raise RuntimeError("نشست ورود ساخته شد اما صفحه پروفایل قابل تأیید نیست.")


def load_accounts() -> list[dict[str, str]]:
    if not ACCOUNT_FILE.exists():
        return []
    data = json.loads(ACCOUNT_FILE.read_text(encoding="utf-8"))
    if not isinstance(data, list) or any(not isinstance(item, dict) for item in data):
        raise ValueError("ساختار فایل حساب‌های محلی معتبر نیست.")
    return data


def save_accounts(accounts: list[dict[str, str]]) -> None:
    temporary = ACCOUNT_FILE.with_suffix(".tmp")
    temporary.write_text(
        json.dumps(accounts, ensure_ascii=False, indent=2) + "\n", encoding="utf-8"
    )
    try:
        os.chmod(temporary, 0o600)
    except OSError:
        pass
    temporary.replace(ACCOUNT_FILE)
    try:
        os.chmod(ACCOUNT_FILE, 0o600)
    except OSError:
        pass


def main() -> int:
    parser = argparse.ArgumentParser(description="آزمون ثبت‌نام و ورود دولت عشق بدون مرورگر")
    parser.add_argument("--base-url", required=True, help="نشانی HTTPS محیط آزمایشی")
    parser.add_argument(
        "--confirm-remote-host",
        help="برای میزبان راه دور، نام میزبان را دقیقاً تکرار کنید؛ حساب آزمایشی دائمی ساخته می‌شود.",
    )
    parser.add_argument("--count", type=int, default=1, help="تعداد حساب‌های جدید (۱ تا ۳)")
    parser.add_argument("--login-latest", action="store_true", help="ورود با آخرین حساب ذخیره‌شده")
    args = parser.parse_args()
    if not 1 <= args.count <= 3:
        parser.error("--count باید بین ۱ تا ۳ باشد.")

    try:
        base_url = validate_target(args.base_url, args.confirm_remote_host)
        accounts = load_accounts()
        client = SiteClient(base_url)
        if args.login_latest:
            if not accounts:
                raise RuntimeError("هنوز حساب آزمایشی ذخیره‌شده‌ای وجود ندارد.")
            client.login(accounts[-1])
            print("ورود با آخرین حساب آزمایشی موفق بود.")
            return 0

        for _ in range(args.count):
            account = new_account()
            client.register(account)
            accounts.append(account)
            save_accounts(accounts)
            client.login(account)
            print(f"ثبت‌نام و ورود موفق: {account['username']}")
        print(f"تعداد حساب‌های ذخیره‌شده محلی: {len(accounts)}")
        print(f"فایل محرمانه: {ACCOUNT_FILE.name} (در Git ثبت نمی‌شود)")
        return 0
    except (OSError, ValueError, RuntimeError, URLError, json.JSONDecodeError) as exc:
        print(f"آزمون متوقف شد: {exc}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
