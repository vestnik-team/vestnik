#!/bin/sh
set -eu
cd "$(dirname "$0")"

if [ "$#" -ne 0 ]; then
    echo 'Использование: sh start.sh' >&2
    exit 2
fi

(
    cd seed
    if command -v sha256sum >/dev/null; then
        sha256sum -c SHA256SUMS
    else
        shasum -a 256 -c SHA256SUMS
    fi
)

# Git leaves the development .env in place when switching from main.
env_file=.env
if [ -f release/.env ] || { [ -f .env ] && grep -q '^OJS_BASE_URL=' .env && ! grep -q '^OJS_TEST_PASSWORD=' .env; }; then
    env_file=release/.env
    mkdir -p release
fi

if [ ! -e "$env_file" ]; then
    umask 077
    tmp=$(mktemp "$env_file.tmp.XXXXXX")
    trap 'rm -f "$tmp"' EXIT
    while IFS= read -r line; do
        case "$line" in
            *_PASSWORD=) line="$line$(openssl rand -hex 16)" ;;
        esac
        printf '%s\n' "$line"
    done < .env.example > "$tmp"
    ln "$tmp" "$env_file"
fi
printf 'Настройки и пароли релиза → %s\n' "$env_file"

if [ -z "${OJS_TEST_PASSWORD:-}" ] && ! grep -Eq '^[[:space:]]*OJS_TEST_PASSWORD[[:space:]]*=[[:space:]]*[^[:space:]#]' "$env_file"; then
    printf 'Заполните OJS_TEST_PASSWORD в %s перед запуском.\n' "$env_file" >&2
    exit 1
fi

docker compose --env-file "$env_file" up -d --build --wait --wait-timeout 420
url=$(docker compose --env-file "$env_file" exec -T ojs printenv OJS_BASE_URL)
curl --noproxy '*' -fsSL --max-time 30 -b currentLocale=ru -o /dev/null "$url/vestnik-it/ru"
printf '\nЖурнал → %s/vestnik-it/ru\n' "$url"
printf 'Почта → http://%s\n' "$(docker compose --env-file "$env_file" port mailpit 8025)"
