#!/usr/bin/env python3
"""Project a committed package tree onto its independent distribution history."""

import argparse
import json
import os
import re
import subprocess
import sys
from pathlib import Path

# Each parent of the import is a pure directory move above the old main.
# Packages added after the import use parent=None and start their mirror history
# from the first monorepo commit that introduces their directory.
IMPORT = "1143a1eb58158aa10e3c5d5c94aa96531a693040"
PACKAGES = {
    "native": ("native/ext-clickhouse", "ext-clickhouse", 1),
    "pdo": ("native/ext-clickhouse-pdo", "ext-clickhouse-pdo", 2),
    "laravel": ("packages/laravel/laravel-clickhouse", "clickhouse-laravel", 3),
    "dbal": ("packages/doctrine/clickhouse-dbal", "clickhouse-dbal", None),
}


def git(*args, data=None, env=None):
    return subprocess.run(
        ["git", *args], input=data, stdout=subprocess.PIPE, text=True, check=True, env=env
    ).stdout.rstrip("\n")


def require(condition, message):
    if not condition:
        raise SystemExit(message)


def has_path(revision, path):
    return subprocess.run(
        ["git", "cat-file", "-e", f"{revision}:{path}"],
        stdout=subprocess.DEVNULL,
        stderr=subprocess.DEVNULL,
    ).returncode == 0


def split(package, source):
    path, _, parent = PACKAGES[package]
    if parent is not None:
        tip = git("rev-parse", f"{IMPORT}^{parent}^")
        tree = git("rev-parse", f"{tip}^{{tree}}")
        require(tree == git("rev-parse", f"{IMPORT}:{path}"), f"Invalid import for {path}")
    else:
        require(has_path(source, path), f"Missing package directory {path} at {source}")
        tip = None
        tree = None

    # Preserve the identity and dates so retries and fresh clones produce the
    # same commits. A merged PR contributes its final first-parent change once.
    revisions = git("rev-list", "--reverse", "--first-parent", f"{IMPORT}..{source}", "--", path)
    for revision in revisions.splitlines():
        if not has_path(revision, path):
            continue
        new_tree = git("rev-parse", f"{revision}:{path}")
        if tree == new_tree:
            continue
        metadata = git(
            "show", "-s", "--no-show-signature", "--format=%an%n%ae%n%aI%n%cn%n%ce%n%cI%n%B", revision
        )
        author, email, date, committer, address, when, *body = metadata.split("\n", 6)
        message = body[0] if body else ""
        env = dict(
            os.environ,
            GIT_AUTHOR_NAME=author,
            GIT_AUTHOR_EMAIL=email,
            GIT_AUTHOR_DATE=date,
            GIT_COMMITTER_NAME=committer,
            GIT_COMMITTER_EMAIL=address,
            GIT_COMMITTER_DATE=when,
        )
        commit_args = ["-c", "commit.gpgSign=false", "commit-tree", new_tree]
        if tip is not None:
            commit_args.extend(["-p", tip])
        tip = git(
            *commit_args,
            data=f"{message}\n\nMonorepo-Commit: {revision}\n",
            env=env,
        )
        tree = new_tree

    require(tip is not None and tree == git("rev-parse", f"{source}:{path}"), f"Incomplete split for {path}")
    return tip


def active_packages(source, selected=None):
    if selected:
        return [selected]
    return [key for key, (path, _, parent) in PACKAGES.items() if parent is not None or has_path(source, path)]


