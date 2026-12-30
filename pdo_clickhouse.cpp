#include "php_pdo_clickhouse.h"

extern "C" {
#include "ext/standard/info.h"
}

#include "src/block.h"

#include <string_view>
#include <unordered_set>

static std::string quote_identifier(std::string_view name)
{
    if (name.empty() || name.find('\0') != std::string_view::npos) {
        throw clickhouse::ValidationError("Expected a non-empty ClickHouse identifier without NUL");
    }
    std::string quoted = "`";
    for (char ch : name) {
        if (ch == '`' || ch == '\\') {
            quoted += '\\';
        }
        quoted += ch;
    }
    quoted += '`';
    return quoted;
}

static clickhouse::Query insert_query(std::string_view table, const clickhouse::Block &block,
                                      const std::string &id, zval *settings)
{
    std::string sql = "INSERT INTO ";
    const auto dot = table.find('.');
    if (dot != std::string_view::npos) {
        sql += quote_identifier(table.substr(0, dot)) + ".";
        table.remove_prefix(dot + 1);
        if (table.find('.') != std::string_view::npos) {
            throw clickhouse::ValidationError("Expected table or database.table");
        }
    }
    sql += quote_identifier(table) + " (";
    std::unordered_set<std::string_view> names;
    for (size_t i = 0; i < block.GetColumnCount(); ++i) {
        const auto &name = block.GetColumnName(i);
        if (!names.insert(name).second || block[i]->Size() != block.GetRowCount()) {
            throw clickhouse::ValidationError("Expected unique columns of equal length");
        }
        if (i != 0) {
            sql += ", ";
        }
        sql += quote_identifier(name);
    }
    clickhouse::Query query(sql + ") VALUES", id);

    if (settings) {
        zend_string *key;
        zval *value;
        ZEND_HASH_FOREACH_STR_KEY_VAL(Z_ARRVAL_P(settings), key, value)
        {
            ZVAL_DEREF(value);
            if (!key || ZSTR_LEN(key) == 0) {
                throw clickhouse::ValidationError(
                    "ClickHouse settings require non-empty string keys");
            }
            if (Z_TYPE_P(value) == IS_NULL) {
                continue;
            }
            clickhouse::QuerySettingsField field;
            field.flags = clickhouse::QuerySettingsField::IMPORTANT;
            switch (Z_TYPE_P(value)) {
            case IS_TRUE:
            case IS_FALSE:
                field.value = Z_TYPE_P(value) == IS_TRUE ? "1" : "0";
                break;
            case IS_STRING:
            case IS_LONG:
            case IS_DOUBLE: {
                zend_string *str = zval_get_string(value);
                field.value.assign(ZSTR_VAL(str), ZSTR_LEN(str));
                zend_string_release(str);
                break;
            }
            default:
                throw clickhouse::ValidationError("ClickHouse settings require scalar values");
            }
            query.SetSetting(std::string(ZSTR_VAL(key), ZSTR_LEN(key)), field);
        }
        ZEND_HASH_FOREACH_END();
    }
    return query;
}

static bool matches_sample(const clickhouse::Block &block, const clickhouse::Block &sample)
{
    if (block.GetColumnCount() != sample.GetColumnCount()) {
        return false;
    }
    for (size_t i = 0; i < block.GetColumnCount(); ++i) {
        if (block.GetColumnName(i) != sample.GetColumnName(i) ||
            !block[i]->GetType().IsEqual(sample[i]->GetType())) {
            return false;
        }
    }
    return true;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pdo_clickhouse_insert_block, 0, 3, IS_LONG, 0)
ZEND_ARG_OBJ_INFO(0, pdo, PDO, 0)
ZEND_ARG_TYPE_INFO(0, table, IS_STRING, 0)
ZEND_ARG_OBJ_INFO(0, block, ClickHouse\\Driver\\Block, 0)
ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, settings, IS_ARRAY, 1, "null")
ZEND_END_ARG_INFO()

