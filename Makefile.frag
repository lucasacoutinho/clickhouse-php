# The checked-in header supports PHP 7.4 through 8.6. Prevent PHP's implicit
# stub rule from replacing it with version-specific class entries on rebuild.
clickhouse_arginfo.h $(srcdir)/clickhouse_arginfo.h: ;
