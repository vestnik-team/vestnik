#!/bin/sh
set -eu

fail() {
    printf '%s\n' "$1" >&2
    exit 1
}

install_dependencies() (
    cd "$1"
    [ -f composer.json ] || {
        [ ! -e composer.lock ] || fail "Missing composer.json in $1"
        return
    }
    [ -f composer.lock ] || fail "Missing composer.lock in $1"

    uid=$(stat -c %u .)
    gid=$(stat -c %g .)
    COMPOSER_HOME=$(mktemp -d)
    export COMPOSER_HOME COMPOSER_ALLOW_SUPERUSER=1
    trap 'rm -rf "$COMPOSER_HOME"' EXIT
    chown "$uid:$gid" "$COMPOSER_HOME"
    setpriv --reuid "$uid" --regid "$gid" --clear-groups \
        composer install --no-dev --no-interaction --prefer-dist
    composer check-platform-reqs --no-dev
)

set --
while IFS= read -r plugin || [ -n "$plugin" ]; do
    case "$plugin" in ''|\#*) continue ;; esac
    set -- "$@" "$plugin"
done < /opt/vestnik/docker/plugins.list

cd /var/www/html

for plugin do
    case "$plugin" in
        /*|*/|*/*/*|*[!a-zA-Z0-9/]*) fail "Invalid OJS plugin path: $plugin" ;;
        */*) ;;
        *) fail "Expected category/directory for OJS plugin: $plugin" ;;
    esac

    source="/opt/vestnik/plugins/$plugin"
    target="plugins/$plugin"
    [ -d "plugins/${plugin%/*}" ] || fail "Unknown OJS plugin category: ${plugin%/*}"
    [ -r "$source/version.xml" ] || fail "Missing plugin descriptor: $source/version.xml"
    install_dependencies "$source"

    if [ -L "$target" ]; then
        [ "$(readlink "$target")" = "$source" ] || fail "OJS plugin path already in use: $target"
        continue
    fi

    # A previous Compose bind mount may have left an empty mount point.
    if [ -e "$target" ]; then
        rmdir "$target" 2>/dev/null || fail "OJS plugin path already in use: $target"
    fi
    ln -s "$source" "$target"
done

test -f config.inc.php || cp config.TEMPLATE.inc.php config.inc.php
chown www-data:www-data /var/www/files config.inc.php
chmod 600 config.inc.php
VESTNIK_PLUGINS="$*" su -s /bin/sh -c 'php /opt/vestnik/docker/bootstrap.php' www-data

install -m 0644 /opt/vestnik/docker/ojs-scheduler.cron /etc/cron.d/vestnik-ojs-scheduler
touch /var/log/vestnik-scheduler.log
chown www-data:www-data /var/log/vestnik-scheduler.log
/usr/sbin/cron

# Use file locks when running the image under AMD64 emulation.
printf '%s\n' 'Mutex fcntl:/var/lock/apache2 default' > /etc/apache2/conf-enabled/vestnik-local.conf
exec /usr/local/bin/pkp-start
