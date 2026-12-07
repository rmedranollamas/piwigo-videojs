#!/usr/bin/env python3
"""
CI Security, Template/CSP/CSRF, Directory Guard, Repo Bloat, and PHP Duplication Gates
for piwigo-videojs.

Uses Python 3.12 standard library only (zero third-party pip dependencies) plus PHP's
built-in Zend Engine tokenizer (`token_get_all`) for accurate AST-level PHP scanning.

Exit codes:
  0 — All 5 gates PASSED
  1 — One or more gates FAILED
"""

from __future__ import annotations

import json
import os
import re
import subprocess
import sys
from collections import defaultdict
from dataclasses import dataclass, field
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parent.parent

EXCLUDED_DIRS = {".git", "vendor", "tests", "scripts", ".github", ".phpunit.cache"}

# Gate 1: Forbidden global PHP functions (evaluated via Zend tokenizer, ignoring comments/strings/methods)
FORBIDDEN_PHP_FUNCTIONS = {
    "shell_exec",
    "exec",
    "system",
    "passthru",
    "popen",
    "pcntl_exec",
    "safe_unserialize",
    "putenv",
    "create_function",
    "extract",
    "get_gallery_home_url",
}

ALLOWED_PROC_OPEN_FILE = "src/Security/ProcessRunner.php"
ALLOWED_UNSERIALIZE_FILE = "src/Security/MetadataCodec.php"

# Gate 2: CSRF-protected admin pairs
REQUIRED_CSRF_TEMPLATES = (
    "admin/admin_config.tpl",
    "admin/admin_sync.tpl",
    "admin/admin_photo.tpl",
)
REQUIRED_CSRF_PHP_FILES = (
    "admin/admin_config.php",
    "admin/admin_sync.php",
    "admin/admin_photo.php",
)

# Gate 4: Footprint caps (aligned with coordinator decision #99 and Volume IX §9.4.1)
MAX_VENDORED_BYTES = 1 * 1024 * 1024  # 1.0 MiB for video-js-7/
MAX_PRODUCTION_BYTES = 2 * 1024 * 1024  # 2.0 MiB for total production plugin tree

FORBIDDEN_LEGACY_TEMPLATES = {
    "template/vjs-4-player.tpl",
    "template/vjs-5-player.tpl",
    "template/vjs-6-player.tpl",
    "template/vjs-7-player.tpl",
    "template/html5-player.tpl",
}

# Gate 5: Type-1 inter-file PHP duplication thresholds (SonarQube-standard 10-line block window)
DUP_MIN_LINES = 10
DUP_MIN_CHARS = 160
MAX_INTERFILE_DUP_PCT = 5.0


@dataclass
class GateResult:
    name: str
    passed: bool
    summary: str
    details: list[str] = field(default_factory=list)
    errors: list[str] = field(default_factory=list)


def is_excluded_part(part: str) -> bool:
    return part in EXCLUDED_DIRS or part.startswith(".phpunit")


def is_excluded_path(rel_path: Path) -> bool:
    return any(is_excluded_part(part) for part in rel_path.parts)


def list_production_php_files() -> list[str]:
    files: list[str] = []
    for path in REPO_ROOT.rglob("*.php"):
        rel = path.relative_to(REPO_ROOT)
        if not is_excluded_path(rel):
            files.append(rel.as_posix())
    return sorted(files)


def list_production_tpl_files() -> list[str]:
    files: list[str] = []
    for path in REPO_ROOT.rglob("*.tpl"):
        rel = path.relative_to(REPO_ROOT)
        if not is_excluded_path(rel):
            files.append(rel.as_posix())
    return sorted(files)


def php_tokenize_batch(rel_paths: list[str]) -> dict[str, list[list[object]]]:
    """Tokenize a batch of PHP files via PHP's built-in Zend tokenizer."""
    php_code = r"""
    $files = json_decode(file_get_contents('php://stdin'), true);
    $out = [];
    foreach ($files as $rel => $abs) {
        $src = file_get_contents($abs);
        if ($src === false) {
            fwrite(STDERR, "Failed to read $abs\n");
            exit(2);
        }
        $raw = token_get_all($src);
        $toks = [];
        $curLine = 1;
        foreach ($raw as $t) {
            if (is_array($t)) {
                $toks[] = [token_name($t[0]), $t[1], $t[2]];
                $curLine = $t[2] + substr_count($t[1], "\n");
            } else {
                $toks[] = [$t, $t, $curLine];
                $curLine += substr_count($t, "\n");
            }
        }
        $out[$rel] = $toks;
    }
    echo json_encode($out, JSON_THROW_ON_ERROR);
    """
    payload = {rel: str(REPO_ROOT / rel) for rel in rel_paths}
    proc = subprocess.run(
        ["php", "-r", php_code],
        input=json.dumps(payload),
        text=True,
        capture_output=True,
        check=True,
    )
    return json.loads(proc.stdout)


