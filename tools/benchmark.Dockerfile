FROM php:8.5-cli AS build
RUN apt-get update && apt-get install -y --no-install-recommends libssl-dev pkg-config
WORKDIR /build
COPY ext-clickhouse/ ext-clickhouse/
COPY ext-clickhouse-pdo/ ext-clickhouse-pdo/
RUN cd ext-clickhouse && phpize && ./configure --enable-clickhouse && make -j"$(nproc)" && make install
RUN cd ext-clickhouse-pdo && phpize && ./configure --enable-pdo-clickhouse && make -j"$(nproc)" && make install

FROM php:8.5-cli
COPY --from=build /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
RUN docker-php-ext-enable clickhouse pdo_clickhouse \
    && php -r 'exit(phpversion("clickhouse") === phpversion("pdo_clickhouse") \
        && function_exists("pdo_clickhouse_insert_block") ? 0 : 1);'
