#!/usr/bin/env python3
"""Exercise real pushes in disposable repositories. Only file transport is allowed."""

import os
import subprocess
import sys
from pathlib import Path
from tempfile import TemporaryDirectory

from distribute import IMPORT, PACKAGES

ROOT = Path(__file__).resolve().parents[1]
VERSION = "0.0.999"
TAG = "v" + VERSION


def git(*args, cwd=None):
    return subprocess.check_output(["git", *args], cwd=cwd, text=True).strip()


def distribute(*args, error=None):
    result = subprocess.run([sys.executable, "tools/distribute.py", *args], text=True, capture_output=True)
    if error:
        assert result.returncode != 0 and error in result.stderr, result
    else:
        assert result.returncode == 0, result.stderr
    return result.stdout


def commit(message):
    git("add", "-A")
    git("commit", "-qm", message)
    git("update-ref", "refs/remotes/origin/main", "HEAD")


def plan():
    return {line.split()[0]: line.split()[1] for line in distribute().splitlines()}


def exercise(directory):
    os.chdir(directory)
    git("init", "-q", "-b", "main")
    git("fetch", "-q", "--no-tags", "--no-recurse-submodules", str(ROOT), "HEAD")
    git("checkout", "-q", "-B", "main", "FETCH_HEAD")
    git("config", "user.name", "Distribution test")
    git("config", "user.email", "test@example.invalid")
    git("config", "commit.gpgSign", "false")
    mirrors = directory.parent / "mirrors"
    git("config", f"url.{mirrors.as_uri()}/.insteadOf", "https://github.com/lucasacoutinho/")

    active = {
        key: spec
        for key, spec in PACKAGES.items()
        if spec[2] is not None or Path(spec[0]).exists()
    }
    targets = {}
    for key, (_, slug, parent) in active.items():
        repo = targets[key] = mirrors / (slug + ".git")
        git("init", "-q", "--bare", "-b", "main", str(repo))
        if parent is not None:
            git("push", "-q", str(repo), f"{IMPORT}^{parent}^:refs/heads/main")

    # Packagist gives PIE the tag verbatim, including its leading v.
    for key in ("native", "pdo"):
        workflow = Path(PACKAGES[key][0]) / ".github/workflows/release-source.yml"
        git("switch", "-q", "--detach")
        content = workflow.read_text()
        workflow.write_text(content.replace("$GITHUB_REF_NAME-src.tgz", "$version-src.tgz"))
        git("commit", "-qam", "Simulate stripping the version prefix")
        distribute(key, error="Wrong PIE archive")
        git("switch", "-q", "main")

    original = plan()
    current = distribute("native").split()[2][1:]
    version_files = [
        "native/ext-clickhouse/php_clickhouse.h",
        "native/ext-clickhouse-pdo/php_pdo_clickhouse.h",
        "native/ext-clickhouse-pdo/composer.json",
        "native/ext-clickhouse-pdo/Dockerfile",
        "packages/laravel/laravel-clickhouse/benchmarks/Dockerfile",
        "packages/laravel/laravel-clickhouse/composer.json",
    ]
    if "dbal" in active:
        version_files.extend([
            "packages/doctrine/clickhouse-dbal/composer.json",
            "packages/doctrine/clickhouse-dbal/benchmarks/Dockerfile",
        ])
    for file in version_files:
        path = Path(file)
        path.write_text(path.read_text().replace(current, VERSION))
    commit("Set synthetic metadata across all active packages")
    proposals = plan()
    assert proposals.keys() == active.keys()
    assert all(proposals[key] != original[key] for key in proposals)
    assert proposals == plan(), "Splits must be reproducible"
    publish = ("--version", VERSION, "--publish")
    distribute("native", "--version", "0.0.998", error="expected 0.0.998")
    distribute("pdo", *publish, error="Publish native")
    distribute("laravel", *publish, error="Date the Laravel changelog")
    if "dbal" in active:
        distribute("dbal", *publish, error="Date the DBAL changelog")
    distribute("--check-remote")
    assert all(not git("tag", cwd=repo) for repo in targets.values())

    git("switch", "-qc", "release-notes")
    for key in ("laravel", "dbal"):
        if key not in active:
            continue
        changelog = Path(PACKAGES[key][0]) / "CHANGELOG.md"
        changelog.write_text(f"## [{VERSION}] - 2000-01-01\n\n" + changelog.read_text())
    commit("Only PHP package release notes")
    git("switch", "-q", "main")
    git("merge", "-q", "--no-ff", "-m", "Merge package notes", "release-notes")
    distribute("native", *publish, error="current main only")
    git("update-ref", "refs/remotes/origin/main", "HEAD")
    updated = plan()
    for key in ("laravel", "dbal"):
        if key not in active:
            continue
        assert updated[key] != proposals[key]
        assert git("rev-parse", updated[key] + "^") == proposals[key]
    for key in ("native", "pdo"):
        assert updated[key] == proposals[key]

    for key, (path, _, parent) in active.items():
        repo = targets[key]
        before = {k: git("for-each-ref", cwd=r) for k, r in targets.items() if k != key}
        distribute(key, *publish)
        assert "already published" in distribute(key, *publish)
        assert git("rev-parse", "main", cwd=repo) == updated[key]
        assert git("rev-parse", TAG + "^{commit}", cwd=repo) == updated[key]
        assert git("rev-parse", "main^{tree}", cwd=repo) == git("rev-parse", f"HEAD:{path}")
        if parent is not None:
            git("merge-base", "--is-ancestor", git("rev-parse", f"{IMPORT}^{parent}^"), "main", cwd=repo)
        assert before == {k: git("for-each-ref", cwd=targets[k]) for k in before}
        if key == "native":
            distribute("laravel", *publish, error="Publish pdo")
            if "dbal" in active:
                distribute("dbal", *publish, error="Publish pdo")
    assert not git("tag"), "The source repository must not receive release tags"

    for key in ("laravel", "dbal"):
        if key not in active:
            continue
        changelog = Path(PACKAGES[key][0]) / "CHANGELOG.md"
        changelog.write_text(changelog.read_text() + "\nChanged after tagging\n")
        commit(f"Attempt to reuse {key} tag")
        distribute(key, *publish, error="already points to a different commit")
        repo = targets[key]
        assert git("rev-parse", TAG, cwd=repo) == updated[key]
        git("update-ref", "-d", f"refs/tags/{TAG}", cwd=repo)
        git("push", "-q", str(repo), "HEAD:refs/heads/other")
        git("update-ref", "refs/heads/main", "refs/heads/other", cwd=repo)
        distribute(key, *publish, error="has diverged")
        assert not git("tag", cwd=repo), "A rejected update must leave no tag"


if __name__ == "__main__":
    os.environ.update(GIT_ALLOW_PROTOCOL="file", GIT_CONFIG_GLOBAL=os.devnull)
    with TemporaryDirectory() as tmp:
        checkout = Path(tmp) / "source"
        checkout.mkdir()
        exercise(checkout)
        os.chdir(ROOT)
    print("Distribution history, isolation, ordering, retries and refusal checks passed.")