def validate(source, requested, selected=None):
    def read(package, file):
        return git("show", f"{source}:{PACKAGES[package][0]}/{file}")

    def submodule(prefix, option):
        return git(
            "config", "--blob", f"{source}:{prefix}.gitmodules", "--get", f"submodule.clickhouse-cpp.{option}"
        )

    native = PACKAGES["native"][0] + "/"
    require(
        submodule("", "url") == submodule(native, "url")
        and submodule("", "path") == native + "clickhouse-cpp"
        and submodule(native, "path") == "clickhouse-cpp"
        and git("ls-tree", source, native + "clickhouse-cpp").startswith("160000 commit "),
        "Check the clickhouse-cpp submodule in the monorepo and the native package",
    )
    headers = {"native": "clickhouse", "pdo": "pdo_clickhouse"}
    version = requested
    keys = active_packages(source)
    if selected and selected not in keys:
        keys.append(selected)

    for key in keys:
        path, slug, _ = PACKAGES[key]
        require(has_path(source, f"{path}/composer.json"), f"Missing composer.json for {path}")
        manifest = json.loads(read(key, "composer.json"))
        require(manifest["name"] == f"lucasacoutinho/{slug}", f"Wrong target for {path}")
        require("version" not in manifest, f"{slug} must derive its version from Git tags")
        if key in headers:
            module = headers[key]
            header = read(key, f"php_{module}.h")
            match = re.search(
                rf'^#define PHP_{module.upper()}_VERSION "([0-9]+\.[0-9]+\.[0-9]+)"$', header, re.MULTILINE
            )
            require(match, f"Missing stable version for {slug}")
            version = version or match[1]
            require(version == match[1], f"{slug} is {match[1]}, expected {version}")
            require(
                manifest["type"] == "php-ext" and manifest["php-ext"]["extension-name"] == module,
                f"Wrong PIE module for {slug}",
            )
            require(
                manifest["php-ext"]["download-url-method"] == ["pre-packaged-source"],
                f"Check the PIE download method for {slug}",
            )
            require(
                f"php_{module}-$GITHUB_REF_NAME-src.tgz" in read(key, ".github/workflows/release-source.yml"),
                f"Wrong PIE archive for {slug}",
            )
        if key in ("pdo", "laravel", "dbal"):
            require(manifest["require"]["ext-clickhouse"] == f"~{version}", f"Check {slug} native pin")
        if key in ("laravel", "dbal"):
            require(
                manifest["type"] == "library" and manifest["require"]["ext-pdo_clickhouse"] == f"~{version}",
                f"Check the {key} package and PDO pin",
            )
    require(
        f"ARG EXT_CLICKHOUSE_REF=v{version}" in read("pdo", "Dockerfile").splitlines(),
        "Check the native tag in the PDO Dockerfile",
    )
    require(
        any(
            line.startswith("ARG BENCHMARK_BASE_IMAGE=") and line.endswith(f"-v{version}")
            for line in read("laravel", "benchmarks/Dockerfile").splitlines()
        ),
        "Check the PDO image version in the Laravel benchmarks",
    )
    if "dbal" in keys:
        require(
            any(
                line.startswith("ARG BENCHMARK_BASE_IMAGE=") and line.endswith(f"-v{version}")
                for line in read("dbal", "benchmarks/Dockerfile").splitlines()
            ),
            "Check the PDO image version in the DBAL benchmarks",
        )
    return version


def remote(package):
    return f"https://github.com/lucasacoutinho/{PACKAGES[package][1]}.git"


def check_remote(package, tip, tag, dependency=False):
    _, _, parent = PACKAGES[package]
    ref = f"refs/tags/{tag}"
    refs = git("ls-remote", remote(package), "refs/heads/main", ref, ref + "^{}")
    ids = {name: oid for oid, name in (line.split() for line in refs.splitlines())}
    tagged = ids.get(ref + "^{}", ids.get(ref))
    require(not tagged or tagged == tip, f"{package} {tag} already points to a different commit")
    require(not dependency or tagged, f"Publish {package} {tag} first")
    main = ids.get("refs/heads/main")
    if main is None and parent is None and not dependency:
        return False
    require(main, f"Missing main on {package}")
    require(
        subprocess.run(["git", "merge-base", "--is-ancestor", main, tip]).returncode == 0,
        f"{package} main has diverged from the distribution history",
    )
    return tagged is not None


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("package", nargs="?", choices=PACKAGES, help="default: preview all packages")
    parser.add_argument("--version", help="require this stable version, without v")
    mode = parser.add_mutually_exclusive_group()
    mode.add_argument("--check-remote", action="store_true", help="read the selected distribution refs")
    mode.add_argument("--publish", action="store_true", help="push one distribution branch and tag")
    args = parser.parse_args()
    os.chdir(Path(__file__).resolve().parents[1])
    source = git("rev-parse", "HEAD")
    require(git("rev-parse", "--is-shallow-repository") == "false", "Fetch the full Git history first")
    require(IMPORT in git("rev-list", "--first-parent", source).splitlines(), "Missing import on mainline")
    version = validate(source, args.version, args.package)
    tag = f"v{version}"
    if args.publish:
        require(args.package and args.version, "Publishing requires a package and an explicit version")
        require(not git("status", "--porcelain"), "Publish from a clean checkout")
        require(source == git("rev-parse", "refs/remotes/origin/main"), "Publish the current main only")
        if args.package in ("laravel", "dbal"):
            labels = {"laravel": "Laravel", "dbal": "DBAL"}
            changelog = git("show", f"{source}:{PACKAGES[args.package][0]}/CHANGELOG.md")
            require(
                re.search(rf"^## \[{re.escape(version)}\] - \d{{4}}-\d{{2}}-\d{{2}}$", changelog, re.M),
                f"Date the {labels[args.package]} changelog for {version} before publishing",
            )

        dependencies = {
            "native": (),
            "pdo": ("native",),
            "laravel": ("native", "pdo"),
            "dbal": ("native", "pdo"),
        }
        for dependency in dependencies[args.package]:
            check_remote(dependency, split(dependency, source), tag, dependency=True)

    selected = active_packages(source, args.package)
    for key in selected:
        tip = split(key, source)
        print(f"{key} {tip} {tag} {remote(key)}", flush=True)
        if (args.publish or args.check_remote) and check_remote(key, tip, tag):
            print(f"{key} {tag} already published at this commit")
            continue
        if args.publish:
            git(
                "push",
                "--atomic",
                "--no-follow-tags",
                "--recurse-submodules=no",
                remote(key),
                f"{tip}:refs/heads/main",
                f"{tip}:refs/tags/{tag}",
            )


if __name__ == "__main__":
    try:
        main()
    except subprocess.CalledProcessError as error:
        sys.exit(error.returncode)
