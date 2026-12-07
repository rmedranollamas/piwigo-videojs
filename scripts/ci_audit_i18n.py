#!/usr/bin/env python3
"""
Automated CI i18n validator for piwigo-videojs (all 31 locales).

Python 3.12 stdlib only — zero third-party dependencies.
Exits 0 only when all 31 locales pass every check with 0 errors and 0 warnings.
"""

from __future__ import annotations

import argparse
import json
import re
import signal
import subprocess
import sys
from collections import Counter, defaultdict
from html.parser import HTMLParser
from pathlib import Path

EXCLUDED_TOP_DIRS = frozenset({
    ".git",
    ".github",
    "language",
    "scripts",
    "tests",
    "vendor",
    "video-js-7",
})

# Standard Piwigo core strings supplied by common.lang.php / admin.lang.php.
PIWIGO_CORE_KEYS = frozenset({
    "Configuration",
    "Edit photo",
    "Information",
    "No",
    "Save Settings",
    "Search in sub-albums",
    "Simulation",
    "Submit",
    "Synchronize",
    "Synchronize metadata",
    "The photo was updated",
    "Yes",
    "Your configuration settings are saved",
    "only perform a simulation (no change in database will be made)",
    "reduce to single existing albums",
})

# Keys rendered as HTML body content (<small>/<p>) where <a href="..."> is intentional.
HTML_BODY_DESC_KEYS = frozenset({
    "SKIN_DESC",
    "CUSTOMCSS_DESC",
    "SYNC_DELETE_DESC",
})

# Baseline tooltip *_DESC keys checked even if unused in a future template refactor.
BASELINE_TOOLTIP_KEYS = frozenset({
    "PRELOAD_DESC",
    "CONTROLS_DESC",
    "AUTOPLAY_DESC",
    "LOOP_DESC",
    "VOLUME_DESC",
    "LANGUAGE_DESC",
    "METADATA_DESC",
    "PLAYER_DESC",
    "HEIGHT_DESC",
    "UPSCALE_DESC",
    "ZOOMROTATE_DESC",
    "THUMBNAILS_DESC",
    "WATERMARK_DESC",
    "RESOLUTION_DESC",
    "SYNC_METADATA_DESC",
    "SYNC_REPRESENTATIVES_DESC",
    "SYNC_POSTER_DESC",
    "SYNC_POSTEROVERWRITE_DESC",
    "SYNC_OUTPUT_DESC",
    "SYNC_POSTEROVERLAY_DESC",
    "SYNC_THUMBSEC_DESC",
    "SYNC_THUMBOVERWRITE_DESC",
    "SYNC_THUMBSIZE_DESC",
})

# Known-removed orphan/stale keys that must never reappear in any locale.
FORBIDDEN_STALE_KEYS = frozenset({
    "SYNC_DATABASE",
    "WIDTH",
    "WIDTH_DESC",
})

LEXIGLOT_SENTINELS = (
    "alterar idioma",
    "change reference language",
    "inglês [reino unido]",
    "[united kingdom]",
)

SMART_QUOTE_CHARS = ("„", "“", "”", "«", "»", "‘", "’")

PRINTF_RE = re.compile(
    r"%(?:\d+\$)?[+-]?(?:0|'.)?-?\d*(?:\.\d+)?[bcdeEfFgGosuxX%]"
)
PHP_TR_RE = re.compile(
    r"(?:\b|\\)l10n(?:_dec)?\s*\(\s*('(?:\\.|[^'\\])*'|\"(?:\\.|[^\"\\])*\")"
    r"|\b(?:self::|\$this->)t\s*\(\s*('(?:\\.|[^'\\])*'|\"(?:\\.|[^\"\\])*\")"
)
SMARTY_TR_RE = re.compile(
    r"\{('(?:\\.|[^'\\])*'|\"(?:\\.|[^\"\\])*\")\|@?translate(?:\|[^}]*)?\}"
)
KEY_ASSIGN_RE = re.compile(
    r"^\s*\$lang\[('(?:\\.|[^'\\])*'|\"(?:\\.|[^\"\\])*\")\]\s*="
)
ANCHOR_TAG_RE = re.compile(r"<a\b[^>]*>", re.IGNORECASE)
BROKEN_URL_SPACE_RE = re.compile(r"https?:\s+/|https?:/\s+/", re.IGNORECASE)
HREF_ATTR_RE = re.compile(r"""\bhref\s*=\s*("([^"]*)"|'([^']*)'|([^\s>]+))""", re.IGNORECASE)
TARGET_ATTR_RE = re.compile(r"""\btarget\s*=\s*("([^"]*)"|'([^']*)'|([^\s>]+))""", re.IGNORECASE)
HTML_ATTR_CONTEXT_RE = re.compile(r"""\b(?:title|alt|value|data-confirm)\s*=\s*"[^"]*$""", re.IGNORECASE)


