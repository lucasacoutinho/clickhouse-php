#ifndef PHP_PDO_CLICKHOUSE_H
#define PHP_PDO_CLICKHOUSE_H

#ifdef HAVE_CONFIG_H
#include "config.h"
#endif

extern "C" {
#include "php.h"
#include "ext/pdo/php_pdo.h"
#include "ext/pdo/php_pdo_driver.h"
}

#define PHP_PDO_CLICKHOUSE_VERSION "1.6.4"

#if PHP_VERSION_ID < 80000
typedef int zend_result;
#endif

#ifndef PDO_PARAM_TYPE
#define PDO_PARAM_TYPE(param_type) ((param_type) & ~PDO_PARAM_INPUT_OUTPUT)
#endif

extern const pdo_driver_t pdo_clickhouse_driver;

#include "clickhouse/client.h"
#include "clickhouse/block.h"
#include "src/query_stats.h"

#include <memory>
#include <optional>
#include <string>
#include <vector>

enum
{
    PDO_CLICKHOUSE_ATTR_STREAMING = PDO_ATTR_DRIVER_SPECIFIC,
    PDO_CLICKHOUSE_ATTR_QUERY_ID,
    PDO_CLICKHOUSE_ATTR_QUERY_STATS
};

struct pdo_clickhouse_stmt;

/* Per-connection driver data stored in pdo_dbh_t->driver_data. */
struct pdo_clickhouse_db_handle
{
    /* The native client copies callbacks, so their target must outlive it. */
    php_clickhouse_query_stats stats;
    std::string query_id;
    std::unique_ptr<clickhouse::ClientOptions> options;
    std::unique_ptr<clickhouse::Client> client;

    /* Connection state */
    bool ssl_enabled;
    bool transport_failed;
    pdo_clickhouse_stmt *active_stmt = nullptr;
    size_t max_buffered_rows;
    size_t max_buffered_bytes;

    /* Error state */
    int errcode;
    std::string errmsg;
};

struct pdo_clickhouse_result_block
{
    size_t rows;
    std::vector<clickhouse::ColumnRef> columns;
};

/* Per-statement driver data stored in pdo_stmt_t->driver_data. */
struct pdo_clickhouse_stmt
{
    pdo_clickhouse_db_handle *H; /* back-reference to connection */

    std::optional<std::string> query_id;
    php_clickhouse_query_stats stats;
    bool streaming;
    bool active; /* This statement owns the pending response. */

    /* Streaming statements retain at most one data block. */
    std::vector<pdo_clickhouse_result_block> blocks;
    std::vector<std::string> col_names;
    std::vector<std::string> col_type_names;
    size_t total_rows;
    size_t current_block;
    size_t rows_fetched_in_block;

    /* Extended errors belong to the statement that produced them. */
    int errcode;
    std::string errmsg;
};

static inline zend_long pdo_clickhouse_row_count(uint64_t rows)
{
    return rows > static_cast<uint64_t>(ZEND_LONG_MAX) ? ZEND_LONG_MAX
                                                       : static_cast<zend_long>(rows);
}

/* Method tables */
extern const struct pdo_dbh_methods clickhouse_dbh_methods;
extern const struct pdo_stmt_methods clickhouse_stmt_methods;

bool pdo_clickhouse_ready(pdo_dbh_t *dbh, pdo_stmt_t *stmt);
const char *pdo_clickhouse_sqlstate(const std::exception &e);
void pdo_clickhouse_exception(pdo_dbh_t *dbh, pdo_stmt_t *stmt, const std::exception &e);

/* Error helper */
void pdo_clickhouse_error(pdo_dbh_t *dbh, pdo_stmt_t *stmt, int errcode, const char *errmsg,
                          const char *sqlstate);
void pdo_clickhouse_clear_error(pdo_dbh_t *dbh, pdo_stmt_t *stmt);

#endif /* PHP_PDO_CLICKHOUSE_H */