def extract_global_call_name(tok_type: str, tok_val: str) -> str | None:
    """Return normalized lowercase global function name for T_STRING or root T_NAME_FULLY_QUALIFIED."""
    if tok_type == "T_STRING":
        return tok_val.lower()
    if tok_type == "T_NAME_FULLY_QUALIFIED":
        stripped = tok_val.lstrip("\\")
        if "\\" not in stripped:
            return stripped.lower()
    return None


def extract_call_arg_tokens(sig_tokens: list[tuple[str, str, int]], open_paren_idx: int) -> list[tuple[str, str, int]]:
    """Return all significant tokens strictly inside the balanced (...) starting at open_paren_idx."""
    depth = 0
    args: list[tuple[str, str, int]] = []
    for idx in range(open_paren_idx, len(sig_tokens)):
        ttype = sig_tokens[idx][0]
        if ttype == "(":
            depth += 1
            if depth == 1:
                continue
        elif ttype == ")":
            depth -= 1
            if depth == 0:
                break
        if depth >= 1:
            args.append(sig_tokens[idx])
    return args


def has_allowed_classes_false(arg_tokens: list[tuple[str, str, int]]) -> bool:
    """Verify tokenized unserialize() arguments explicitly pass 'allowed_classes' => false and never override it."""
    found = False
    for i in range(len(arg_tokens) - 2):
        t0, v0, _ = arg_tokens[i]
        t1, _, _ = arg_tokens[i + 1]
        t2, v2, _ = arg_tokens[i + 2]
        if t0 == "T_CONSTANT_ENCAPSED_STRING" and v0.strip("'\"") == "allowed_classes" and t1 == "T_DOUBLE_ARROW":
            val_name = extract_global_call_name(t2, v2)
            if val_name != "false":
                return False
            found = True
    return found


