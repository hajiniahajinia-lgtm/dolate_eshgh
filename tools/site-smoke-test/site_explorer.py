#!/usr/bin/env python3
"""Read-only, browserless explorer using the shared, opt-in site runner.

The shared runner first authenticates with the saved test account. The explorer
then sends GET requests only to a short allowlist of pages; it never registers
accounts or submits page forms. The runner enforces HTTPS, explicit remote-host
confirmation, same-origin redirects, and the local account-file location.
"""
from __future__ import annotations

import argparse
import json
import re
import sys
from html.parser import HTMLParser
from pathlib import Path
from urllib.parse import parse_qs, urljoin, urlparse

import site_smoke_test as runner

SAFE_PATHS = {"profile.php", "stats.php", "community_stats.php"}
MAX_PAGES = 12
MAX_BODY_BYTES = 2_000_000


class PageParser(HTMLParser):
    """Extract page titles, links, and form structure without field values."""

    def __init__(self) -> None:
        super().__init__()
        self.title_parts: list[str] = []
        self.in_title = False
        self.links: list[str] = []
        self.forms: list[dict] = []
        self.current_form: dict | None = None

    def handle_starttag(self, tag: str, attrs) -> None:
        attrs_dict = dict(attrs)
        tag = tag.lower()
        if tag == "title":
            self.in_title = True
        elif tag == "a" and attrs_dict.get("href"):
            self.links.append(attrs_dict["href"])
        elif tag == "form":
            self.current_form = {
                "method": (attrs_dict.get("method") or "get").lower(),
                "action": attrs_dict.get("action") or "",
                "fields": [],
            }
            self.forms.append(self.current_form)
        elif tag in {"input", "select", "textarea", "button"} and self.current_form is not None:
            name = attrs_dict.get("name")
            if name:
                self.current_form["fields"].append(name)

    def handle_endtag(self, tag: str) -> None:
        if tag.lower() == "title":
            self.in_title = False
        elif tag.lower() == "form":
            self.current_form = None

    def handle_data(self, data: str) -> None:
        if self.in_title:
            self.title_parts.append(data.strip())


def safe_target(base_url: str, current_url: str, href: str) -> str | None:
    """Return a relative allowlisted GET target, or None for every other URL."""
    base = urlparse(base_url)
    target = urlparse(urljoin(current_url, href))
    base_port = base.port or 443
    target_port = target.port or 443
    if (
        base.scheme.lower() != "https"
        or target.scheme.lower() != "https"
        or (target.hostname or "").lower() != (base.hostname or "").lower()
        or target_port != base_port
        or target.username is not None
        or target.password is not None
        or target.fragment
    ):
        return None

    path = target.path.rsplit("/", 1)[-1]
    expected_path = urlparse(urljoin(base_url.rstrip("/") + "/", path)).path
    if path not in SAFE_PATHS or target.path != expected_path:
        return None

    if path == "community_stats.php":
        try:
            query = parse_qs(target.query, keep_blank_values=True, strict_parsing=True)
        except ValueError:
            return None
        if set(query) != {"community_id"} or len(query["community_id"]) != 1:
            return None
        community_id = query["community_id"][0]
        if not re.fullmatch(r"[1-9][0-9]{0,8}", community_id):
            return None
        return path + "?community_id=" + community_id

    if target.query:
        return None
    return path


def explore(client, base_url: str, start_paths: list[str]) -> dict:
    queue = list(dict.fromkeys(start_paths))
    if any(path not in {"profile.php", "stats.php"} for path in queue):
        raise ValueError("مسیر آغازین باید profile.php یا stats.php باشد.")

    visited: set[str] = set()
    pages: list[dict] = []
    while queue and len(visited) < MAX_PAGES:
        path = queue.pop(0)
        if path in visited:
            continue
        visited.add(path)

        # The shared client's request is called without data: GET only.
        body, final_url, status = client.request(path)
        item = {"path": path.split("?", 1)[0], "status": status}
        if status != 200:
            pages.append(item)
            continue
        if len(body.encode("utf-8", errors="replace")) > MAX_BODY_BYTES:
            item["error"] = "response_too_large"
            pages.append(item)
            continue

        parser = PageParser()
        parser.feed(body)
        item["title"] = " ".join(part for part in parser.title_parts if part)[:160]
        item["links_discovered"] = 0
        item["forms"] = [
            {
                "method": form["method"],
                "action": (
                    urlparse(urljoin(final_url, form["action"])).path.rsplit("/", 1)[-1]
                    if form["action"] else item["path"]
                ),
                "field_names": sorted(set(form["fields"])),
                "submitted": False,
            }
            for form in parser.forms
        ]

        for href in parser.links:
            target = safe_target(base_url, final_url, href)
            if target and target not in visited and target not in queue:
                queue.append(target)
                item["links_discovered"] += 1
        pages.append(item)

    return {
        "mode": "read_only_get",
        "pages_checked": len(pages),
        "pages": pages,
        "excluded_pages": ["community.php", "archived_topics.php", "votes.php"],
        "note": "هیچ فرم یا درخواست تغییردهنده‌ای ارسال نشده و محتوای صفحات، رمزها یا توکن‌ها ذخیره نشده است.",
    }


def main() -> int:
    parser = argparse.ArgumentParser(description="کاوش فقط‌خواندنی صفحات امن دولت عشق")
    parser.add_argument("--base-url", required=True, help="نشانی HTTPS محیط آزمایشی")
    parser.add_argument(
        "--confirm-remote-host",
        help="برای میزبان راه دور، نام میزبان را دقیقاً تکرار کنید.",
    )
    parser.add_argument("--start", choices=("profile", "stats"), default="profile")
    parser.add_argument(
        "--output",
        default=str(Path(__file__).with_name("site_explorer_report.json")),
    )
    args = parser.parse_args()

    try:
        base_url = runner.validate_target(args.base_url, args.confirm_remote_host)
        accounts = runner.load_accounts()
        if not accounts:
            raise RuntimeError(
                "حساب آزمایشی محلی پیدا نشد؛ ابتدا ابزار site_smoke_test.py را آگاهانه اجرا کنید."
            )
        client = runner.SiteClient(base_url)
        client.login(accounts[-1])
        starts = ["profile.php"] if args.start == "profile" else ["stats.php"]
        report = explore(client, base_url, starts)
        output = Path(args.output)
        output.write_text(
            json.dumps(report, ensure_ascii=False, indent=2) + "\n",
            encoding="utf-8",
        )
        print(f"کاوش فقط‌خواندنی تمام شد: {report['pages_checked']} صفحه؛ گزارش: {output}")
        return 0
    except (OSError, ValueError, RuntimeError, json.JSONDecodeError) as exc:
        print(f"کاوش متوقف شد: {exc}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
