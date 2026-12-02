# syntax=docker/dockerfile:1
#
# pam-crawl HTTP API (crawl4ai-compatible, port 11235) on the PAM runtime.
#
#   docker build -t pam-crawl .                       # browserless server (default)
#   docker build --target browser -t pam-crawl:browser .  # + Chromium + pushinbr/pam-crawl-browser
#   docker run -p 11235:11235 pam-crawl

ARG DEBIAN=debian:bookworm-slim

# ---- 1. PAM runtime (official installer) + Composer autoloader ----------------------
FROM ${DEBIAN} AS build
ARG PAM_VERSION=
RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates curl \
    && rm -rf /var/lib/apt/lists/*
RUN curl -fsSL https://github.com/push-in/pam/releases/latest/download/install.sh -o /tmp/install.sh \
    && PAM_INSTALL_DIR=/opt/pam PAM_BIN_DIR=/usr/local/bin HOME=/root sh /tmp/install.sh ${PAM_VERSION} \
    && rm /tmp/install.sh \
    && mv "$(dirname "$(dirname "$(readlink -f /usr/local/bin/pam)")")" /opt/pam/runtime \
    # server image: drop the mobile (PAM Native / Android) toolchains
    && rm -rf /opt/pam/runtime/share/pam/native /opt/pam/runtime/share/pam/runtime/android \
    && ln -sf /opt/pam/runtime/bin/pam-run /usr/local/bin/pam \
    && pam --version

WORKDIR /app
COPY composer.json composer.lock ./
RUN pam composer install --no-dev --no-interaction --no-progress --no-scripts --no-autoloader
COPY bin ./bin
COPY src ./src
COPY server.php LICENSE NOTICE README.md ./
RUN pam composer dump-autoload --no-dev --classmap-authoritative --no-interaction \
    && rm -f composer.lock

# Optional browser build: adds the renderer plugin (pushinbr/pam-crawl-browser).
FROM build AS build-browser
RUN pam composer require --no-dev --no-interaction --no-progress --classmap-authoritative pushinbr/pam-crawl-browser \
    && rm -f composer.lock

# ---- 2. Runtime base -------------------------------------------------------------------
FROM ${DEBIAN} AS runtime
RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates poppler-utils tini \
    && rm -rf /var/lib/apt/lists/* \
    && useradd --create-home --uid 10001 --shell /usr/sbin/nologin crawl \
    && install -d -o crawl -g crawl /data
COPY --from=build /opt/pam/runtime /opt/pam/runtime
RUN ln -s /opt/pam/runtime/bin/pam-run /usr/local/bin/pam \
    && ln -s /app/bin/crawl /usr/local/bin/crawl
ENV CRAWL_HOST=0.0.0.0 \
    CRAWL_PORT=11235 \
    CRAWL_STATE_DIR=/data \
    CRAWL_WORKERS=2
WORKDIR /app
EXPOSE 11235
HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
    CMD ["pam", "-r", "$c = @file_get_contents('http://127.0.0.1:' . (getenv('CRAWL_PORT') ?: 11235) . '/health', false, stream_context_create(['http' => ['timeout' => 4]])); exit(str_contains((string) $c, '\"ok\"') ? 0 : 1);"]
ENTRYPOINT ["/usr/bin/tini", "--"]
CMD ["sh", "-c", "exec pam start server.php --workers \"${CRAWL_WORKERS}\""]

# ---- 3. Optional target: Chromium + browser renderer (docker build --target browser) -------
FROM runtime AS browser
RUN apt-get update \
    && apt-get install -y --no-install-recommends chromium fonts-liberation fonts-noto-color-emoji \
    && rm -rf /var/lib/apt/lists/*
COPY --from=build-browser /app /app
ENV CHROME_PATH=/usr/bin/chromium
USER crawl:crawl

# ---- 4. Default target: browserless server -------------------------------------------------
FROM runtime AS server
COPY --from=build /app /app
USER crawl:crawl