# ---------------------------------------------------------------------------
# Gate 1: Dangerous PHP Sinks Gate
# ---------------------------------------------------------------------------
def run_gate_1_dangerous_sinks(
    prod_php_files: list[str],
    tok_map: dict[str, list[list[object]]],
) -> GateResult:
    errors: list[str] = []
    proc_open_sites: list[str] = []
    unserialize_sites: list[str] = []
    backtick_count = 0

    for rel in prod_php_files:
        raw_toks = tok_map[rel]
        sig: list[tuple[str, str, int]] = [
            (str(t[0]), str(t[1]), int(t[2]))
            for t in raw_toks
            if t[0] not in ("T_WHITESPACE", "T_COMMENT", "T_DOC_COMMENT")
        ]

        for i, (ttype, tval, line) in enumerate(sig):
            # 1a. Backtick shell execution operator
            if ttype == "`":
                backtick_count += 1
                errors.append(f"{rel}:{line}: forbidden PHP backtick shell execution operator")
                continue

            # 1b. eval() language construct
            if ttype == "T_EVAL":
                errors.append(f"{rel}:{line}: forbidden eval() construct")
                continue

            # 1c. Debug print/echo 'UPSCALE'
            if ttype in ("T_PRINT", "T_ECHO"):
                snippet_tokens = sig[i + 1 : i + 6]
                for stype, sval, _ in snippet_tokens:
                    if stype == ";":
                        break
                    if stype in ("T_CONSTANT_ENCAPSED_STRING", "T_ENCAPSED_AND_WHITESPACE") and "UPSCALE" in sval.upper():
                        errors.append(f"{rel}:{line}: forbidden debug output ({tval} {sval})")
                        break

            # 1d. Global function calls
            if i + 1 < len(sig) and sig[i + 1][0] == "(":
                prev_type = sig[i - 1][0] if i > 0 else ""
                if prev_type in (
                    "T_OBJECT_OPERATOR",
                    "T_NULLSAFE_OBJECT_OPERATOR",
                    "T_DOUBLE_COLON",
                    "T_FUNCTION",
                ):
                    continue

                fn_name = extract_global_call_name(ttype, tval)
                if fn_name is None:
                    continue

                if fn_name in FORBIDDEN_PHP_FUNCTIONS:
                    errors.append(f"{rel}:{line}: forbidden PHP function call {fn_name}()")
                elif fn_name == "proc_open":
                    proc_open_sites.append(f"{rel}:{line}")
                    if rel != ALLOWED_PROC_OPEN_FILE:
                        errors.append(
                            f"{rel}:{line}: proc_open() is only permitted in {ALLOWED_PROC_OPEN_FILE}"
                        )
                elif fn_name == "unserialize":
                    unserialize_sites.append(f"{rel}:{line}")
                    if rel != ALLOWED_UNSERIALIZE_FILE:
                        errors.append(
                            f"{rel}:{line}: unserialize() is only permitted in {ALLOWED_UNSERIALIZE_FILE}"
                        )
                    else:
                        call_args = extract_call_arg_tokens(sig, i + 1)
                        if not has_allowed_classes_false(call_args):
                            errors.append(
                                f"{rel}:{line}: unserialize() missing required ['allowed_classes' => false]"
                            )
                elif fn_name == "conf_update_param":
                    call_args = extract_call_arg_tokens(sig, i + 1)
                    for j, (at, av, al) in enumerate(call_args):
                        if j + 1 < len(call_args) and call_args[j + 1][0] == "(":
                            inner_prev = call_args[j - 1][0] if j > 0 else ""
                            if inner_prev not in ("T_OBJECT_OPERATOR", "T_NULLSAFE_OBJECT_OPERATOR", "T_DOUBLE_COLON"):
                                if extract_global_call_name(at, av) == "serialize":
                                    errors.append(
                                        f"{rel}:{al}: forbidden conf_update_param(...serialize(...)) double-serialization"
                                    )

    if not proc_open_sites:
        errors.append(f"Expected confined proc_open() implementation in {ALLOWED_PROC_OPEN_FILE} was not found")
    if not unserialize_sites:
        errors.append(f"Expected confined unserialize() migration fallback in {ALLOWED_UNSERIALIZE_FILE} was not found")

    details = [
        f"Scanned {len(prod_php_files)} production PHP files via Zend token_get_all()",
        f"Forbidden sinks / backticks / eval / print UPSCALE / conf_update_param(serialize): {len(errors)} violations",
        f"proc_open() sites ({len(proc_open_sites)}): {', '.join(proc_open_sites) or 'none'}",
        f"unserialize() sites ({len(unserialize_sites)}): {', '.join(unserialize_sites) or 'none'} (all verified allowed_classes => false)",
        f"PHP backtick tokens: {backtick_count}",
    ]
    return GateResult(
        name="Gate 1 — Dangerous PHP Sinks",
        passed=len(errors) == 0,
        summary=f"{len(prod_php_files)} PHP files scanned, {len(errors)} violation(s)",
        details=details,
        errors=errors,
    )


# ---------------------------------------------------------------------------
# Gate 2: Template Security & CSP Gate
# ---------------------------------------------------------------------------
def mask_preserving_newlines(text: str, start: int, end: int) -> str:
    """Replace text[start:end] with spaces while preserving every newline for exact line reporting."""
    segment = text[start:end]
    masked = re.sub(r"[^\n]", " ", segment)
    return text[:start] + masked + text[end:]


def strip_smarty_comments(src: str) -> str:
    """Mask {* ... *} Smarty comments while preserving line numbers."""
    out = src
    for m in list(re.finditer(r"\{\*.*?\*\}", out, re.DOTALL)):
        out = mask_preserving_newlines(out, m.start(), m.end())
    return out


def strip_smarty_literals(src: str) -> str:
    """Mask {literal}...{/literal} bodies (e.g. CSS rules) for Smarty tag scanning while preserving line numbers."""
    out = src
    for m in list(re.finditer(r"\{literal\}.*?\{/literal\}", out, re.DOTALL | re.IGNORECASE)):
        out = mask_preserving_newlines(out, m.start(), m.end())
    return out


def offset_to_line(text: str, offset: int) -> int:
    return text.count("\n", 0, offset) + 1


