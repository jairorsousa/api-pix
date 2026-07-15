#!/bin/sh

set -eu

runtime_secrets=/var/run/pix-bb-secrets
mkdir -p "$runtime_secrets"
chown root:www-data "$runtime_secrets"
chmod 0710 "$runtime_secrets"

copy_secret() {
    source_file="/run/secrets/$1"
    target_file="$runtime_secrets/$1"

    if [ ! -r "$source_file" ]; then
        echo "Secret obrigatorio ausente: $1" >&2
        exit 1
    fi

    install -m 0400 -o www-data -g www-data "$source_file" "$target_file"
}

for secret in app_api_key audit_hmac_key bb_credentials bb_certificate bb_certificate_password; do
    copy_secret "$secret"
done

export APP_API_KEY_FILE="$runtime_secrets/app_api_key"
export AUDIT_HMAC_KEY_FILE="$runtime_secrets/audit_hmac_key"
export BB_CREDENTIALS_FILE="$runtime_secrets/bb_credentials"
export BB_CERT_PATH="$runtime_secrets/bb_certificate"
export BB_CERT_PASSWORD_FILE="$runtime_secrets/bb_certificate_password"

for directory in /var/www/html/storage/cache /var/www/html/storage/logs; do
    mkdir -p "$directory"
    chown www-data:www-data "$directory"
    chmod 0700 "$directory"
done

exec docker-php-entrypoint "$@"
