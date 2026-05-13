#!/usr/bin/env python3
"""
import-serials.py — One-time CSV bulk import of `mikrotik_serial` onto
UISP CRM Services.

Designed for Bradford Broadband's two production UISP instances
(V1.75 and V2.4.155). The /crm/api/v1.0 path and App Key auth are
stable across both versions; this script targets that common surface.

See docs/serial-import-csv.md for the format spec and prereqs (custom
attribute creation, App Key setup, version paths).

Usage:
    UISP_BASE_URL="https://uisp.example.com/crm/api/v1.0" \\
    UISP_APP_KEY="..." \\
    python import-serials.py --csv serials.csv --dry-run

    UISP_BASE_URL="..." UISP_APP_KEY="..." \\
    python import-serials.py --csv serials.csv --apply

Dependencies: Python 3.8+ and `requests`. Install with:
    pip install requests

Why Python and not PHP (matching the rest of the project)?
This is a one-shot operational tool, not part of the runtime stack.
Python's csv module and requests library make a clean, dependency-light
CLI. If you'd rather have it in PHP for consistency, the logic is
straightforward to port — happy to do that.
"""

from __future__ import annotations

import argparse
import csv
import logging
import os
import re
import sys
import time
from dataclasses import dataclass, field
from pathlib import Path
from typing import Optional

try:
    import requests
except ImportError:
    sys.stderr.write("This script requires `requests`. Install with: pip install requests\n")
    sys.exit(2)


SERIAL_RE = re.compile(r"^[A-Za-z0-9]{6,32}$")
REQUEST_TIMEOUT = 30  # seconds — UISP can be slow on larger instances


@dataclass
class Row:
    line_no: int
    service_id: Optional[int]
    client_id: Optional[int]
    service_label: Optional[str]
    mikrotik_serial: str
    notes: str = ""

    @classmethod
    def from_csv(cls, line_no: int, raw: dict) -> "Row":
        def opt_int(s: str) -> Optional[int]:
            s = (s or "").strip()
            return int(s) if s else None

        return cls(
            line_no=line_no,
            service_id=opt_int(raw.get("service_id", "")),
            client_id=opt_int(raw.get("client_id", "")),
            service_label=(raw.get("service_label") or "").strip() or None,
            mikrotik_serial=(raw.get("mikrotik_serial") or "").strip(),
            notes=(raw.get("notes") or "").strip(),
        )


@dataclass
class Result:
    line_no: int
    status: str            # "OK" | "SKIP" | "ERR"
    service_id: Optional[int]
    message: str = ""


class UispClient:
    def __init__(self, base_url: str, app_key: str):
        if not base_url or not app_key:
            raise ValueError("UISP_BASE_URL and UISP_APP_KEY must be set")
        self.base_url = base_url.rstrip("/")
        self.session = requests.Session()
        self.session.headers.update({
            "X-Auth-App-Key": app_key,
            "Content-Type": "application/json",
            "Accept": "application/json",
        })

    def get_service(self, service_id: int) -> dict:
        r = self.session.get(
            f"{self.base_url}/services/{service_id}",
            timeout=REQUEST_TIMEOUT,
        )
        r.raise_for_status()
        return r.json()

    def list_client_services(self, client_id: int) -> list[dict]:
        r = self.session.get(
            f"{self.base_url}/clients/services",
            params={"clientId": client_id},
            timeout=REQUEST_TIMEOUT,
        )
        r.raise_for_status()
        return r.json()

    def patch_service_attributes(self, service_id: int, attributes: list[dict]) -> dict:
        r = self.session.patch(
            f"{self.base_url}/services/{service_id}",
            json={"attributes": attributes},
            timeout=REQUEST_TIMEOUT,
        )
        r.raise_for_status()
        return r.json()


def resolve_service_id(client: UispClient, row: Row) -> int:
    if row.service_id is not None:
        return row.service_id

    if not row.client_id or not row.service_label:
        raise ValueError(
            "row needs either service_id, or both client_id and service_label"
        )

    services = client.list_client_services(row.client_id)
    matches = [
        s for s in services
        if (s.get("name") or "").strip() == row.service_label
        or (s.get("fullAddress") or "").strip() == row.service_label
    ]

    if not matches:
        raise ValueError(
            f"no service for client_id={row.client_id} matched label={row.service_label!r}"
        )
    if len(matches) > 1:
        raise ValueError(
            f"client_id={row.client_id} has {len(matches)} services matching "
            f"label={row.service_label!r}; disambiguate with service_id"
        )
    return int(matches[0]["id"])


