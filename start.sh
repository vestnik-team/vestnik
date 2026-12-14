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

if [ ! -e .env ]; then
    umask 077
    tmp=$(mktemp .env.tmp.XXXXXX)
    trap 'rm -f "$tmp"' EXIT
    while IFS= read -r line; do
        case "$line" in
            *_PASSWORD=) line="$line$(openssl rand -hex 16)" ;;
        esac
        printf '%s\n' "$line"
    done < .env.example > "$tmp"
    ln "$tmp" .env
    echo 'Пароли сохранены в .env'
fi

docker compose up -d --build --wait --wait-timeout 420
url=$(docker compose exec -T ojs printenv OJS_BASE_URL)
curl --noproxy '*' -fsSL --max-time 30 -b currentLocale=ru -o /dev/null "$url/vestnik-it/ru"
printf '\nЖурнал → %s/vestnik-it/ru\n' "$url"
printf 'Почта → http://%s\n' "$(docker compose port mailpit 8025)"