def has_safe_smarty_modifier(tag_inner: str) -> bool:
    """Check whether a Smarty expression terminates with |escape (non-none), |intval, or |string_format."""
    m = re.search(
        r"\|\s*(escape(?:\s*:\s*['\"]?([a-zA-Z0-9_]+)['\"]?)?|intval|string_format(?:\s*:\s*['\"][^'\"]*['\"])?)\s*$",
        tag_inner.strip(),
        re.IGNORECASE,
    )
    if not m:
        return False
    escape_mode = m.group(2)
    if escape_mode is not None and escape_mode.lower() in ("none", "raw"):
        return False
    return True


def span_inside_ranges(start: int, end: int, ranges: list[tuple[int, int]]) -> bool:
    return any(r_start <= start and end <= r_end for r_start, r_end in ranges)


def run_gate_2_template_security_and_csp(
    tpl_files: list[str],
    tok_map: dict[str, list[list[object]]],
) -> GateResult:
    errors: list[str] = []
    json_script_count = 0
    exec_script_count = 0
    footer_script_count = 0
    inline_handler_count = 0
    post_form_count = 0
    verified_post_form_count = 0
    smarty_var_count = 0

    tpl_set = set(tpl_files)
    for req_tpl in REQUIRED_CSRF_TEMPLATES:
        if req_tpl not in tpl_set:
            errors.append(f"Required CSRF-protected template missing: {req_tpl}")

    for rel in tpl_files:
        raw = (REPO_ROOT / rel).read_text(encoding="utf-8")
        no_comments = strip_smarty_comments(raw)
        no_literals = strip_smarty_literals(no_comments)

        # 2a. Zero {footer_script} blocks (checked even inside {literal} to prevent bypass)
        for m in re.finditer(r"\{\s*footer_script\b", no_comments, re.IGNORECASE):
            footer_script_count += 1
            ln = offset_to_line(no_comments, m.start())
            errors.append(f"{rel}:{ln}: forbidden {{footer_script}} block")

        # 2b. Zero inline executable <script> tags (only type="application/json" allowed; checked even inside {literal})
        for m in re.finditer(r"<script\b([^>]*)>", no_comments, re.IGNORECASE | re.DOTALL):
            attrs = m.group(1)
            ln = offset_to_line(no_comments, m.start())
            is_json = bool(
                re.search(r"""\btype\s*=\s*(?:"application/json"|'application/json')""", attrs, re.IGNORECASE)
            )
            has_src = bool(re.search(r"\bsrc\s*=", attrs, re.IGNORECASE))
            if is_json and not has_src:
                json_script_count += 1
            else:
                exec_script_count += 1
                errors.append(f"{rel}:{ln}: forbidden executable <script> tag (<script{attrs.strip()}>)")

        # 2c. Zero inline on*= event handler attributes in HTML tags (checked even inside {literal})
        for tag_m in re.finditer(r"<[a-zA-Z][^>]*>", no_comments, re.DOTALL):
            tag_str = tag_m.group(0)
            for on_m in re.finditer(r"""\s+(on[a-z]+)\s*=""", tag_str, re.IGNORECASE):
                inline_handler_count += 1
                ln = offset_to_line(no_comments, tag_m.start() + on_m.start())
                errors.append(f"{rel}:{ln}: forbidden inline event handler attribute {on_m.group(1)}=")

        # 2d. CSRF pwg_token inside every POST <form>
        file_post_forms = 0
        for form_m in re.finditer(
            r"<form\b([^>]*)>(.*?)</form>", no_comments, re.IGNORECASE | re.DOTALL
        ):
            attrs, body = form_m.group(1), form_m.group(2)
            if re.search(r"""\bmethod\s*=\s*["']?post["']?(?:\s|$)""", attrs, re.IGNORECASE):
                file_post_forms += 1
                post_form_count += 1
                if re.search(
                    r"""<input\b[^>]*\bname\s*=\s*["']pwg_token["'][^>]*>""",
                    body,
                    re.IGNORECASE | re.DOTALL,
                ):
                    verified_post_form_count += 1
                else:
                    ln = offset_to_line(no_comments, form_m.start())
                    errors.append(f"{rel}:{ln}: POST <form> missing hidden pwg_token CSRF input")

        if rel in REQUIRED_CSRF_TEMPLATES and file_post_forms == 0:
            errors.append(f"{rel}: expected at least one CSRF-protected POST <form>")

        # 2e. Safe context ranges for VIDEOJS_CUSTOMCSS (<style>) and PLAYER_CONFIG_JSON (application/json)
        style_ranges = [
            (m.start(1), m.end(1))
            for m in re.finditer(r"<style\b[^>]*>(.*?)</style>", no_literals, re.IGNORECASE | re.DOTALL)
        ]
        json_script_ranges = [
            (m.start(1), m.end(1))
            for m in re.finditer(
                r"""<script\b[^>]*\btype\s*=\s*["']application/json["'][^>]*>(.*?)</script>""",
                no_literals,
                re.IGNORECASE | re.DOTALL,
            )
        ]

        # 2f. Smarty variable output interpolations {$...}
        for sm in re.finditer(r"\{\s*(\$[^{}]+?)\s*\}", no_literals):
            expr = sm.group(1).strip()
            smarty_var_count += 1
            ln = offset_to_line(no_literals, sm.start())

            if has_safe_smarty_modifier(expr):
                continue

            if expr == "$VIDEOJS_CUSTOMCSS":
                if not span_inside_ranges(sm.start(), sm.end(), style_ranges):
                    errors.append(f"{rel}:{ln}: {{$VIDEOJS_CUSTOMCSS}} used outside <style> block")
                continue

            if expr == "$PLAYER_CONFIG_JSON":
                if not span_inside_ranges(sm.start(), sm.end(), json_script_ranges):
                    errors.append(
                        f"{rel}:{ln}: {{$PLAYER_CONFIG_JSON}} used outside <script type=\"application/json\">"
                    )
                continue

            if rel == "admin/admin.tpl" and expr in ("$TABSHEET_TITLE", "$TAB_DATA"):
                continue

            errors.append(f"{rel}:{ln}: unescaped Smarty interpolation {{{expr}}}")

        # 2g. Defense-in-depth: translated strings inside HTML attributes must be HTML-escaped
        for attr_m in re.finditer(
            r"""\b(?:title|value|alt|data-confirm)\s*=\s*"([^"]*\|@translate[^"]*)" """,
            no_literals,
            re.IGNORECASE | re.VERBOSE,
        ):
            attr_val = attr_m.group(1)
            for tr_m in re.finditer(r"\{([^{}]*\|@translate[^{}]*)\}", attr_val):
                inner = tr_m.group(1)
                if not has_safe_smarty_modifier(inner):
                    ln = offset_to_line(no_literals, attr_m.start())
                    errors.append(f"{rel}:{ln}: unescaped translated attribute interpolation {{{inner}}}")

    # 2h. Verify check_pwg_token() calls in admin_config.php, admin_sync.php, admin_photo.php
    csrf_php_counts: dict[str, int] = {}
    for php_rel in REQUIRED_CSRF_PHP_FILES:
        if php_rel not in tok_map:
            errors.append(f"Required CSRF-protected PHP controller missing: {php_rel}")
            continue
        sig = [
            (str(t[0]), str(t[1]), int(t[2]))
            for t in tok_map[php_rel]
            if t[0] not in ("T_WHITESPACE", "T_COMMENT", "T_DOC_COMMENT")
        ]
        count = 0
        for i, (ttype, tval, _) in enumerate(sig):
            if i + 1 < len(sig) and sig[i + 1][0] == "(":
                prev_type = sig[i - 1][0] if i > 0 else ""
                if prev_type not in ("T_OBJECT_OPERATOR", "T_NULLSAFE_OBJECT_OPERATOR", "T_DOUBLE_COLON", "T_FUNCTION"):
                    if extract_global_call_name(ttype, tval) == "check_pwg_token":
                        count += 1
        csrf_php_counts[php_rel] = count
        if count == 0:
            errors.append(f"{php_rel}: missing check_pwg_token() CSRF verification call")

    details = [
        f"Scanned {len(tpl_files)} Smarty templates ({smarty_var_count} variable interpolations checked)",
        f"Executable <script> blocks: {exec_script_count} (non-executable application/json config blocks: {json_script_count})",
        f"Inline {{footer_script}} blocks: {footer_script_count} | Inline on*= handlers: {inline_handler_count}",
        f"CSRF-protected POST forms verified: {verified_post_form_count}/{post_form_count} across admin templates",
        "check_pwg_token() calls: "
        + ", ".join(f"{k}={v}" for k, v in csrf_php_counts.items()),
    ]
    return GateResult(
        name="Gate 2 — Template Security & CSP",
        passed=len(errors) == 0,
        summary=f"{len(tpl_files)} templates + {len(REQUIRED_CSRF_PHP_FILES)} admin controllers verified, {len(errors)} violation(s)",
        details=details,
        errors=errors,
    )


