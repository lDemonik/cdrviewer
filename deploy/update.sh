#!/usr/bin/env bash
# Applies a CDRViewer code archive over an existing installation.
# Usage: sudo bash update.sh <archive.tar.gz> [app_dir]
# Works with flat archives and with GitHub main archives (cdrviewer-main/ inside).
# Keeps: data/ (and data_dir from config.php), /etc/cdrviewer/config.php,
#        /etc/asterisk/* and all web-server configs untouched.
# Use only trusted release archives: this script runs as root and applies files from the archive.
set -euo pipefail

ARCHIVE="${1:-}"
APP_DIR="${2:-/var/www/cdrviewer}"
CONFIG=/etc/cdrviewer/config.php

if [[ -z "$ARCHIVE" || ! -f "$ARCHIVE" ]]; then
    echo "Использование: sudo bash $0 <archive.tar.gz> [каталог, по умолчанию /var/www/cdrviewer]" >&2
    exit 2
fi
if [[ $(id -u) -ne 0 ]]; then
    echo "Запустите от root: sudo bash $0 $*" >&2
    exit 2
fi

WEB_USER=$(id -un www-data 2>/dev/null || echo www-data)
WEB_GROUP=$(id -gn "$WEB_USER" 2>/dev/null || echo "$WEB_USER")
BACKUP_DIR=/root/cdr-backups
TS=$(date +%Y%m%d-%H%M%S)
STAGE=$(mktemp -d)
trap 'rm -rf "$STAGE"' EXIT