class TagBalanceParser(HTMLParser):
    """Validates HTML tag nesting and balance inside translated strings."""

    VOID_TAGS = frozenset({
        "area", "base", "br", "col", "embed", "hr", "img",
        "input", "link", "meta", "param", "source", "track", "wbr",
    })

    def __init__(self) -> None:
        super().__init__(convert_charrefs=False)
        self.stack: list[str] = []
        self.errors: list[str] = []

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        t = tag.lower()
        if t not in self.VOID_TAGS:
            self.stack.append(t)

    def handle_startendtag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        # Self-closing tags such as <br/> are valid void elements and do not push onto stack.
        return

    def handle_endtag(self, tag: str) -> None:
        t = tag.lower()
        if t in self.VOID_TAGS:
            self.errors.append(f"closing void tag </{t}>")
            return
        if not self.stack:
            self.errors.append(f"unexpected </{t}>")
        elif self.stack[-1] == t:
            self.stack.pop()
        elif t in self.stack:
            self.errors.append(f"mismatched </{t}> (expected </{self.stack[-1]}>)")
            while self.stack and self.stack[-1] != t:
                self.stack.pop()
            if self.stack:
                self.stack.pop()
        else:
            self.errors.append(f"stray </{t}>")

    def finalize(self) -> list[str]:
        for unclosed in reversed(self.stack):
            self.errors.append(f"unclosed <{unclosed}>")
        return self.errors


def unquote_literal(raw: str) -> str:
    quote = raw[0]
    inner = raw[1:-1]
    if quote == "'":
        return inner.replace("\\'", "'").replace("\\\\", "\\")
    return inner.replace('\\"', '"').replace("\\\\", "\\")


def check_html_balance(value: str) -> list[str]:
    parser = TagBalanceParser()
    try:
        parser.feed(value)
        parser.close()
    except Exception as exc:  # pragma: no cover - defensive
        return [f"HTML parse error: {exc}"]
    return parser.finalize()


def extract_printf_specifiers(value: str) -> list[str]:
    return [spec for spec in PRINTF_RE.findall(value) if spec != "%%"]


def scan_codebase_keys(repo: Path) -> tuple[dict[str, list[str]], set[str]]:
    """Return (active_key -> [file:line], keys_used_in_html_attributes)."""
    active_usages: dict[str, list[str]] = defaultdict(list)
    attr_keys: set[str] = set()

    for path in sorted(repo.rglob("*")):
        if not path.is_file():
            continue
        rel = path.relative_to(repo)
        if rel.parts[0] in EXCLUDED_TOP_DIRS:
            continue
        if path.suffix not in (".php", ".tpl"):
            continue

        text = path.read_text(encoding="utf-8", errors="replace")
        in_block_comment = False
        for lineno, line in enumerate(text.splitlines(), 1):
            stripped = line.strip()
            if path.suffix == ".php":
                if stripped.startswith("/*"):
                    in_block_comment = True
                is_comment = (
                    in_block_comment
                    or stripped.startswith("//")
                    or stripped.startswith("#")
                    or stripped.startswith("*")
                )
                if "*/" in stripped:
                    in_block_comment = False
                if is_comment:
                    continue
                for m in PHP_TR_RE.finditer(line):
                    raw = m.group(1) or m.group(2)
                    key = unquote_literal(raw)
                    active_usages[key].append(f"{rel.as_posix()}:{lineno}")
                    if HTML_ATTR_CONTEXT_RE.search(line[: m.start()]):
                        attr_keys.add(key)
            else:
                if stripped.startswith("<!--") or stripped.startswith("{*"):
                    continue
                for m in SMARTY_TR_RE.finditer(line):
                    key = unquote_literal(m.group(1))
                    active_usages[key].append(f"{rel.as_posix()}:{lineno}")
                    if HTML_ATTR_CONTEXT_RE.search(line[: m.start()]):
                        attr_keys.add(key)

    return active_usages, attr_keys


