# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

## [1.6.4] - 2027-01-01

### Added

- Initial Doctrine DBAL 4 driver for ClickHouse built on `ext-pdo_clickhouse`
  and `ext-clickhouse` over native TCP with LZ4 and ZSTD wire compression,
  TLS, and mutual TLS.
- `ClickHousePlatform` with modern MergeTree DDL, projections, data skipping
  indexes, keyword list, and `system.*` schema introspection through
  `ClickHouseSchemaManager` and `ClickHouseMetadataProvider`.
- `ClickHouseQueryBuilder` extending Doctrine DBAL's `QueryBuilder` with
  `FINAL`, `SAMPLE`, `PREWHERE`, `ARRAY JOIN`, `ANY`, `GLOBAL`, and `ASOF`
  joins, scalar and recursive CTEs, `WITH FILL` and `INTERPOLATE`, `LIMIT BY`,
  `FORMAT`, per-query `SETTINGS`, scoped query IDs, and direct streaming.
- All 39 ClickHouse data types in `ClickHouseTypes`, covering `Int8` through
  `Int128`, `UInt8` through `UInt128`, `Float32`, `Float64`, `Bool`,
  `Decimal`, `Decimal32`, `Decimal64`, `Decimal128`, `Date`, `Date32`,
  `DateTime`, `DateTime64`, `Time`, `Time64`, `Enum8`, `Enum16`, `UUID`,
  `IPv4`, `IPv6`, `String`, `FixedString`, `LowCardinality`, native `JSON`,
  `Array`, `Map`, `Tuple`, `Point`, `Ring`, `Polygon`, and `MultiPolygon`,
  plus DBAL temporal overrides for integer `DateTime` and `Time` values.
- Single-block streaming cursors (`streamAssociative()` and `streamNumeric()`),
  scoped query IDs, query execution statistics, and scoped session settings.
- Native binary block inserts (`insertNativeBlock()`) and chunked SQL batch
  inserts (`insertBatch()`) with async insert support.
- Lightweight deletes, classic `ALTER TABLE` mutations, `optimizeTable()`,
  `dropPartition()`, and `ping()`.
- Multi-node cluster failover and opt-in read retries on lost connections.
- Opt-in transaction passthrough (`transactions: passthrough`) for frameworks
  such as Doctrine ORM that wrap writes in transactions, while ClickHouse
  writes remain non-atomic.
- Reproducible Docker benchmark suite comparing native TCP, streaming cursors,
  and native block inserts against `friendsofdoctrine/dbal-clickhouse`.

[Unreleased]: https://github.com/lucasacoutinho/clickhouse-dbal/compare/v1.6.4...HEAD
[1.6.4]: https://github.com/lucasacoutinho/clickhouse-dbal/releases/tag/v1.6.4