# ---------------------------------------------------------------------------
# Gate 3: Directory Guard Gate
# ---------------------------------------------------------------------------
def run_gate_3_directory_guards() -> GateResult:
    prod_dirs: list[str] = []
    missing: list[str] = []

    for dirpath, dirnames, filenames in os.walk(REPO_ROOT):
        dirnames[:] = sorted(d for d in dirnames if not is_excluded_part(d))
        rel_dir = Path(dirpath).relative_to(REPO_ROOT).as_posix()
        prod_dirs.append(rel_dir)
        if "index.php" not in filenames:
            missing.append(rel_dir)

    errors = [f"Missing index.php directory guard in: {d}" for d in missing]
    details = [
        f"Production directories checked: {len(prod_dirs)} (100% guard coverage required)",
        f"Directories missing index.php: {len(missing)}",
    ]
    return GateResult(
        name="Gate 3 — Directory Guard (index.php)",
        passed=len(errors) == 0,
        summary=f"{len(prod_dirs) - len(missing)}/{len(prod_dirs)} production directories guarded",
        details=details,
        errors=errors,
    )


# ---------------------------------------------------------------------------
# Gate 4: Vendor Bloat & Forbidden Asset Gate
# ---------------------------------------------------------------------------
def run_gate_4_bloat_and_forbidden_assets() -> GateResult:
    errors: list[str] = []
    total_prod_bytes = 0
    total_prod_files = 0
    vendored_bytes = 0
    vendored_files = 0

    for dirpath, dirnames, filenames in os.walk(REPO_ROOT):
        rel_dir_path = Path(dirpath).relative_to(REPO_ROOT)

        # Prune .git and vendor completely; scan everything else for forbidden assets
        dirnames[:] = sorted(d for d in dirnames if d not in (".git", "vendor"))

        for d in dirnames:
            d_rel = (rel_dir_path / d).as_posix() if rel_dir_path != Path(".") else d
            if d_rel in ("video-js-4", "video-js-5", "video-js-6"):
                errors.append(f"Forbidden legacy Video.js directory present: {d_rel}/")
            if d_rel in ("video-js-7/examples", "video-js-7/alt", "video-js-7/font"):
                errors.append(f"Forbidden bloated Video.js 7 subdirectory present: {d_rel}/")

        for fname in filenames:
            full_path = Path(dirpath) / fname
            rel_path = full_path.relative_to(REPO_ROOT)
            rel_posix = rel_path.as_posix()
            fname_lc = fname.lower()

            # Forbidden asset checks (across repo excluding .git and vendor)
            if fname_lc.endswith(".swf"):
                errors.append(f"Forbidden Flash SWF asset present: {rel_posix}")
            if "demo" in fname_lc and fname_lc.endswith(".html"):
                errors.append(f"Forbidden demo HTML page present: {rel_posix}")
            if fname_lc.endswith(".map"):
                errors.append(f"Forbidden source map asset present: {rel_posix}")
            if fname_lc.startswith("admin_tech."):
                errors.append(f"Forbidden legacy admin_tech file present: {rel_posix}")
            if rel_posix in FORBIDDEN_LEGACY_TEMPLATES:
                errors.append(f"Forbidden legacy player template present: {rel_posix}")

            # Size calculation excludes dev-only directories/files
            if is_excluded_path(rel_path):
                continue
            if fname == "composer.lock" or fname.startswith(".phpunit"):
                continue

            sz = full_path.stat().st_size
            total_prod_bytes += sz
            total_prod_files += 1
            if rel_path.parts and rel_path.parts[0] == "video-js-7":
                vendored_bytes += sz
                vendored_files += 1

    vendored_mib = vendored_bytes / (1024 * 1024)
    total_mib = total_prod_bytes / (1024 * 1024)

    if vendored_bytes >= MAX_VENDORED_BYTES:
        errors.append(
            f"Vendored video-js-7/ size {vendored_bytes:,} B ({vendored_mib:.3f} MiB) exceeds cap "
            f"{MAX_VENDORED_BYTES:,} B ({MAX_VENDORED_BYTES / (1024 * 1024):.2f} MiB)"
        )
    if total_prod_bytes >= MAX_PRODUCTION_BYTES:
        errors.append(
            f"Production plugin tree size {total_prod_bytes:,} B ({total_mib:.3f} MiB) exceeds cap "
            f"{MAX_PRODUCTION_BYTES:,} B ({MAX_PRODUCTION_BYTES / (1024 * 1024):.2f} MiB)"
        )

    details = [
        f"Forbidden legacy assets (video-js-{{4,5,6}}, *.swf, *demo*.html, *.map, video-js-7/{{examples,alt,font}}, admin_tech.*, legacy player templates): 0 found"
        if not [e for e in errors if e.startswith("Forbidden")]
        else f"Forbidden legacy asset violations: {len([e for e in errors if e.startswith('Forbidden')])}",
        f"Vendored video-js-7/: {vendored_files} files, {vendored_bytes:,} B ({vendored_mib:.3f} MiB) [limit: < 1.00 MiB]",
        f"Total production plugin tree: {total_prod_files} files, {total_prod_bytes:,} B ({total_mib:.3f} MiB) [limit: < 2.00 MiB]",
    ]
    return GateResult(
        name="Gate 4 — Vendor Bloat & Forbidden Assets",
        passed=len(errors) == 0,
        summary=f"video-js-7={vendored_mib:.3f} MiB (<1.0 MiB), total={total_mib:.3f} MiB (<2.0 MiB), {len(errors)} violation(s)",
        details=details,
        errors=errors,
    )


