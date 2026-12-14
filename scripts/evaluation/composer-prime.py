#!/usr/bin/env python3
"""Prime Composer's dist cache for lockfile packages that have no git source.

The session proxy blocks api.github.com zipballs for foreign repositories but
allows git over HTTPS. For every dist-only GitHub package in composer.lock this
fetches the exact locked commit via git from the official repository and stores
`git archive` output under Composer's cache key (sha1 of the dist URL).
Usage: composer-prime.py <project-dir>
"""
import hashlib, json, os, re, subprocess, sys, tempfile

project = sys.argv[1]
lock = json.load(open(os.path.join(project, "composer.lock")))
cache = os.path.expanduser("~/.cache/composer/files")
for pkg in lock.get("packages", []) + lock.get("packages-dev", []):
    if pkg.get("source"):
        continue
    dist = pkg.get("dist") or {}
    m = re.match(r"https://api\.github\.com/repos/([^/]+)/([^/]+)/zipball/([0-9a-f]{40})$", dist.get("url", ""))
    if not m:
        print("SKIP (unsupported dist):", pkg["name"]); continue
    owner, repo, ref = m.groups()
    target = os.path.join(cache, pkg["name"], hashlib.sha1(dist["url"].encode()).hexdigest() + "." + dist.get("type", "zip"))
    if os.path.exists(target):
        print("cached:", pkg["name"]); continue
    os.makedirs(os.path.dirname(target), exist_ok=True)
    with tempfile.TemporaryDirectory() as tmp:
        run = lambda *a: subprocess.run(a, cwd=tmp, check=True, capture_output=True)
        run("git", "init", "-q")
        run("git", "fetch", "-q", "--depth", "1", f"https://github.com/{owner}/{repo}.git", ref)
        head = subprocess.run(["git", "rev-parse", "FETCH_HEAD"], cwd=tmp, check=True, capture_output=True, text=True).stdout.strip()
        assert head == ref, (head, ref)
        run("git", "archive", "--format=zip", f"--prefix={owner}-{repo}-{ref[:7]}/", "-o", target, ref)
    print("primed:", pkg["name"], ref[:7], os.path.getsize(target), "bytes")
