#ifndef PHP_CLICKHOUSE_QUERY_STATS_H
#define PHP_CLICKHOUSE_QUERY_STATS_H

#include "php_clickhouse.h"
#include "clickhouse/query.h"

#include <cstdint>
#include <string>

struct php_clickhouse_query_stats
{
    std::string query_id;
    uint64_t rows = 0;
    uint64_t bytes = 0;
    uint64_t total_rows = 0;
    uint64_t written_rows = 0;
    uint64_t written_bytes = 0;

    void reset(const std::string &id)
    {
        *this = php_clickhouse_query_stats{id};
    }

    void update(const clickhouse::Progress &progress)
    {
        rows += progress.rows;
        bytes += progress.bytes;
        total_rows += progress.total_rows;
        written_rows += progress.written_rows;
        written_bytes += progress.written_bytes;
    }

    void attach(clickhouse::Query &query)
    {
        query.OnProgress([this](const clickhouse::Progress &progress) { update(progress); });
    }

    void to_zval(zval *result) const
    {
        array_init_size(result, 6);
        add_assoc_stringl(result, "query_id", query_id.data(), query_id.size());
        add_count(result, "rows", rows);
        add_count(result, "bytes", bytes);
        add_count(result, "total_rows", total_rows);
        add_count(result, "written_rows", written_rows);
        add_count(result, "written_bytes", written_bytes);
    }

  private:
    static void add_count(zval *result, const char *name, uint64_t count)
    {
        if (count <= static_cast<uint64_t>(ZEND_LONG_MAX)) {
            add_assoc_long(result, name, static_cast<zend_long>(count));
        } else {
            const auto value = std::to_string(count);
            add_assoc_stringl(result, name, value.data(), value.size());
        }
    }
};

#endif