# ---------------------------------------------------------------------------
# Gate 5: PHP Type-1 Inter-File Duplication Gate
# ---------------------------------------------------------------------------
def extract_normalized_php_lines(tokens: list[list[object]]) -> list[tuple[int, str]]:
    """Collapse Zend tokens into non-comment, non-blank whitespace-normalized source lines."""
    line_parts: dict[int, list[str]] = defaultdict(list)
    for ttype, text, start_line in tokens:
        if ttype in ("T_COMMENT", "T_DOC_COMMENT", "T_WHITESPACE"):
            continue
        start = int(start_line)
        for offset, segment in enumerate(str(text).split("\n")):
            stripped = segment.strip()
            if stripped:
                line_parts[start + offset].append(stripped)

    result: list[tuple[int, str]] = []
    for lineno in sorted(line_parts):
        joined = re.sub(r"\s+", " ", " ".join(line_parts[lineno])).strip()
        if joined:
            result.append((lineno, joined))
    return result


def run_gate_5_php_duplication(
    prod_php_files: list[str],
    tok_map: dict[str, list[list[object]]],
) -> GateResult:
    # Target production logic PHP (main.inc.php, maintain.class.php, admin.php, admin/*.php, include/*.php, src/**/*.php)
    # excluding identical directory-guard index.php stubs and language catalogs.
    target_files = [
        rel
        for rel in prod_php_files
        if not (rel == "index.php" or rel.endswith("/index.php"))
        and (
            rel in ("main.inc.php", "maintain.class.php", "admin.php")
            or rel.startswith(("admin/", "include/", "src/"))
        )
    ]

    file_lines: dict[str, list[tuple[int, str]]] = {
        rel: extract_normalized_php_lines(tok_map[rel]) for rel in target_files
    }

    window_index: dict[tuple[str, ...], list[tuple[str, int]]] = defaultdict(list)
    for rel, lines in sorted(file_lines.items()):
        texts = [text for _, text in lines]
        for idx in range(0, len(texts) - DUP_MIN_LINES + 1):
            window_index[tuple(texts[idx : idx + DUP_MIN_LINES])].append((rel, idx))

    seen_pairs: set[tuple[str, int, int, str, int, int]] = set()
    dup_lines_by_file: dict[str, set[int]] = defaultdict(set)
    clone_pairs: list[tuple[int, str, int, int, str, int, int]] = []

    for occs in window_index.values():
        if len(occs) < 2:
            continue
        for a in range(len(occs)):
            for b in range(a + 1, len(occs)):
                f1, i1 = occs[a]
                f2, i2 = occs[b]
                if f1 == f2:
                    continue
                l1 = file_lines[f1]
                l2 = file_lines[f2]
                # Enforce left-maximality to avoid quadratic sub-window double-counting
                if i1 > 0 and i2 > 0 and l1[i1 - 1][1] == l2[i2 - 1][1]:
                    continue
                k = DUP_MIN_LINES
                while i1 + k < len(l1) and i2 + k < len(l2) and l1[i1 + k][1] == l2[i2 + k][1]:
                    k += 1
                pair_key = (f1, i1, i1 + k - 1, f2, i2, i2 + k - 1)
                if pair_key in seen_pairs:
                    continue
                seen_pairs.add(pair_key)

                matched_chars = sum(len(l1[x][1].replace(" ", "")) for x in range(i1, i1 + k))
                if matched_chars < DUP_MIN_CHARS:
                    continue

                for x in range(i1, i1 + k):
                    dup_lines_by_file[f1].add(l1[x][0])
                for x in range(i2, i2 + k):
                    dup_lines_by_file[f2].add(l2[x][0])
                clone_pairs.append((k, f1, l1[i1][0], l1[i1 + k - 1][0], f2, l2[i2][0], l2[i2 + k - 1][0]))

    total_sloc = sum(len(lines) for lines in file_lines.values())
    dup_sloc = sum(len(line_set) for line_set in dup_lines_by_file.values())
    dup_pct = (100.0 * dup_sloc / total_sloc) if total_sloc > 0 else 0.0

    errors: list[str] = []
    if dup_pct >= MAX_INTERFILE_DUP_PCT:
        errors.append(
            f"Inter-file Type-1 PHP duplication {dup_pct:.2f}% ({dup_sloc}/{total_sloc} lines) "
            f"meets or exceeds threshold {MAX_INTERFILE_DUP_PCT:.1f}%"
        )

    clone_pairs.sort(reverse=True)
    details = [
        f"Production PHP logic files analyzed: {len(target_files)} ({total_sloc:,} normalized code lines)",
        f"Sliding-window parameters: min_lines={DUP_MIN_LINES}, min_chars={DUP_MIN_CHARS}",
        f"Inter-file Type-1 duplicated lines: {dup_sloc:,} / {total_sloc:,} ({dup_pct:.2f}%) [limit: < {MAX_INTERFILE_DUP_PCT:.1f}%]",
        f"Maximal inter-file clone pairs: {len(clone_pairs)}",
    ]
    for k, f1, s1, e1, f2, s2, e2 in clone_pairs[:5]:
        details.append(f"  top pair: {k}L  {f1}:L{s1}-L{e1}  <->  {f2}:L{s2}-L{e2}")

    return GateResult(
        name="Gate 5 — PHP Type-1 Inter-File Duplication",
        passed=len(errors) == 0,
        summary=f"{dup_pct:.2f}% ({dup_sloc}/{total_sloc} lines, limit < {MAX_INTERFILE_DUP_PCT:.1f}%)",
        details=details,
        errors=errors,
    )


