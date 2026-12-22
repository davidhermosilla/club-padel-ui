"""Plan and stage only explicitly supported WordPress deployment targets."""
import argparse
import os
from pathlib import Path
import re
import shutil
import subprocess

PLUGIN_DIR = "plugins/club-padel-plugin"
PLUGIN_FILES = ("club-padel-plugin.php", "club-api.js", "resultados.html", "resultados.js")
TARGETS = ("html", "js", "plugin", "functions", "config")
CONFIG_FLAGS = {"WP_CACHE", "WP_DEBUG", "WP_DEBUG_LOG", "WP_DEBUG_DISPLAY",
                "DISABLE_WP_CRON", "AUTOMATIC_UPDATER_DISABLED"}
MARKER = "// CLUB_PADEL_MANAGED_CONFIG_V1"


def select_targets(paths):
    paths = set(paths)
    return {
        "html": any(p.startswith("public/") for p in paths),
        "js": any(p.startswith("js/") for p in paths),
        "plugin": any(f"{PLUGIN_DIR}/{f}" in paths for f in PLUGIN_FILES),
        "functions": "functions.php" in paths,
        "config": "wp-config.php" in paths,
    }


def manual_targets(target):
    if target not in ("frontend", "plugin", "functions", "config"):
        raise ValueError("Invalid manual target")
    return {k: (k in ("html", "js") if target == "frontend" else k == target) for k in TARGETS}


def read_managed_config(text):
    """Reject secrets, arbitrary code and unsupported settings without printing contents."""
    lines = text.splitlines()
    if not lines or lines[0].strip() != "<?php" or MARKER not in lines:
        raise ValueError("wp-config.php must be the managed, non-secret template")
    flags = {}
    for number, line in enumerate(lines[1:], 2):
        line = line.strip()
        if not line or line.startswith("//"):
            continue
        match = re.fullmatch(r"define\(\s*'([A-Z_]+)'\s*,\s*(true|false)\s*\)\s*;", line)
        if not match or match[1] not in CONFIG_FLAGS:
            raise ValueError(f"Unsupported setting or code at line {number}; no deployment allowed")
        if match[1] in flags:
            raise ValueError(f"Duplicate managed setting at line {number}")
        flags[match[1]] = match[2]
    if "WP_CACHE" not in flags or "WP_DEBUG" not in flags:
        raise ValueError("WP_CACHE and WP_DEBUG must be explicit")
    return flags


def render_config(flags):
    out = ["<?php", "// Generated from the non-secret managed template; never replaces wp-config.php.",
           "defined('CLUB_PADEL_LOAD_MANAGED_CONFIG') || exit;"]
    out += [f"if (!defined('{key}')) define('{key}', {value});" for key, value in flags.items()]
    return "\n".join(out) + "\n"


def prepare(root, staging, selected):
    settings = read_managed_config((root / "wp-config.php").read_text(encoding="utf-8"))
    # Always validate the public config template, including front-end-only runs.
    if selected["config"]:
        dest = staging / "config"
        dest.mkdir(parents=True, exist_ok=True)
        (dest / "wp-config-managed.php").write_text(render_config(settings), encoding="utf-8")
    if selected["plugin"]:
        dest = staging / "plugin"
        dest.mkdir(parents=True, exist_ok=True)
        for runtime_file in PLUGIN_FILES:
            shutil.copyfile(root / PLUGIN_DIR / runtime_file, dest / runtime_file)
    if selected["functions"]:
        dest = staging / "functions"
        dest.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(root / "functions.php", dest / "functions.php")


def changed_paths(base, head):
    # No guessing/all-file deploy on new refs or history rewrites.
    for ref in (base, head):
        if not re.fullmatch(r"[a-fA-F0-9]{40}", ref or "") or ref == "0" * 40:
            raise ValueError("Missing or invalid push commit; use a targeted manual deployment")
        if subprocess.run(["git", "cat-file", "-e", ref + "^{commit}"],
                          stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode:
            raise ValueError("Push commit unavailable; use a targeted manual deployment")
    result = subprocess.check_output(["git", "diff", "--name-only", "--no-renames", "-z", base, head, "--"])
    return [os.fsdecode(p) for p in result.split(b"\0") if p]


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--event", required=True, choices=["push", "workflow_dispatch"])
    parser.add_argument("--base", default="")
    parser.add_argument("--head", default="")
    parser.add_argument("--target", default="frontend")
    parser.add_argument("--staging", default=".deploy-staging")
    parser.add_argument("--output", required=True)
    args = parser.parse_args()
    selected = (manual_targets(args.target) if args.event == "workflow_dispatch"
                else select_targets(changed_paths(args.base, args.head)))
    prepare(Path("."), Path(args.staging), selected)
    with open(args.output, "a", encoding="utf-8") as output:
        for target in TARGETS:
            output.write(f"{target}={'true' if selected[target] else 'false'}\n")
    print("Selected targets: " + (", ".join(t for t in TARGETS if selected[t]) or "none"))


if __name__ == "__main__":
    try:
        main()
    except (ValueError, OSError, subprocess.SubprocessError) as error:
        # Never echo config lines or values to Actions logs.
        print("Deployment preparation failed: " + (str(error) if isinstance(error, ValueError) else type(error).__name__))
        raise SystemExit(1)