def php_lint_file(php_file: Path) -> tuple[bool, str]:
    proc = subprocess.run(
        ["php", "-d", "display_errors=1", "-d", "error_reporting=-1", "-l", str(php_file)],
        capture_output=True,
        text=True,
        check=False,
    )
    msg = (proc.stdout + proc.stderr).strip()
    return proc.returncode == 0, msg


def load_php_lang_catalog(lang_file: Path) -> tuple[dict[str, str] | None, list[str]]:
    """Evaluate a plugin.lang.php file in PHP and return ($lang dict, runtime errors)."""
    code = (
        "$lang = array();"
        "$__errs = array();"
        "set_error_handler(function($no, $str, $f, $l) use (&$__errs) {"
        "  $__errs[] = \"$no:$str:$l\";"
        "  return true;"
        "});"
        "ob_start();"
        "include $argv[1];"
        "$__out = ob_get_clean();"
        "echo json_encode(array('lang' => $lang, 'errors' => $__errs, 'output' => $__out), JSON_UNESCAPED_UNICODE);"
    )
    proc = subprocess.run(
        ["php", "-d", "display_errors=1", "-d", "error_reporting=-1", "-r", code, "--", str(lang_file)],
        capture_output=True,
        text=True,
        check=False,
    )
    if proc.returncode != 0:
        return None, [f"PHP include failed (exit {proc.returncode}): {(proc.stdout + proc.stderr).strip()}"]
    try:
        payload = json.loads(proc.stdout)
    except json.JSONDecodeError as exc:
        return None, [f"Invalid JSON from PHP loader: {exc} (stdout={proc.stdout!r})"]

    errs: list[str] = []
    if payload.get("errors"):
        errs.append(f"PHP runtime warnings/errors: {payload['errors']}")
    if payload.get("output"):
        errs.append(f"Stray stdout bytes emitted on include: {payload['output']!r}")
    lang = payload.get("lang")
    if not isinstance(lang, dict):
        return None, errs + [f"$lang is not an associative array (got {type(lang).__name__})"]
    return lang, errs


def check_text_hygiene(path: Path, is_php: bool) -> tuple[str | None, list[str]]:
    """Validate UTF-8, zero BOM, clean LF line endings, and PHP closing-tag hygiene."""
    errs: list[str] = []
    if not path.is_file():
        return None, [f"missing file: {path.name}"]

    raw = path.read_bytes()
    if len(raw) == 0:
        errs.append(f"{path.name}: file is empty")
    if raw.startswith(b"\xef\xbb\xbf"):
        errs.append(f"{path.name}: contains UTF-8 BOM")
    try:
        text = raw.decode("utf-8")
    except UnicodeDecodeError as exc:
        return None, errs + [f"{path.name}: invalid UTF-8 ({exc})"]

    if "\r\n" in text:
        errs.append(f"{path.name}: contains CRLF line endings (expected LF)")
    elif "\r" in text:
        errs.append(f"{path.name}: contains stray CR characters")

    if is_php and text.rstrip().endswith("?>"):
        errs.append(f"{path.name}: contains trailing closing PHP tag '?>'")

    return text, errs


def find_duplicate_keys(php_text: str) -> dict[str, list[int]]:
    key_lines: dict[str, list[int]] = defaultdict(list)
    for lineno, line in enumerate(php_text.splitlines(), 1):
        m = KEY_ASSIGN_RE.match(line)
        if m:
            key = unquote_literal(m.group(1))
            key_lines[key].append(lineno)
    return {k: lines for k, lines in key_lines.items() if len(lines) > 1}


