#ifndef PHP_CLICKHOUSE_COLUMN_FACTORY_H
#define PHP_CLICKHOUSE_COLUMN_FACTORY_H

#include "clickhouse/columns/decimal.h"
#include "clickhouse/columns/map.h"
#include "clickhouse/exceptions.h"

/* A failed type check during a read leaves part of a packet on the socket. */
class php_clickhouse_unsupported_decimal : public clickhouse::ValidationError
{
  public:
    using clickhouse::ValidationError::ValidationError;
};

class php_clickhouse_decimal final : public clickhouse::ColumnDecimal
{
  public:
    php_clickhouse_decimal(size_t precision, size_t scale)
        : ColumnDecimal(check_precision(precision, scale), scale)
    {
    }

  private:
    static size_t check_precision(size_t precision, size_t scale)
    {
        // The bundled driver has at most 16 bytes of decimal storage. Never
        // let it read a 32-byte Decimal256 value as two Decimal128 values.
        if (precision == 0 || precision > 38 || scale > precision) {
            throw php_clickhouse_unsupported_decimal(
                "ClickHouse Decimal requires precision 1..38 and scale 0..precision");
        }
        return precision;
    }
};

/* ColumnMap shares the array passed to its constructor. Keep that reference
 * so conversion can visit the original tuples without slicing each row. */
class php_clickhouse_map final : public clickhouse::ColumnMap
{
  public:
    explicit php_clickhouse_map(const std::shared_ptr<clickhouse::ColumnArray> &entries)
        : ColumnMap(entries), entries(entries)
    {
    }

    const std::shared_ptr<clickhouse::ColumnArray> entries;
};

#endif
