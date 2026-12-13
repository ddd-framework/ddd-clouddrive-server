# The image of the drive service (`clouddrive-server`, tag = version), built from the reference kernel of
# this repository. One image for every role (docs/operations.md › Roles):
# - web, two containers of this image in one pod (the application's pattern): `php-fpm` and `nginx`; each dies on its
#   own and the kubelet restarts it; `web` runs both in one container for a local run (it exits when either exits);
# - workers and crons: `php app/bin/console …`.
# clamd is not in the image: it runs beside it (CLOUDDRIVE_SERVER_CLAMD_URL). PHP 8.3, PostgreSQL only.

# The converter runner (docker/converter-runner, docs/operations.md › Converter isolation): starts LibreOffice as the
# converter uid, never the worker's. The uid and gid are compiled in; the runner can switch to no other identity.
FROM debian:bookworm-slim AS converter-runner
ARG CONVERTER_UID=10001
ARG CONVERTER_GID=10001
RUN apt-get update \
    && apt-get install -y --no-install-recommends gcc libc6-dev \
    && rm -rf /var/lib/apt/lists/*
COPY docker/converter-runner/clouddrive-converter-run.c /src/clouddrive-converter-run.c
RUN gcc -O2 -Wall -Wextra -Werror -D_FORTIFY_SOURCE=2 -fstack-protector-strong -fPIE -pie \
        -DCONVERTER_UID=${CONVERTER_UID} -DCONVERTER_GID=${CONVERTER_GID} \
        -o /clouddrive-converter-run /src/clouddrive-converter-run.c

# The seccomp program of the converter sandbox (docker/sandbox-seccomp, docs/operations.md › Converter isolation ›
# Sandbox): built and written on the architecture of the image (amd64, arm64), refuses SysV IPC, memfd_create and new user
# namespaces (unshare/clone with CLONE_NEWUSER: EPERM, clone3: ENOSYS)
FROM debian:bookworm-slim AS sandbox-seccomp
RUN apt-get update \
    && apt-get install -y --no-install-recommends gcc libc6-dev libseccomp-dev \
    && rm -rf /var/lib/apt/lists/*
COPY docker/sandbox-seccomp/clouddrive-sandbox-seccomp.c /src/clouddrive-sandbox-seccomp.c
RUN gcc -O2 -Wall -Wextra -Werror -o /clouddrive-sandbox-seccomp /src/clouddrive-sandbox-seccomp.c -lseccomp \
    && /clouddrive-sandbox-seccomp /converter-sandbox.bpf \
    && test -s /converter-sandbox.bpf

# The program alone (tests/Sandbox/run-mutations.sh builds a mutated one):
#   docker build --target sandbox-seccomp-program --output type=local,dest=<directory> .
FROM scratch AS sandbox-seccomp-program
COPY --from=sandbox-seccomp /converter-sandbox.bpf /converter-sandbox.bpf

FROM php:8.3-fpm-bookworm AS base

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    APP_ENV=prod \
    APP_DEBUG=0

# nginx; the PHP extensions (pdo_pgsql, intl, zip, opcache, pcntl for workers, gd: a requirement of mgamadeus/ddd,
# apcu: Core's default cache (class lists, reflection, the process-local cache),
# imagick: Core's PhotoUtils and RasterImageDecoder use Imagick; the drive's own type detection reads magic bytes and needs neither);
# LibreOffice (writer, calc, impress, no Java) and fonts for the PDF renditions; prlimit (util-linux) caps the
# converter's address space; setcap (libcap2-bin) gives the converter runner its capabilities; bubblewrap runs every
# conversion and text merge in a sandbox of its own (isolation `sandbox`, always in multi-tenant mode; the container
# needs user namespaces and an unmasked /proc for it, docs/operations.md › Converter isolation › Sandbox; util-linux
# 2.36.1 or later: Core creates the sandbox's network namespace with `unshare --map-user`, checked here); file/libmagic
# for content sniffing; bash for the `web` entrypoint (and the descriptor closing of isolated processes); rsvg-convert
# (librsvg2-bin) draws the previews of SVG pictures (Core's SvgRasterizer, capped by prlimit); poppler-utils: pdftotext
# (content index) and pdftoppm (page 1 of a PDF for its previews, the pages OCR reads); tesseract-ocr with the German and
# English data: OCR of scanned PDF pages without a text layer (`contentIndex.ocr`, languages deu+eng by default; another
# language needs its tesseract-ocr-<lang> package here)
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        nginx ca-certificates curl unzip git util-linux procps file bash libcap2-bin bubblewrap librsvg2-bin poppler-utils \
        tesseract-ocr tesseract-ocr-deu tesseract-ocr-eng \
        libpq-dev libicu-dev libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev libmagickwand-dev libmagickwand-6.q16-6 libheif1 \
        libreoffice-writer-nogui libreoffice-calc-nogui libreoffice-impress-nogui \
        fonts-dejavu fonts-liberation2 fonts-noto-core fonts-crosextra-carlito fonts-crosextra-caladea \
    && docker-php-ext-configure gd --with-jpeg --with-freetype \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql intl zip opcache pcntl gd \
    && pecl install imagick apcu \
    && docker-php-ext-enable imagick apcu \
    && php -r 'exit(class_exists("Imagick") && Imagick::queryFormats("PNG") !== [] ? 0 : 1);' \
    && unshareVersion="$(unshare --version | grep -oE '[0-9]+\.[0-9]+(\.[0-9]+)?' | head -1)" \
    && if [ "$(printf '%s\n' 2.36.1 "$unshareVersion" | sort -V | head -1)" != 2.36.1 ]; then echo "util-linux $unshareVersion: the sandbox's network namespace needs unshare --map-user (2.36.1)" >&2; exit 1; fi \
    && apt-get purge -y --auto-remove libpq-dev libicu-dev libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev libmagickwand-dev \
    && apt-get install -y --no-install-recommends libpq5 libicu72 libzip4 libpng16-16 libjpeg62-turbo libfreetype6 libmagickwand-6.q16-6 \
    && rm -rf /var/lib/apt/lists/*

# Composer 2.8: 2.9 refuses firebase/php-jwt 6.x (an advisory) which mgamadeus/ddd still requires
COPY --from=composer:2.8 /usr/bin/composer /usr/bin/composer
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-clouddrive.ini
# ImageMagick: an allow-list policy (raster coders only, no delegate, no @file) instead of Debian's default, which
# refuses PostScript and PDF only (MVG decodes, MSL and TEXT crash the reading process); checked in the image stage
COPY docker/imagemagick-policy.xml /etc/ImageMagick-6/policy.xml
# loaded after the base image's zz-docker.conf (alphabetical), whose `listen = 9000` would otherwise win
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.d/zzz-clouddrive.conf
COPY docker/nginx.conf /etc/nginx/nginx.conf
COPY docker/entrypoint.sh /usr/local/bin/clouddrive-entrypoint
# officeRenditions.sandboxSeccompProgramPath (its default): without it no multi-tenant conversion and no merge
COPY --from=sandbox-seccomp /converter-sandbox.bpf /usr/local/lib/clouddrive/converter-sandbox.bpf

WORKDIR /srv/clouddrive

# The lock of the image, resolved on the image's own PHP and extensions (docs/operations.md › Image):
#   docker build --target lock-file --output type=local,dest=. .
# writes composer.lock into the checkout; it is committed with every release (the image installs exactly it).
FROM base AS lock
COPY composer.json ./
# ext-amqp / ext-redis: required by Core's AMQP and Redis messenger transports, which the service does not use (its
# transports are Doctrine); ignored by name, never the whole platform
RUN composer update --no-install --no-interaction --no-scripts --no-plugins \
    --ignore-platform-req=ext-amqp --ignore-platform-req=ext-redis

FROM scratch AS lock-file
COPY --from=lock /srv/clouddrive/composer.lock /composer.lock

FROM base AS image

# The converter's own identity (no home, no shell, member of no other group) and the runner that switches to it:
# readable and executable by www-data only, with cap_setuid and cap_setgid PERMITTED only (raised by the runner for
# the switch alone, so a container that drops them still starts it, without switching). www-data joins the
# converter's group: the job directories belong to both (mode 2770), the worker's own files stay out of reach.
ARG CONVERTER_UID=10001
ARG CONVERTER_GID=10001
COPY --from=converter-runner /clouddrive-converter-run /usr/local/libexec/clouddrive/clouddrive-converter-run
RUN groupadd --system --gid ${CONVERTER_GID} clouddrive-converter \
    && useradd --system --uid ${CONVERTER_UID} --gid ${CONVERTER_GID} --no-create-home --home-dir /nonexistent \
        --shell /usr/sbin/nologin clouddrive-converter \
    && usermod --append --groups clouddrive-converter www-data \
    && chown root:www-data /usr/local/libexec/clouddrive/clouddrive-converter-run \
    && chmod 0750 /usr/local/libexec/clouddrive/clouddrive-converter-run \
    && setcap cap_setuid,cap_setgid=p /usr/local/libexec/clouddrive/clouddrive-converter-run \
    && install -d -o www-data -g www-data -m 0700 /var/lib/clouddrive/spool

# dependencies first (layer cache): exactly the committed lock; the released client and Core come from Packagist (no
# path repositories here)
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist \
    --ignore-platform-req=ext-amqp --ignore-platform-req=ext-redis

COPY . ./
# the Doctrine models are shipped (ShippedDoctrineModelsTest); the generator runs once more so the image never
# serves a model that drifted from its entity (models generated after install, also in prod)
RUN composer dump-autoload --no-dev --classmap-authoritative \
    && php -d memory_limit=1G app/bin/console app:generate-doctrine-models-for-entities --no-interaction \
    && php app/bin/console cache:warmup --no-interaction \
    && php app/bin/console app:untrusted-input:check-runtime --no-interaction \
    && tesseract --list-langs 2>&1 | grep -qx deu && tesseract --list-langs 2>&1 | grep -qx eng \
    && chmod +x /usr/local/bin/clouddrive-entrypoint \
    && CLOUDDRIVE_SERVER_TOKEN_SIGNING_KEYS=build-probe-only-not-a-secret-0123456789 docker/probe-check.sh \
    && rm -rf /tmp/clouddrive-gateway /tmp/nginx-* /var/lib/clouddrive/spool/* \
    && rm -rf app/var/cache/* \
    && chown -R www-data:www-data app/var

# the release of the image (e.g. its tag): every answer carries it as X-App-Release; without one "dev". Late in the
# file, so a new release reuses every layer above.
ARG APP_RELEASE=dev
ENV APP_RELEASE=${APP_RELEASE}

USER www-data
EXPOSE 8080
# graceful in every role: FPM and nginx finish running requests (process_control_timeout, worker_shutdown_timeout),
# Messenger workers finish their message; SIGTERM would make FPM and nginx drop them
STOPSIGNAL SIGQUIT
ENTRYPOINT ["clouddrive-entrypoint"]
CMD ["web"]
