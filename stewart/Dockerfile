# Stewart and the automations on the PAM runtime (PHP 8.5).
FROM debian:bookworm-slim

ARG PAM_VERSION=v2.2.27
RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates curl git unzip \
    && rm -rf /var/lib/apt/lists/* \
    && curl --proto '=https' --tlsv1.2 -fsSL -o /tmp/install.sh \
        "https://github.com/push-in/pam/releases/download/${PAM_VERSION}/install.sh" \
    && PAM_VERSION="${PAM_VERSION}" PAM_INSTALL_DIR=/opt/pam PAM_BIN_DIR=/usr/local/bin sh /tmp/install.sh \
    && rm /tmp/install.sh \
    && pam --version

WORKDIR /app
COPY composer.json composer.lock ./
RUN pam composer install --no-dev --no-interaction --no-scripts --no-autoloader --prefer-dist
COPY . .
RUN pam composer dump-autoload --optimize --no-dev \
    && useradd --uid 1000 --create-home stewart \
    && mkdir -p var /data && chown -R stewart var /data

USER stewart
EXPOSE 8099
CMD ["pam", "vendor/bin/stewart", "run"]