def main() -> int:
    prod_php_files = list_production_php_files()
    tpl_files = list_production_tpl_files()
    tok_map = php_tokenize_batch(prod_php_files)

    gates = [
        run_gate_1_dangerous_sinks(prod_php_files, tok_map),
        run_gate_2_template_security_and_csp(tpl_files, tok_map),
        run_gate_3_directory_guards(),
        run_gate_4_bloat_and_forbidden_assets(),
        run_gate_5_php_duplication(prod_php_files, tok_map),
    ]

    print("=" * 76)
    print("piwigo-videojs CI Security & Quality Gates Report")
    print("=" * 76)

    all_passed = True
    for gate in gates:
        status = "PASS" if gate.passed else "FAIL"
        if not gate.passed:
            all_passed = False
        print(f"\n[{status}] {gate.name} — {gate.summary}")
        for line in gate.details:
            print(f"       {line}")
        for err in gate.errors:
            print(f"  ERROR: {err}")

    print("\n" + "=" * 76)
    passed_count = sum(1 for g in gates if g.passed)
    print(f"OVERALL: {'PASS' if all_passed else 'FAIL'} ({passed_count}/{len(gates)} gates passed)")
    print("=" * 76)
    return 0 if all_passed else 1


if __name__ == "__main__":
    sys.exit(main())
