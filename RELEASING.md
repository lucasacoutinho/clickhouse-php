# Releasing ClickHouse PHP

Use **Publish one package** on the source repository's `main` branch.
The workflow previews the selected package by default. Each publishing run
updates one GitHub distribution repository.

| Selection | Distribution repository | Release output |
| --- | --- | --- |
| `native` | [ext-clickhouse](https://github.com/lucasacoutinho/ext-clickhouse) | `php_clickhouse-vX.Y.Z-src.tgz` including the pinned C++ source, and native images |
| `pdo` | [ext-clickhouse-pdo](https://github.com/lucasacoutinho/ext-clickhouse-pdo) | `php_pdo_clickhouse-vX.Y.Z-src.tgz` and PDO images built with the matching native tag |
| `laravel` | [clickhouse-laravel](https://github.com/lucasacoutinho/clickhouse-laravel) | `clickhouse-laravel-vX.Y.Z.zip` and its SHA-256 checksum |
| `dbal` | [clickhouse-dbal](https://github.com/lucasacoutinho/clickhouse-dbal) | `clickhouse-dbal-vX.Y.Z.zip` and its SHA-256 checksum |

[Packagist](https://packagist.org/about) reads a root `composer.json` and
the Git tags for that package. Keep the existing Packagist connections to
the four mirrors. Each extension's release workflow attaches its own
[PIE source archive](https://github.com/php/pie/blob/1.7.x/docs/extension-maintainers.md)
to the corresponding GitHub release. PIE looks up the full tag, including the
leading `v`, in the archive name.

## One-time setup

1. Use `lucasacoutinho/clickhouse-php` as the development repository with
   `main` as the default branch. Transfer the original history along with
   `main`. The initial checkout holds the extra branches under
   `refs/heads/history/*` and tags under `refs/tags/history/*`.
   A backup made with `git bundle create ../clickhouse-php.bundle --branches --tags`
   includes these refs. Git submodules retain their own repositories.
2. Keep Actions enabled in the four distribution repositories. Reserve
   writes to their `main` branches and version tags for this publisher.
   They must accept fast-forward updates and tag creation by the publishing
   identity. Make changes in this source repository, including edits to
   the release workflows stored inside each package.
3. Create a GitHub Actions environment named `distribution` restricted to
   `main`. Store a fine-grained token as `DISTRIBUTION_TOKEN` there. Scope
   it to the four destination repositories with **Contents** and
   **Workflows** write access for [Git ref updates](https://docs.github.com/en/rest/git/refs)
   that include workflow files. The source repository's
   [built-in token](https://docs.github.com/en/actions/concepts/security/github_token)
   is scoped to that repository. Only the publishing step receives the
   distribution token.

## Update the C++ client

Prefer an upstream tag for `native/ext-clickhouse/clickhouse-cpp`. For a
commit after a tag, document which fixes require it and run the full PHP
matrix. Rebuild both drivers together. They share the Abseil-backed integer,
Bool, and endpoint types selected by the native build flags.

A dependency fix can ship in a patch. Use a minor version for changes to
protocol, type, or TLS behavior. Use a major version for PHP API or ABI breaks.

## Prepare a version

- Set both extension version macros in `php_clickhouse.h` and
  `php_pdo_clickhouse.h`. Update the matching extension requirements in
  the PDO, Laravel, and DBAL manifests, the PDO Dockerfile's native tag, and
  the Laravel and DBAL benchmark images. Composer derives package versions from tags.
- Move the planned Laravel and DBAL changes from `Unreleased` to a dated
  `## [X.Y.Z] - YYYY-MM-DD` section and update the comparison links in
  [clickhouse-laravel CHANGELOG.md](packages/laravel/laravel-clickhouse/CHANGELOG.md)
  and [clickhouse-dbal CHANGELOG.md](packages/doctrine/clickhouse-dbal/CHANGELOG.md).
- Merge the changes and wait for the source repository's CI to pass.
  Use the same source commit for the four releases.

Preview the candidate locally from a full clone. The second command reads
the public destination refs. Neither command pushes anything.

```bash
python3 tools/distribute.py --version 1.6.4
python3 tools/distribute.py --version 1.6.4 --check-remote
```

## Publish in order

Open [Publish one package](.github/workflows/publish.yml) in Actions.
Select `main`, enter the version without the `v` prefix, and choose a package.
Leave the push checkbox clear for a preview. Enable it for a release.

1. Publish `native`. Verify the PIE asset and the version at
   [Packagist](https://packagist.org/packages/lucasacoutinho/ext-clickhouse).
2. Publish `pdo`. Check its PIE asset, the versioned PDO image and
   [Packagist](https://packagist.org/packages/lucasacoutinho/ext-clickhouse-pdo).
3. Publish `laravel`. Its release workflow tests the two exact extension
   tags before uploading the ZIP and checksum. Verify
   [Packagist](https://packagist.org/packages/lucasacoutinho/clickhouse-laravel).
4. Publish `dbal`. Its release workflow tests the two exact extension
   tags before uploading the ZIP and checksum. Verify
   [Packagist](https://packagist.org/packages/lucasacoutinho/clickhouse-dbal).

The publisher verifies the selected source commit against `origin/main`
and checks the version and package names. Publishing PDO requires the
matching native tag. Publishing Laravel or DBAL requires both matching
extension tags and a dated changelog. Artifact builds run asynchronously in
each mirror.

## History and recovery

The publisher starts from the selected package's original head (or creates a
root history for packages added after `1143a1e`, such as `dbal`) and replays
only changes to that directory on the first-parent history since `1143a1e`. Each output commit records its source in `Monorepo-Commit`.
It retains the original author and timestamp. A change outside the
directory leaves the package commit unchanged.

Each Git push updates the selected mirror's `main` and `vX.Y.Z` together
using an atomic fast-forward push. Retrying the same version and commit
leaves the existing tag intact. If an artifact build fails after the push,
rerun that workflow in the mirror. A retry of the source workflow cannot
retrigger an existing tag.

If a mirror has an unexpected commit or a version already points elsewhere,
the publisher stops. Inspect the history and reconcile the change before
publishing. Preserve published tags and use a new version for corrections.
