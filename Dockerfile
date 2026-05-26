# PHP 8.2 CLI on Alpine. Small image. Has everything we need for tests.
FROM php:8.2-cli-alpine

# git and unzip are needed by Composer for some package sources.
RUN apk add --no-cache git unzip

# Copy Composer from the official image. No need to install it ourselves.
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

# Copy composer.json first. This way the install step is cached in Docker
# until composer.json changes. Source code changes do not invalidate the cache.
COPY composer.json ./
RUN composer install \
        --no-scripts \
        --no-progress \
        --prefer-dist \
        --no-interaction

# Now copy the rest of the project.
COPY . .

# Default command runs the test suite. Override with `docker run ... vendor/bin/phpunit --filter ...`
# or any other command for ad-hoc work.
CMD ["vendor/bin/phpunit", "--colors=always"]
