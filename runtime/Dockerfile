FROM php:8.4-cli-alpine

RUN apk add --no-cache sqlite-libs \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS sqlite-dev \
    && docker-php-ext-install pdo_sqlite \
    && apk del .build-deps
WORKDIR /app
COPY core /app/core
COPY runtime /app/runtime
RUN mkdir -p /app/runtime/var/locks && chown -R www-data:www-data /app/runtime/var
USER www-data
EXPOSE 8080
CMD ["php", "-S", "0.0.0.0:8080", "-t", "runtime/public", "runtime/public/router.php"]