echo "== Проверка архива"
echo "  ВНИМАНИЕ: используйте только доверенный архив релиза — скрипт запускается от root."
tar -xzf "$ARCHIVE" -C "$STAGE"
SRC="$STAGE"
if [[ ! -f "$SRC/public/index.php" ]]; then
    shopt -s nullglob
    roots=("$SRC"/*/public/index.php)
    shopt -u nullglob
    if [[ ${#roots[@]} -eq 1 ]]; then
        SRC=$(dirname "$(dirname "${roots[0]}")")
    fi
fi
[[ -f "$SRC/public/index.php" && -f "$SRC/src/cdr.php" ]] || {
    echo "Архив не похож на CDRViewer: нет public/index.php или src/cdr.php" >&2
    exit 2
}
echo "  OK: $SRC/public/index.php, $SRC/src/cdr.php"

echo "== Синтаксис PHP в архиве (до применения)"
if command -v php >/dev/null 2>&1; then
    for f in "$SRC"/src/*.php "$SRC"/public/*.php "$SRC"/deploy/*.php; do
        [[ -f "$f" ]] || continue
        php -l "$f" >/dev/null || { echo "Ошибка синтаксиса в архиве: $f" >&2; exit 1; }
    done
    echo "  OK"
else
    echo "  PHP CLI не найден — пропущено"
fi

echo "== Проверка каталога сайта: $APP_DIR"
if [[ -d "$APP_DIR" ]]; then
    if [[ ! -f "$APP_DIR/public/index.php" || ! -f "$APP_DIR/src/cdr.php" ]]; then
        echo "Каталог $APP_DIR не похож на установленный CDRViewer, обновление остановлено" >&2
        exit 2
    fi
    install -d -m 700 "$BACKUP_DIR"
    BACKUP="$BACKUP_DIR/cdrviewer-before-update-$TS.tar.gz"
    if ! tar -czf "$BACKUP" -C "$(dirname "$APP_DIR")" "$(basename "$APP_DIR")" || ! tar -tzf "$BACKUP" >/dev/null 2>&1; then
        echo "Не удалось создать или проверить бэкап $BACKUP — обновление остановлено, файлы не изменены" >&2
        exit 1
    fi
    echo "  бэкап кода и данных: $BACKUP"
else
    echo "  каталог $APP_DIR будет создан (новый каталог)"
fi

DATA_DIR=""
if [[ -f "$CONFIG" ]] && command -v php >/dev/null 2>&1; then
    DATA_DIR=$(php -r '$c = @require $argv[1]; echo is_array($c) && !empty($c["data_dir"]) && is_string($c["data_dir"]) ? $c["data_dir"] : "";' "$CONFIG" 2>/dev/null || true)
fi
DATA_DIR=${DATA_DIR:-$APP_DIR/data}
[[ $DATA_DIR == / ]] || DATA_DIR=${DATA_DIR%/}
echo "  каталог данных (не трогаем): $DATA_DIR"

echo "== Копирование файлов"
install -d -m 755 "$APP_DIR"
tar -C "$SRC" --exclude=./data --exclude=./.git --exclude=./node_modules --exclude=./docs --exclude=./screenshots -cf - . \
    | tar -C "$APP_DIR" -xf -

echo "== Права (data не меняем)"
find "$APP_DIR" \( -path "$APP_DIR/data" -o -path "$DATA_DIR" \) -prune -o -type d -exec chmod 755 {} +
find "$APP_DIR" \( -path "$APP_DIR/data" -o -path "$DATA_DIR" \) -prune -o -type f -exec chmod 644 {} +
find "$APP_DIR" \( -path "$APP_DIR/data" -o -path "$DATA_DIR" \) -prune -o -exec chown root:root {} +
if [[ -d "$DATA_DIR" ]]; then
    echo "  $DATA_DIR: владелец $(stat -c '%U:%G %a' "$DATA_DIR") (оставлен как был)"
fi

echo "== Синтаксис PHP после применения"
if command -v php >/dev/null 2>&1; then
    for f in "$APP_DIR"/src/*.php "$APP_DIR"/public/*.php "$APP_DIR"/deploy/*.php; do
        [[ -f "$f" ]] || continue
        php -l "$f" >/dev/null || { echo "Ошибка синтаксиса: $f" >&2; exit 1; }
    done
    echo "  OK"
else
    echo "  PHP CLI не найден — пропущено"
fi

echo "== Перезагрузка PHP-FPM"
systemctl reload php8.3-fpm 2>/dev/null || systemctl reload php-fpm 2>/dev/null || \
    systemctl reload php8.2-fpm 2>/dev/null || systemctl reload php8.1-fpm 2>/dev/null || \
    echo "  PHP-FPM не перезагружен (проверьте вручную, если включён opcache)"

APP_VER=$(tr -d '\r\n' < "$APP_DIR/VERSION" 2>/dev/null || true)
CSS_VER=$(grep -o 'styles\.css?v=[0-9-]*' "$APP_DIR/resources/dashboard.html" 2>/dev/null | head -n1 | cut -d= -f2 || true)
JS_VER=$(grep -o 'app\.js?v=[0-9-]*' "$APP_DIR/resources/dashboard.html" 2>/dev/null | head -n1 | cut -d= -f2 || true)
echo "== Проверка версий в файлах"
echo "  версия приложения: ${APP_VER:-не найдена}"
if [[ -n "$CSS_VER" && -n "$JS_VER" ]]; then
    echo "  OK: CSS $CSS_VER, JS $JS_VER"
else
    echo "  ВНИМАНИЕ: не удалось прочитать версии ассетов из dashboard.html" >&2
fi

echo "== Проверка HTTP (новая версия на сайте)"
FOUND=0
for host in "$(hostname -I 2>/dev/null | awk '{print $1}')" "$(hostname -f 2>/dev/null || hostname)" "127.0.0.1"; do
    [[ -n "$host" ]] || continue
    page=$(curl -fsS --max-time 5 "http://$host/" 2>/dev/null || true)
    if [[ -n "$CSS_VER" ]] && printf '%s' "$page" | grep -q "styles.css?v=$CSS_VER" \
       && { [[ -z "$APP_VER" ]] || printf '%s' "$page" | grep -q "id=\"app-version\">$APP_VER<"; }; then
        echo "  OK: http://$host/ отдаёт версию ${APP_VER:-$CSS_VER}"
        FOUND=1
        break
    fi
done
if [[ $FOUND == 0 ]]; then
    echo "  HTTP-проверка не нашла новый dashboard (возможно, сайт слушает другой Host/порт). Проверьте в браузере с Ctrl+F5."
fi

echo "== Готово: код обновлён; config.php, data/ и /etc/asterisk/* не менялись"
echo "   Откройте сайт и нажмите Ctrl+F5."