def validate_anchor_tags(key: str, value: str) -> list[str]:
    errs: list[str] = []
    for m in ANCHOR_TAG_RE.finditer(value):
        tag = m.group(0)
        found_smart = [ch for ch in SMART_QUOTE_CHARS if ch in tag]
        if found_smart:
            errs.append(
                f"{key}: broken <a> tag contains typographic/smart quote(s) {found_smart}: {tag}"
            )
            continue

        href_match = HREF_ATTR_RE.search(tag)
        if not href_match:
            errs.append(f"{key}: <a> tag missing href attribute: {tag}")
        else:
            raw_attr = href_match.group(1)
            href_val = (
                href_match.group(2)
                if href_match.group(2) is not None
                else href_match.group(3)
                if href_match.group(3) is not None
                else href_match.group(4)
                or ""
            )
            if not (raw_attr.startswith('"') and raw_attr.endswith('"')):
                errs.append(f"{key}: <a> href must use ASCII double quotes: {tag}")
            if any(ch.isspace() for ch in href_val):
                errs.append(f"{key}: <a> href contains whitespace: {href_val!r}")
            elif not href_val.startswith(("https://", "http://")):
                errs.append(f"{key}: <a> href must use an absolute https:// URL (got {href_val!r})")

        target_match = TARGET_ATTR_RE.search(tag)
        if target_match:
            raw_target = target_match.group(1)
            target_val = (
                target_match.group(2)
                if target_match.group(2) is not None
                else target_match.group(3)
                if target_match.group(3) is not None
                else target_match.group(4)
                or ""
            )
            if not (raw_target.startswith('"') and raw_target.endswith('"')):
                errs.append(f"{key}: <a> target must use ASCII double quotes: {tag}")
            elif target_val != "_blank":
                errs.append(f"{key}: unexpected <a> target value {target_val!r}")

    if BROKEN_URL_SPACE_RE.search(value):
        errs.append(f"{key}: broken whitespace inside URL scheme: {value!r}")

    return errs