static PHP_FUNCTION(pdo_clickhouse_insert_block)
{
    zval *pdo;
    zend_string *table;
    zval *block_zv;
    zval *settings = nullptr;
    ZEND_PARSE_PARAMETERS_START(3, 4)
    Z_PARAM_OBJECT_OF_CLASS(pdo, php_pdo_get_dbh_ce())
    Z_PARAM_STR(table)
    Z_PARAM_OBJECT_OF_CLASS(block_zv, clickhouse_ce_Block)
    Z_PARAM_OPTIONAL
    Z_PARAM_ARRAY_EX(settings, 1, 0)
    ZEND_PARSE_PARAMETERS_END();

    auto *dbh = Z_PDO_DBH_P(pdo);
    if (!dbh || dbh->driver != &pdo_clickhouse_driver || !dbh->driver_data) {
        zend_type_error("Expected an initialized ClickHouse PDO connection");
        return;
    }

    auto *H = static_cast<pdo_clickhouse_db_handle *>(dbh->driver_data);
    pdo_clickhouse_clear_error(dbh, nullptr);
    if (pdo_clickhouse_ready(dbh, nullptr)) {
        try {
            const auto &block = Z_CLICKHOUSE_BLOCK_P(block_zv)->block;
            if (!block || block->GetColumnCount() == 0 || block->GetRowCount() == 0) {
                throw clickhouse::ValidationError("Expected a non-empty ClickHouse block");
            }

            const auto query =
                insert_query({ZSTR_VAL(table), ZSTR_LEN(table)}, *block, H->query_id, settings);
            H->stats.reset(H->query_id);
            const auto sample = H->client->BeginInsert(query);
            // End an invalid insert with zero rows so the connection stays usable.
            if (!matches_sample(*block, sample)) {
                H->client->EndInsert();
                throw clickhouse::ValidationError(
                    "Block columns do not match the ClickHouse table schema");
            }
            H->client->SendInsertBlock(*block);
            H->client->EndInsert();
            H->stats.written_rows = block->GetRowCount();
            RETURN_LONG(pdo_clickhouse_row_count(H->stats.written_rows));
        } catch (const std::exception &e) {
            pdo_clickhouse_exception(dbh, nullptr, e);
            // BeginInsert/EndInsert can leave the client in its inserting state.
            // Reconnect without resending a block whose outcome may be unknown.
            if (!H->transport_failed && H->client->IsInserting()) {
                try {
                    H->client->ResetConnection();
                } catch (const std::exception &) {
                    H->transport_failed = true;
                }
            }
        }
    }
    pdo_throw_exception(H->errcode > 0 ? static_cast<unsigned int>(H->errcode) : 0,
                        H->errmsg.data(), &dbh->error_code);
}

static const zend_function_entry pdo_clickhouse_functions[] = {
    PHP_FE(pdo_clickhouse_insert_block, arginfo_pdo_clickhouse_insert_block) PHP_FE_END};

extern "C" {

#if defined(ZTS) && defined(COMPILE_DL_PDO_CLICKHOUSE)
ZEND_TSRMLS_CACHE_DEFINE()
#endif

static const zend_module_dep pdo_clickhouse_deps[] = {
    ZEND_MOD_REQUIRED("pdo") ZEND_MOD_REQUIRED("clickhouse") ZEND_MOD_END};

static PHP_MINIT_FUNCTION(pdo_clickhouse)
{
    if (php_pdo_register_driver(&pdo_clickhouse_driver) == FAILURE) {
        return FAILURE;
    }
    auto *pdo = php_pdo_get_dbh_ce();
    zend_declare_class_constant_long(pdo, ZEND_STRL("CLICKHOUSE_ATTR_STREAMING"),
                                     PDO_CLICKHOUSE_ATTR_STREAMING);
    zend_declare_class_constant_long(pdo, ZEND_STRL("CLICKHOUSE_ATTR_QUERY_ID"),
                                     PDO_CLICKHOUSE_ATTR_QUERY_ID);
    zend_declare_class_constant_long(pdo, ZEND_STRL("CLICKHOUSE_ATTR_QUERY_STATS"),
                                     PDO_CLICKHOUSE_ATTR_QUERY_STATS);
    return SUCCESS;
}

static PHP_MSHUTDOWN_FUNCTION(pdo_clickhouse)
{
    php_pdo_unregister_driver(&pdo_clickhouse_driver);
    return SUCCESS;
}

static PHP_RINIT_FUNCTION(pdo_clickhouse)
{
#if defined(ZTS) && defined(COMPILE_DL_PDO_CLICKHOUSE)
    ZEND_TSRMLS_CACHE_UPDATE();
#endif
    return SUCCESS;
}

static PHP_MINFO_FUNCTION(pdo_clickhouse)
{
    php_info_print_table_start();
    php_info_print_table_row(2, "PDO Driver for ClickHouse", "enabled");
    php_info_print_table_row(2, "PDO Driver Version", PHP_PDO_CLICKHOUSE_VERSION);
    php_info_print_table_row(2, "Protocol", "Native TCP (port 9000)");
    php_info_print_table_end();
}

zend_module_entry pdo_clickhouse_module_entry = {STANDARD_MODULE_HEADER_EX,
                                                 NULL,
                                                 pdo_clickhouse_deps,
                                                 "pdo_clickhouse",
                                                 pdo_clickhouse_functions,
                                                 PHP_MINIT(pdo_clickhouse),
                                                 PHP_MSHUTDOWN(pdo_clickhouse),
                                                 PHP_RINIT(pdo_clickhouse),
                                                 NULL,
                                                 PHP_MINFO(pdo_clickhouse),
                                                 PHP_PDO_CLICKHOUSE_VERSION,
                                                 STANDARD_MODULE_PROPERTIES};

#ifdef COMPILE_DL_PDO_CLICKHOUSE
ZEND_GET_MODULE(pdo_clickhouse)
#endif

} /* extern "C" */
