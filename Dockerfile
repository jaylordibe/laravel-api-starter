FROM jaylordibe/laravel-php:8.5@sha256:4a806122252566fc882c20dbcfaeaa91b1b348ab87655735304a2a5bbce0b5ec

# The base image is rebuilt on its own schedule, so it can lag Debian's security
# fixes; the image scan fails on any HIGH or CRITICAL finding that has a fix.
# Upgrading here gives the image the fixed packages as soon as Debian publishes them.
RUN apt-get update \
 && DEBIAN_FRONTEND=noninteractive apt-get upgrade -y --no-install-recommends \
 && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html

# Dependencies first, in their own layer, keyed on the lock file alone. A change to
# application code then reuses this layer instead of reinstalling every package.
# --no-scripts and --no-autoloader because neither the application nor artisan is
# here yet; both run below, once the code is.
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --no-autoloader --prefer-dist

# Copy application code
COPY . .

# Production opcache settings. See the file for why. PHP_INI_DIR comes from the
# base image's ENV (the official PHP image's /usr/local/etc/php). Named `zz-` because
# PHP loads conf.d in byte order: it must sort after every file the base installs
# there, so no opcache setting the base adds later can override it.
COPY docker/php/opcache-production.ini ${PHP_INI_DIR}/conf.d/zz-opcache-production.ini

# Finish the install (production only)
#
# The runtime-writable directories are recreated first. .dockerignore excludes
# storage/logs and storage/framework on purpose —
# they hold a developer's local log/cache output, which must never ship inside an
# image — but excluding them also removes the DIRECTORIES, and `view:cache` runs
# `view:clear` first, which aborts with "View path not found" when the view path
# is missing. php-fpm then needs the same paths writable at runtime.
#
# WHAT IS CACHED HERE, AND WHAT IS NOT:
#
# `view:cache` compiles Blade templates. Its output depends only on files in the
# build context, so freezing it into a layer is correct and saves the work at
# every container start.
#
# `config:cache` and `route:cache` are deliberately NOT run here. config:cache
# evaluates every env() call and writes the RESULT; Laravel then loads that file
# and stops reading .env and config/*.php altogether. Because .dockerignore
# excludes .env, a build-time cache freezes the DEFAULTS from config/*.php — so
# the image would ship DB_HOST=127.0.0.1 baked in and silently ignore whatever
# the platform injects at runtime. route:cache has the same problem via
# `app()->environment()` and config() calls in the route files.
#
# Both are run by docker/entrypoint.sh at container start instead, against the
# environment the container actually received. See tests/Feature/ConfigurationContractFeatureTest.php and
# the `docker` job in .github/workflows/test.yml, which assert exactly this.
#
# The chown runs LAST, after the artisan cache commands have written into
# bootstrap/cache as root; doing it earlier would leave those files root-owned.
# nginx and php-fpm serve as www-data in the base image (nginx.conf: `user
# www-data;`), so anything the application writes must belong to that user.
#
# storage/app is recreated for the same reason: .dockerignore excludes it so a
# developer's local uploads — and the Passport key files that sit beside them in
# storage/ — never enter a distributable layer, but the `local` and `public`
# disks still resolve their roots there at runtime.
RUN mkdir -p \
        storage/app/private \
        storage/app/public \
        storage/framework/cache/data \
        storage/framework/cache/locks \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache && \
    composer dump-autoload --no-dev --optimize --no-interaction && \
    php artisan view:cache && \
    chown -R www-data:www-data storage bootstrap/cache

# The runtime selector. It prepares the application (runtime config cache, ports,
# startup checks) and hands the base entrypoint the command for the selected
# runtime — the web stack with Horizon switched off, or Horizon alone. Without it
# the base image's default command runs Horizon inside every web container, so
# each API replica would also add a Horizon master. See docker/entrypoint.sh.
COPY docker/entrypoint.sh /usr/local/bin/app-entrypoint.sh
COPY docker/healthcheck.sh /usr/local/bin/app-healthcheck.sh
RUN chmod 0755 /usr/local/bin/app-entrypoint.sh /usr/local/bin/app-healthcheck.sh

# The default is the web runtime, so a platform that overrides nothing gets an API
# container and never an accidental queue worker. Every other mode is opt-in via
# this variable — never by the command, which only `artisan` mode reads.
ENV APP_RUNTIME_MODE=api

# Overrides the base image's healthcheck, which knows neither the php-fpm ping port
# this entrypoint may move (PORT=8080) nor what a healthy worker means for this
# application.
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 \
    CMD /usr/local/bin/app-healthcheck.sh

# No CMD: the runtime is chosen by APP_RUNTIME_MODE, and setting ENTRYPOINT here
# resets the base image's CMD anyway. Arguments are read only by `artisan` mode.
ENTRYPOINT ["/usr/local/bin/app-entrypoint.sh"]