def run_audit(repo: Path) -> int:
    lang_dir = repo / "language"
    if not lang_dir.is_dir():
        print(f"ERROR: language directory not found at {lang_dir}", file=sys.stderr)
        return 1

    locales = sorted(p.name for p in lang_dir.iterdir() if p.is_dir())
    if "en_UK" not in locales:
        print("ERROR: master locale en_UK not found under language/", file=sys.stderr)
        return 1

    errors: list[str] = []
    warnings: list[str] = []
    stats: dict[str, int] = defaultdict(int)

    # 1. Lint language/index.php
    root_idx = lang_dir / "index.php"
    if root_idx.is_file():
        ok, msg = php_lint_file(root_idx)
        if not ok:
            errors.append(f"[language/index.php] php -l failed: {msg}")

    # 2. Scan codebase translation keys & HTML attribute contexts
    active_usages, dynamic_attr_keys = scan_codebase_keys(repo)
    tooltip_keys = set(dynamic_attr_keys) | set(BASELINE_TOOLTIP_KEYS)

    # 3. Load en_UK master catalog first
    en_file = lang_dir / "en_UK" / "plugin.lang.php"
    en_lang, en_load_errs = load_php_lang_catalog(en_file)
    if en_lang is None:
        for e in en_load_errs:
            errors.append(f"[en_UK] {e}")
        print("\n".join(errors), file=sys.stderr)
        return 1

    en_keys = set(en_lang.keys())
    for k in en_keys:
        if k.endswith("_DESC") and k not in HTML_BODY_DESC_KEYS:
            tooltip_keys.add(k)
    en_printf = {k: Counter(extract_printf_specifiers(v)) for k, v in en_lang.items()}

    # 4. Missing key check: every active non-core codebase key must exist in en_UK
    missing_in_en = sorted(set(active_usages.keys()) - en_keys - PIWIGO_CORE_KEYS)
    for mk in missing_in_en:
        locs = ", ".join(active_usages[mk][:3])
        errors.append(f"[en_UK] missing plugin translation key {mk!r} (used at {locs})")
        stats["missing_en_keys"] += 1

    # 5. Validate all 31 locales
    descriptions: dict[str, str] = {}
    lint_passed = 0

    for loc in locales:
        loc_dir = lang_dir / loc
        plang = loc_dir / "plugin.lang.php"
        desc_file = loc_dir / "description.txt"
        idx_file = loc_dir / "index.php"

        # 5a. PHP lint on plugin.lang.php & index.php
        ok, msg = php_lint_file(plang)
        if ok:
            lint_passed += 1
        else:
            errors.append(f"[{loc}] php -l failed on plugin.lang.php: {msg}")
            stats["php_lint_errors"] += 1

        if idx_file.is_file():
            idx_ok, idx_msg = php_lint_file(idx_file)
            if not idx_ok:
                errors.append(f"[{loc}] php -l failed on index.php: {idx_msg}")
                stats["php_lint_errors"] += 1

        # 5b. UTF-8 / BOM / LF / closing tag hygiene
        php_text, php_hygiene_errs = check_text_hygiene(plang, is_php=True)
        for err in php_hygiene_errs:
            errors.append(f"[{loc}] {err}")
            stats["hygiene_errors"] += 1

        desc_text, desc_hygiene_errs = check_text_hygiene(desc_file, is_php=False)
        for err in desc_hygiene_errs:
            errors.append(f"[{loc}] {err}")
            stats["hygiene_errors"] += 1
        if desc_text is not None:
            descriptions[loc] = desc_text.strip()

        # 5c. Duplicate $lang[...] keys
        if php_text is not None:
            dups = find_duplicate_keys(php_text)
            for dk, dlines in sorted(dups.items()):
                errors.append(
                    f"[{loc}] duplicate key $lang[{dk!r}] defined on lines {dlines}"
                )
                stats["duplicate_keys"] += 1

        # 5d. Runtime PHP load & per-value validations
        lm, load_errs = load_php_lang_catalog(plang)
        for err in load_errs:
            errors.append(f"[{loc}] {err}")
            stats["php_runtime_errors"] += 1
        if lm is None:
            continue

        # 5e. Forbidden stale keys & keys absent from en_UK
        for fk in sorted(set(lm.keys()) & FORBIDDEN_STALE_KEYS):
            errors.append(f"[{loc}] forbidden stale/orphan key {fk!r} present")
            stats["stale_keys"] += 1

        if loc != "en_UK":
            extra_keys = sorted(set(lm.keys()) - en_keys - FORBIDDEN_STALE_KEYS)
            for ek in extra_keys:
                errors.append(f"[{loc}] extra key {ek!r} not present in en_UK")
                stats["extra_keys"] += 1

        # 5f. Per-entry checks
        for key, value in sorted(lm.items()):
            if not isinstance(value, str):
                errors.append(f"[{loc}] {key}: non-string value ({type(value).__name__})")
                stats["type_errors"] += 1
                continue

            # Raw ASCII double quotes inside tooltip/HTML attribute keys
            if key in tooltip_keys and '"' in value:
                errors.append(
                    f"[{loc}] {key}: raw unescaped ASCII double quote '\"' in tooltip/attribute value: {value!r}"
                )
                stats["raw_attr_quotes"] += 1

            # HTML tag balance
            html_errs = check_html_balance(value)
            for herr in html_errs:
                errors.append(f"[{loc}] {key}: {herr} in {value!r}")
                stats["html_errors"] += 1

            # Broken <a> tags, smart quotes in href/target, spaces in URLs
            for aerr in validate_anchor_tags(key, value):
                errors.append(f"[{loc}] {aerr}")
                stats["broken_links"] += 1

            # Embedded newlines inside single-line translation strings
            if "\n" in value or "\r" in value:
                errors.append(
                    f"[{loc}] {key}: unexpected embedded newline in translation value: {value!r}"
                )
                stats["embedded_newlines"] += 1

            # Plaintext http:// links inside $lang[...] values
            if re.search(r"http://", value, re.IGNORECASE):
                count = len(re.findall(r"http://", value, re.IGNORECASE))
                errors.append(
                    f"[{loc}] {key}: contains {count} plaintext http:// link(s): {value!r}"
                )
                stats["http_links"] += count

            # Lexiglot UI artifact paste detection
            lowered = value.lower()
            for sentinel in LEXIGLOT_SENTINELS:
                if sentinel in lowered:
                    errors.append(
                        f"[{loc}] {key}: contains Lexiglot UI sentinel {sentinel!r}: {value!r}"
                    )
                    stats["lexiglot_pastes"] += 1
                    break

            # sprintf / printf placeholder parity against en_UK
            if key in en_printf:
                loc_specs = Counter(extract_printf_specifiers(value))
                if loc_specs != en_printf[key]:
                    errors.append(
                        f"[{loc}] {key}: printf specifier mismatch (expected {dict(en_printf[key])}, got {dict(loc_specs)})"
                    )
                    stats["printf_mismatches"] += 1

        # 5g. pt_PT semantic inversion guard (BUG-I18N-001)
        if loc == "pt_PT":
            w_poster = lm.get("VIDEOS_W_POSTER", "")
            wo_poster = lm.get("VIDEOS_WO_POSTER", "")
            if not re.search(r"\bcom\b", w_poster, re.IGNORECASE) or re.search(
                r"\bsem\b", w_poster, re.IGNORECASE
            ):
                errors.append(
                    f"[pt_PT] VIDEOS_W_POSTER semantically invalid/inverted: {w_poster!r}"
                )
                stats["semantic_inversions"] += 1
            if not re.search(r"\bsem\b", wo_poster, re.IGNORECASE) or re.search(
                r"\bcom\b", wo_poster, re.IGNORECASE
            ):
                errors.append(
                    f"[pt_PT] VIDEOS_WO_POSTER semantically invalid: {wo_poster!r}"
                )
                stats["semantic_inversions"] += 1
            if w_poster == wo_poster:
                errors.append("[pt_PT] VIDEOS_W_POSTER and VIDEOS_WO_POSTER must differ")
                stats["semantic_inversions"] += 1

    # 6. zh_TW description.txt must not be a Simplified Chinese copy of zh_CN
    if "zh_TW" in descriptions and "zh_CN" in descriptions:
        if descriptions["zh_TW"] == descriptions["zh_CN"]:
            errors.append(
                f"[zh_TW] description.txt duplicates Simplified Chinese zh_CN ({descriptions['zh_TW']!r})"
            )
            stats["description_defects"] += 1

    # Summary output
    print("=== piwigo-videojs CI i18n Audit ===")
    print(f"Locales audited:        {len(locales)}")
    print(f"PHP -l passed:          {lint_passed}/{len(locales)}")
    print(f"en_UK master keys:      {len(en_keys)}")
    print(f"Codebase active keys:   {len(active_usages)} ({len(PIWIGO_CORE_KEYS)} Piwigo core allowlisted)")
    print(f"Tooltip/attr keys:      {len(tooltip_keys)}")
    print(f"Errors:                 {len(errors)}")
    print(f"Warnings:               {len(warnings)}")

    if stats:
        print("\nDefect breakdown:")
        for category, count in sorted(stats.items()):
            print(f"  - {category}: {count}")

    if errors:
        print("\nDetailed errors:")
        for err in errors:
            print(f"  FAIL: {err}")

    if warnings:
        print("\nDetailed warnings:")
        for warn in warnings:
            print(f"  WARN: {warn}")

    if not errors and not warnings:
        print("\n[OK] All 31 locales passed every i18n CI gate with 0 errors and 0 warnings.")
        return 0

    return 1


def main() -> int:
    if hasattr(signal, "SIGPIPE"):
        signal.signal(signal.SIGPIPE, signal.SIG_DFL)
    parser = argparse.ArgumentParser(
        description="Validate all 31 piwigo-videojs locale catalogs for CI."
    )
    parser.add_argument(
        "--repo",
        type=Path,
        default=Path(__file__).resolve().parent.parent,
        help="Path to the piwigo-videojs repository root.",
    )
    args = parser.parse_args()
    return run_audit(args.repo.resolve())


if __name__ == "__main__":
    sys.exit(main())
