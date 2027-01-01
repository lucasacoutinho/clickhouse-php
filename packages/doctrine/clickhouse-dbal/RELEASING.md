# Releasing the DBAL package

Use the [clickhouse-php release workflow](https://github.com/lucasacoutinho/clickhouse-php/blob/main/RELEASING.md)
from the source repository. Select `dbal` after both extension releases
and the matching PDO image are available. The first coordinated version
after the initial native and PDO 1.6.4 releases is v1.6.4.

The distribution repository's `Release` workflow checks the tag against
`main` and the dated changelog, tests both tagged extensions and publishes
the Composer ZIP and checksum. Its manual trigger can rebuild an existing
release at the current distribution head. It cannot create a tag.

Verify the version on [Packagist](https://packagist.org/packages/lucasacoutinho/clickhouse-dbal)
before announcing it.
