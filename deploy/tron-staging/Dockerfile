FROM wordpress:6.9.4-php8.3-apache

# The official WordPress image provides the exact WordPress/PHP version
# and extensions. Add a CLI entrypoint for isolated, persistent test commands.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends curl ca-certificates; \
    curl -fsSL --retry 3 \
      https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar \
      -o /usr/local/bin/wp; \
    chmod 0755 /usr/local/bin/wp; \
    php /usr/local/bin/wp --info >/dev/null; \
    rm -rf /var/lib/apt/lists/*