def merge_serial(existing_attrs: list[dict], serial: str) -> tuple[list[dict], str]:
    """
    Build the new attributes list. Returns (attributes, action) where action
    is "set" (attribute was absent), "noop" (already correct), or "overwrite"
    (existing value differs).
    """
    new_attrs = []
    found = False
    action = "set"
    for a in existing_attrs or []:
        if a.get("key") == "mikrotik_serial":
            found = True
            if (a.get("value") or "") == serial:
                action = "noop"
            else:
                action = "overwrite"
            new_attrs.append({"key": "mikrotik_serial", "value": serial})
        else:
            # preserve every other attribute exactly
            new_attrs.append({k: a.get(k) for k in ("key", "value") if k in a})
    if not found:
        new_attrs.append({"key": "mikrotik_serial", "value": serial})
    return new_attrs, action


def validate_row(row: Row) -> Optional[str]:
    if not row.mikrotik_serial:
        return "mikrotik_serial is empty"
    if not SERIAL_RE.match(row.mikrotik_serial):
        return (
            f"mikrotik_serial={row.mikrotik_serial!r} doesn't look like a "
            "MikroTik serial (expected alphanumeric, 6–32 chars)"
        )
    if row.service_id is None and not (row.client_id and row.service_label):
        return "need either service_id, or both client_id and service_label"
    return None


def process_row(
    client: UispClient,
    row: Row,
    apply_changes: bool,
    allow_overwrite: bool,
) -> Result:
    err = validate_row(row)
    if err:
        return Result(row.line_no, "ERR", row.service_id, err)

    try:
        service_id = resolve_service_id(client, row)
    except ValueError as e:
        return Result(row.line_no, "ERR", row.service_id, str(e))
    except requests.HTTPError as e:
        return Result(row.line_no, "ERR", row.service_id, f"service lookup HTTP {e}")

    try:
        service = client.get_service(service_id)
    except requests.HTTPError as e:
        return Result(row.line_no, "ERR", service_id, f"GET service HTTP {e}")

    existing_attrs = service.get("attributes") or []
    new_attrs, action = merge_serial(existing_attrs, row.mikrotik_serial)

    if action == "noop":
        return Result(row.line_no, "SKIP", service_id, "already set to this value")

    if action == "overwrite" and not allow_overwrite:
        return Result(
            row.line_no,
            "ERR",
            service_id,
            "mikrotik_serial already set to a different value; pass --allow-overwrite to replace",
        )

    if not apply_changes:
        return Result(
            row.line_no,
            "OK",
            service_id,
            f"DRY-RUN would {action} mikrotik_serial={row.mikrotik_serial}",
        )

    try:
        client.patch_service_attributes(service_id, new_attrs)
    except requests.HTTPError as e:
        return Result(row.line_no, "ERR", service_id, f"PATCH HTTP {e}")

    return Result(row.line_no, "OK", service_id, f"{action} mikrotik_serial={row.mikrotik_serial}")


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--csv", required=True, type=Path, help="Path to input CSV")
    grp = parser.add_mutually_exclusive_group(required=True)
    grp.add_argument("--dry-run", action="store_true", help="Validate and report what WOULD happen; no changes")
    grp.add_argument("--apply", action="store_true", help="Actually PATCH UISP")
    parser.add_argument("--allow-overwrite", action="store_true",
                        help="If a Service already has a different mikrotik_serial, replace it. "
                             "Default is to refuse and log ERR.")
    parser.add_argument("--log", type=Path, default=None,
                        help="Path to result log. Default: ./import-serials-<timestamp>.log")
    args = parser.parse_args()

    log_path = args.log or Path(f"import-serials-{time.strftime('%Y%m%d-%H%M%S')}.log")
    logging.basicConfig(
        level=logging.INFO,
        format="%(asctime)s %(levelname)s %(message)s",
        handlers=[logging.FileHandler(log_path), logging.StreamHandler(sys.stdout)],
    )
    log = logging.getLogger("import-serials")
    log.info("starting; dry_run=%s allow_overwrite=%s csv=%s",
             args.dry_run, args.allow_overwrite, args.csv)

    try:
        client = UispClient(
            base_url=os.environ.get("UISP_BASE_URL", ""),
            app_key=os.environ.get("UISP_APP_KEY", ""),
        )
    except ValueError as e:
        log.error("%s", e)
        return 2

    apply_changes = args.apply

    counts = {"OK": 0, "SKIP": 0, "ERR": 0}

    with args.csv.open(newline="", encoding="utf-8-sig") as fh:
        reader = csv.DictReader(fh)
        for line_no, raw in enumerate(reader, start=2):  # 1 is header
            row = Row.from_csv(line_no, raw)
            res = process_row(client, row, apply_changes, args.allow_overwrite)
            counts[res.status] += 1
            log.info(
                "%s line=%d service_id=%s %s",
                res.status,
                res.line_no,
                res.service_id if res.service_id is not None else "?",
                res.message,
            )

    log.info("done: OK=%d SKIP=%d ERR=%d (log: %s)",
             counts["OK"], counts["SKIP"], counts["ERR"], log_path)

    return 0 if counts["ERR"] == 0 else 1


if __name__ == "__main__":
    sys.exit(main())
