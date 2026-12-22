FROM php:8.4-cli
RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev libcurl4-openssl-dev libonig-dev $PHPIZE_DEPS \
    && docker-php-ext-install pdo_pgsql curl mbstring pcntl \
    && pecl install redis && docker-php-ext-enable redis \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /app
COPY . /app
CMD ["sh", "-c", "php bin/init-db.php && exec php -S 0.0.0.0:8000 -t public"]
