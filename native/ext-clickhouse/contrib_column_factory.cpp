#include "src/column_factory.h"
#include "clickhouse/columns/date.h"

/* The pinned factory has no hooks for custom columns. Substitute only its
 * construction sites, so nested columns and wire reads use the same types as
 * Column::create(). All other translation units use the upstream base types. */
#define ColumnDecimal php_clickhouse_decimal
#define ColumnMap php_clickhouse_map
#include "clickhouse/columns/factory.cpp"
#undef ColumnMap
#undef ColumnDecimal
