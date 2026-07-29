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

c6_enabled=$(printf '%s' "${C6_ENABLED:-false}" | tr '[:upper:]' '[:lower:]')
if [ "$c6_enabled" = "true" ] || [ "$c6_enabled" = "1" ] || [ "$c6_enabled" = "yes" ] || [ "$c6_enabled" = "on" ]; then
    for secret in c6-client-id.txt c6-client-secret.txt c6-pix-key.txt c6-certificate.crt c6-certificate.key; do
        source_file="/run/c6-source-secrets/$secret"
        target_name=$(printf '%s' "$secret" | tr '.-' '__')
        target_file="$runtime_secrets/$target_name"

        if [ ! -r "$source_file" ]; then
            echo "Secret obrigatorio do C6 ausente: $secret" >&2
            exit 1
        fi
        install -m 0400 -o www-data -g www-data "$source_file" "$target_file"
    done

    export C6_CLIENT_ID_FILE="$runtime_secrets/c6_client_id_txt"
    export C6_CLIENT_SECRET_FILE="$runtime_secrets/c6_client_secret_txt"
    export C6_PIX_KEY_FILE="$runtime_secrets/c6_pix_key_txt"
    export C6_CERT_PATH="$runtime_secrets/c6_certificate_crt"
    export C6_CERT_KEY_PATH="$runtime_secrets/c6_certificate_key"

    if [ -r /run/c6-source-secrets/c6-certificate-password.txt ]; then
        install -m 0400 -o www-data -g www-data \
            /run/c6-source-secrets/c6-certificate-password.txt \
            "$runtime_secrets/c6_certificate_password_txt"
        export C6_CERT_PASSWORD_FILE="$runtime_secrets/c6_certificate_password_txt"
    fi
fi

for directory in /var/www/html/storage/cache /var/www/html/storage/logs; do
    mkdir -p "$directory"
    chown www-data:www-data "$directory"
    chmod 0700 "$directory"
done

exec docker-php-entrypoint "$@"
