#!/bin/sh
set -eu

usage() {
    printf 'Использование: sh start.sh [--mailpit | --gmail]\n'
    printf 'Без ключа или с --mailpit письма идут в Mailpit. С --gmail письма отправляются через Gmail.\n'
}

if [ "$#" -gt 1 ]; then
    usage >&2
    exit 2
fi

case "${1:---mailpit}" in
    --mailpit)
        mode=mailpit
        export SMTP_HOST=mailpit SMTP_PORT=1025 SMTP_USER= SMTP_PASSWORD=
        ;;
    --gmail)
        mode=gmail
        export SMTP_HOST=smtp.gmail.com SMTP_PORT=587
        if ! docker compose config | awk '
            /^[[:space:]]+SMTP_(USER|PASSWORD):/ {
                key = $1
                sub(/^[[:space:]]+[^:]+:[[:space:]]*/, "")
                if ($0 == "" || $0 == "\"\"" || $0 == "null") next
                if (key == "SMTP_USER:") user = 1
                if (key == "SMTP_PASSWORD:") password = 1
            }
            END { exit !(user && password) }
        '; then
            printf 'Для --gmail заполните SMTP_USER и SMTP_PASSWORD в .env.\n' >&2
            exit 1
        fi
        ;;
    --help|-h)
        usage
        exit 0
        ;;
    *)
        usage >&2
        exit 2
        ;;
esac

docker compose up -d --build
url=$(docker compose exec -T ojs printenv OJS_BASE_URL)
printf 'Ожидаем ответа OJS'
attempt=0
while [ "$attempt" -lt 180 ]; do
    if curl --noproxy '*' --silent --fail --location --max-time 4 --output /dev/null "${url%/}/"; then
        printf '\n\nOJS готов → %s\n' "$url"
        if [ "$mode" = mailpit ]; then
            printf 'Mailpit → http://%s\n' "$(docker compose port mailpit 8025)"
        else
            printf 'Почта → Gmail SMTP (реальная отправка)\n'
        fi
        exit 0
    fi
    printf '.'
    attempt=$((attempt + 1))
    sleep 2
done
printf '\nСайт пока не ответил. Посмотрите журнал: docker compose logs --tail=80 ojs db\n' >&2
exit 1
