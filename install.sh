#!/usr/bin/env bash
# CDRViewer: minimal install for an Asterisk host that already writes CDR/CEL.
# The script only places the site, its config and a web-server vhost.
# It does not change Asterisk, does not create database tables and does not
# grant database rights: it writes ready-to-paste files under /etc/cdrviewer.
# AMI is optional and uses one local user (localhost only) for live queues,
# pause and listening; the same secret is written to config.php and
# /etc/cdrviewer/manager_cdrviewer.conf.
#
#   sudo bash install.sh                  # asks a few questions
#   sudo bash install.sh --dry-run        # prints everything, changes nothing
#   sudo bash install.sh --check          # checks only, changes nothing
#   sudo bash install.sh --host=cdr.example --port=8080 --recordings=/var/spool/asterisk/monitor
#
# Every option: bash install.sh --help
set -euo pipefail

APP_SRC=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
APP_DIR=/var/www/cdrviewer
CONFIG_DIR=/etc/cdrviewer
CONFIG=$CONFIG_DIR/config.php
DATA_DIR=/var/lib/cdrviewer
BACKUP_DIR=/var/backups/cdrviewer
BACKUP_KEEP=10
SERVER_NAME=$(hostname -f 2>/dev/null || hostname)
ALLOW=""
DB_HOST=127.0.0.1
DB_PORT=3306
DB_PORT_SET=0
DB_SOCKET=""
DB_SOCKET_SET=0
DB_NAME=""
DB_NAME_SET=0
DB_SOURCE=""
DB_USER=cdrviewer
DB_USER_SET=0
DB_PASS=""
DB_PASS_SET=0
DB_HOST_SET=0
AMI_HOST=127.0.0.1
AMI_HOST_SET=0
AMI_PORT=5038
AMI_PORT_SET=0
AMI_USER=cdrviewer
AMI_USER_SET=0
AMI_SECRET=""
AMI_SECRET_SET=0
CONTROL_USER=""
CONTROL_SECRET=""
MONITOR_USER=""
MONITOR_SECRET=""
RECORDINGS=/rec
RECORDINGS_SET=0
DATA_DIR_SET=0
BACKUP_DIR_SET=0
PORT=80
PORT_SET=0
CHECK_ONLY=0
CHECK_URL=""
REWRITE_CONFIG=0
REWRITE_CONFIG_FLAG=0
EXISTING_CONFIG=0
EXISTING_CONFIG_ERROR=""
IS_FREEPBX=0
DRY_RUN=0
ASSUME_YES=0
OPT_WEB_USER=""
LEGACY_DATA_DIR=0
WEB_CONFIG_FAILED=0
CONFIG_CONFLICT=0
VHOST_PROPOSAL=""
CONFIG_DIR_CREATED=0
DATA_DIR_CREATED=0

site_url() {
    local host=${1:-$SERVER_NAME} port=${2:-$PORT}
    if [[ $port == 80 ]]; then
        printf 'http://%s/' "$host"
    else
        printf 'http://%s:%s/' "$host" "$port"
    fi
}

usage() {
    sed -n '2,12p' "$0" | sed 's/^# \{0,1\}//'
    echo
    echo "Опции:"
    echo "  --host=ИМЯ        имя сайта, по умолчанию $(hostname -f 2>/dev/null || hostname)"
    echo "  --port=ПОРТ       порт сайта, по умолчанию 80 (на FreePBX — 8080)"
    echo "  --allow=CIDR      разрешить сеть, например 192.0.2.0/24; пусто — без ограничений"
    echo "  --dir=ПУТЬ        каталог кода, по умолчанию /var/www/cdrviewer"
    echo "  --data-dir=ПУТЬ   каталог данных приложения, по умолчанию /var/lib/cdrviewer"
    echo "  --backup-dir=ПУТЬ каталог серверных резервных копий, по умолчанию /var/backups/cdrviewer"
    echo "  --db-host=ХОСТ    сервер MySQL/MariaDB, по умолчанию 127.0.0.1"
    echo "  --db-port=ПОРТ    порт MySQL/MariaDB, по умолчанию 3306"
    echo "  --db-socket=ПУТЬ  UNIX-сокет MySQL/MariaDB (если задан — вместо host/port)"
    echo "  --db-name=ИМЯ     база CDR; по умолчанию определяется из res_odbc.conf/odbc.ini или config.php"
    echo "  --db-user=ИМЯ     пользователь приложения, по умолчанию cdrviewer"
    echo "  --db-pass=ПАРОЛЬ  пароль приложения; пусто — сгенерировать"
    echo "  --ami-host=ХОСТ   AMI, по умолчанию 127.0.0.1"
    echo "  --ami-port=ПОРТ   AMI, по умолчанию 5038"
    echo "  --ami-user=ИМЯ    один локальный AMI-пользователь, по умолчанию cdrviewer"
    echo "  --ami-secret=ПАРОЛЬ пароль AMI; пусто — сгенерировать"
    echo "                   (одному пользователю выдаются права на очередь, паузу и ChanSpy)"
    echo "  --recordings=ПУТЬ каталог записей, по умолчанию /rec (FreePBX: /var/spool/asterisk/monitor); пусто — без аудио"
    echo "  --rewrite-config  перезаписать существующий config.php (с бэкапом); по умолчанию сохраняется"
    echo "  --check           только проверить готовность шагов (probe.sh и check.php), ничего не менять"
    echo "  --url=URL         адрес сайта для --check (передаётся в check.php --url)"
    echo "  --yes             не задавать вопросов, брать значения по умолчанию"
    echo "  --dry-run         показать план и файлы, ничего не записывать"
}

for arg in "$@"; do
    case $arg in
        -h | --help) usage; exit 0 ;;
        --dry-run) DRY_RUN=1 ;;
        --check) CHECK_ONLY=1 ;;
        --yes | -y) ASSUME_YES=1 ;;
        --host=*) SERVER_NAME=${arg#*=} ;;
        --port=*) PORT=${arg#*=}; PORT_SET=1 ;;
        --url=*) CHECK_URL=${arg#*=} ;;
        --allow=*) ALLOW=${arg#*=} ;;
        --dir=*) APP_DIR=${arg#*=} ;;
        --data-dir=*) DATA_DIR=${arg#*=}; DATA_DIR_SET=1 ;;
        --backup-dir=*) BACKUP_DIR=${arg#*=}; BACKUP_DIR_SET=1 ;;
        --db-host=*) DB_HOST=${arg#*=}; DB_HOST_SET=1 ;;
        --db-port=*) DB_PORT=${arg#*=}; DB_PORT_SET=1 ;;
        --db-socket=*) DB_SOCKET=${arg#*=}; DB_SOCKET_SET=1 ;;
        --db-name=*) DB_NAME=${arg#*=}; DB_NAME_SET=1 ;;
        --db-user=*) DB_USER=${arg#*=}; DB_USER_SET=1 ;;
        --db-pass=*) DB_PASS=${arg#*=}; DB_PASS_SET=1 ;;
        --ami-host=*) AMI_HOST=${arg#*=}; AMI_HOST_SET=1 ;;
        --ami-port=*) AMI_PORT=${arg#*=}; AMI_PORT_SET=1 ;;
        --ami-user=*) AMI_USER=${arg#*=}; AMI_USER_SET=1 ;;
        --ami-secret=*) AMI_SECRET=${arg#*=}; AMI_SECRET_SET=1 ;;
        --rewrite-config) REWRITE_CONFIG_FLAG=1 ;;
        --control-secret=* | --monitor-secret=* | --monitor-user=*)
            echo "Опция ${arg%%=*} устарела: теперь используется один AMI-пользователь (AMI-права объединены)." >&2
            ;;
        --recordings=*) RECORDINGS=${arg#*=}; RECORDINGS_SET=1 ;;
        *) echo "Неизвестная опция: $arg (см. --help)" >&2; exit 2 ;;
    esac
done
# Canonical spelling for find -path comparisons: collapse //, drop /./ and trailing slashes.
normalize_path() {
    local path=$1
    [[ $path == /* ]] || { printf '%s' "$path"; return; }
    local IFS=/
    local -a parts
    read -ra parts <<< "$path"
    local result="" part
    for part in "${parts[@]}"; do
        [[ -z $part || $part == . ]] && continue
        result+="/$part"
    done
    printf '%s' "${result:-/}"
}
paths_overlap() {
    local a=${1%/} b=${2%/}
    [[ -n $a && -n $b ]] || return 1
    [[ $a == "$b" || $a == "$b/"* || $b == "$a/"* ]]
}
has_symlink_component() {
    local path=$1 current="" part
    local -a parts
    local IFS=/
    read -ra parts <<< "$path"
    for part in "${parts[@]}"; do
        [[ -z $part ]] && continue
        current+="/$part"
        [[ -L $current ]] && return 0
    done
    return 1
}
APP_DIR=$(normalize_path "$APP_DIR")
DATA_DIR=$(normalize_path "$DATA_DIR")
BACKUP_DIR=$(normalize_path "$BACKUP_DIR")

if [[ -f /etc/freepbx.conf ]] || command -v fwconsole >/dev/null 2>&1; then
    IS_FREEPBX=1
fi
if [[ $IS_FREEPBX == 1 ]]; then
    [[ $RECORDINGS_SET == 1 ]] || RECORDINGS=/var/spool/asterisk/monitor
    [[ $PORT_SET == 1 ]] || PORT=8080
fi

say() { printf '%s\n' "$*"; }
step() { printf '\n== %s\n' "$*"; }
die() { printf 'Ошибка: %s\n' "$*" >&2; exit 1; }
ok() { printf '  OK    %s\n' "$*"; }
info() { printf '  INFO  %s\n' "$*"; }
warn() { printf '  WARN  %s\n' "$*"; }
bad() { printf '  FAIL  %s\n' "$*"; }

detect_web_server() {
    local server=""
    if command -v systemctl >/dev/null 2>&1; then
        if systemctl is-active --quiet nginx 2>/dev/null; then
            server=nginx
        elif systemctl is-active --quiet apache2 2>/dev/null; then
            server=apache2
        elif systemctl is-active --quiet httpd 2>/dev/null; then
            server=httpd
        fi
    fi
    if [[ -z $server ]]; then
        if [[ -d /etc/nginx/sites-available || -d /etc/nginx/conf.d ]]; then
            server=nginx
        elif [[ -d /etc/apache2/sites-available ]]; then
            server=apache2
        elif [[ -d /etc/httpd/conf.d ]]; then
            server=httpd
        fi
    fi
    printf '%s' "$server"
}

detect_web_user() {
    local server=${1:-}
    local user=""
    if [[ $server == nginx ]]; then
        if [[ -f /etc/nginx/nginx.conf ]]; then
            user=$(awk '/^[[:space:]]*user[[:space:]]+/{print $2; exit}' /etc/nginx/nginx.conf 2>/dev/null | tr -d ';' || true)
        fi
        if [[ -z $user || $user == UNKNOWN ]] || ! id -u "$user" >/dev/null 2>&1; then
            for candidate in nginx www-data apache; do
                id -u "$candidate" >/dev/null 2>&1 && { user=$candidate; break; }
            done
        fi
    elif [[ ${server:-} == apache2 ]]; then
        if [[ -f /etc/apache2/envvars ]]; then
            user=$(awk -F= '/APACHE_RUN_USER/ {gsub(/[[:space:]]/, "", $2); print $2; exit}' /etc/apache2/envvars 2>/dev/null || true)
        fi
    elif [[ ${server:-} == httpd ]]; then
        if [[ -f /etc/httpd/conf/httpd.conf ]]; then
            user=$(awk '/^[[:space:]]*User[[:space:]]/{print $2; exit}' /etc/httpd/conf/httpd.conf 2>/dev/null || true)
        fi
    fi
    if [[ -z $user ]] || ! id -u "$user" >/dev/null 2>&1; then
        if [[ -f /etc/httpd/conf/httpd.conf ]]; then
            user=$(awk '/^[[:space:]]*User[[:space:]]/{print $2; exit}' /etc/httpd/conf/httpd.conf 2>/dev/null || true)
        fi
    fi
    if [[ -z $user || $user == UNKNOWN ]] || ! id -u "$user" >/dev/null 2>&1; then
        if [[ -f /etc/apache2/envvars ]]; then
            user=$(awk -F= '/APACHE_RUN_USER/ {gsub(/[[:space:]]/, "", $2); print $2; exit}' /etc/apache2/envvars 2>/dev/null || true)
        fi
    fi
    if [[ -z $user ]] || ! id -u "$user" >/dev/null 2>&1; then
        local candidate
        for candidate in www-data nginx apache asterisk; do
            if id -u "$candidate" >/dev/null 2>&1; then
                user=$candidate
                break
            fi
        done
    fi
    printf '%s' "${user:-www-data}"
}

detect_sql_client() {
    if command -v mariadb >/dev/null 2>&1; then
        printf '%s' mariadb
    elif command -v mysql >/dev/null 2>&1; then
        printf '%s' mysql
    else
        printf '%s' ""
    fi
}

detect_sql_admin() {
    local client=$1
    if [[ -z $client ]]; then
        printf '%s' "mysql -uroot -p"
        return
    fi
    if "$client" --batch --skip-column-names -e 'SELECT 1' >/dev/null 2>&1; then
        printf '%s' "$client"
    elif [[ $(id -u) -eq 0 ]]; then
        printf '%s' "$client -uroot -p"
    elif command -v sudo >/dev/null 2>&1; then
        printf '%s' "sudo $client"
    else
        printf '%s' "$client -uroot -p"
    fi
}

detect_asterisk_group() {
    local g=""
    if [[ -e /etc/asterisk/asterisk.conf ]]; then
        g=$(stat -c '%G' /etc/asterisk/asterisk.conf 2>/dev/null || true)
    fi
    if [[ -z $g || $g == UNKNOWN ]] && [[ -e /etc/asterisk ]]; then
        g=$(stat -c '%G' /etc/asterisk 2>/dev/null || true)
    fi
    if [[ -z $g || $g == UNKNOWN ]] || ! getent group "$g" >/dev/null 2>&1; then
        if getent group asterisk >/dev/null 2>&1; then
            g=asterisk
        else
            g=root
        fi
    fi
    printf '%s' "$g"
}

load_existing_config() {
    EX_DB_NAME=""; EX_DB_HOST=""; EX_DB_PORT=""; EX_DB_SOCKET=""; EX_DB_USER=""; EX_DB_PASS=""
    EX_RECORDINGS=""; EX_DATA_DIR=""; EX_BACKUP_DIR=""; EX_BACKUP_KEEP=""
    EX_AMI_HOST=""; EX_AMI_PORT=""; EX_AMI_USER=""; EX_AMI_SECRET=""
    EX_CONTROL_USER=""; EX_CONTROL_SECRET=""; EX_MONITOR_USER=""; EX_MONITOR_SECRET=""
    EX_HAS_AMI=0
AMI_DISABLED=0
    [[ -f $CONFIG ]] || return 0
    EXISTING_CONFIG=1
    if [[ ! -r $CONFIG ]]; then
        EXISTING_CONFIG_ERROR="нет доступа на чтение"
        return 0
    fi
    if ! command -v php >/dev/null 2>&1; then
        EXISTING_CONFIG_ERROR="PHP CLI не найден"
        return 0
    fi
    local syntax output
    if ! syntax=$(php -l "$CONFIG" 2>&1); then
        EXISTING_CONFIG_ERROR="ошибка синтаксиса PHP: $(head -n1 <<<"$syntax")"
        return 0
    fi
    output=$(php -d display_errors=0 -d log_errors=0 -r '
        $path = $argv[1];
        $c = @require $path;
        if (!is_array($c)) { exit(1); }
        $d = is_array($c["db"] ?? null) ? $c["db"] : [];
        $a = is_array($c["ami"] ?? null) ? $c["ami"] : [];
        $vals = [
            "EX_DB_NAME" => (string) ($d["name"] ?? ""),
            "EX_DB_HOST" => (string) ($d["host"] ?? ""),
            "EX_DB_PORT" => (string) ($d["port"] ?? ""),
            "EX_DB_SOCKET" => (string) ($d["socket"] ?? ""),
            "EX_DB_USER" => (string) ($d["user"] ?? ""),
            "EX_DB_PASS" => (string) ($d["password"] ?? ""),
            "EX_RECORDINGS" => (string) ($c["recordings"] ?? ""),
            "EX_DATA_DIR" => (string) ($c["data_dir"] ?? ""),
            "EX_BACKUP_DIR" => (string) ($c["backup_dir"] ?? ""),
            "EX_BACKUP_KEEP" => (string) ($c["backup_keep"] ?? ""),
            "EX_AMI_HOST" => (string) ($a["host"] ?? ""),
            "EX_AMI_PORT" => (string) ($a["port"] ?? ""),
            "EX_AMI_USER" => (string) ($a["username"] ?? ""),
            "EX_AMI_SECRET" => (string) ($a["secret"] ?? ""),
            "EX_CONTROL_USER" => (string) ($a["control_username"] ?? ""),
            "EX_CONTROL_SECRET" => (string) ($a["control_secret"] ?? ""),
            "EX_MONITOR_USER" => (string) ($a["monitor_username"] ?? ""),
            "EX_MONITOR_SECRET" => (string) ($a["monitor_secret"] ?? ""),
            "EX_HAS_AMI" => is_array($c["ami"] ?? null) ? "1" : "0",
        ];
        foreach ($vals as $k => $v) printf("%s=%s\n", $k, escapeshellarg($v));
    ' "$CONFIG" 2>/dev/null) || {
        EXISTING_CONFIG_ERROR="не удалось разобрать config.php"
        return 0
    }
    while IFS= read -r cfg_line; do
        case $cfg_line in
            EX_DB_NAME=*|EX_DB_HOST=*|EX_DB_PORT=*|EX_DB_SOCKET=*|EX_DB_USER=*|EX_DB_PASS=*|EX_RECORDINGS=*|EX_DATA_DIR=*|EX_BACKUP_DIR=*|EX_BACKUP_KEEP=*|EX_AMI_HOST=*|EX_AMI_PORT=*|EX_AMI_USER=*|EX_AMI_SECRET=*|EX_CONTROL_USER=*|EX_CONTROL_SECRET=*|EX_MONITOR_USER=*|EX_MONITOR_SECRET=*|EX_HAS_AMI=*)
                eval "$cfg_line" ;;
        esac
    done <<<"$output"
}

detect_db_name() {
    local odbc_conf ini dsn user pass db host port client found
    odbc_conf=${CDRVIEWER_ODBC_CONF:-/etc/asterisk/res_odbc.conf}
    if [[ ! -r $odbc_conf ]]; then
        return 0
    fi
    local -a bases=("${CDRVIEWER_ODBC_INI:-}" /etc/odbc.ini /etc/asterisk/odbc.ini)
    while IFS=$'\t' read -r dsn user pass; do
        [[ -n $dsn ]] || continue
        db=""; host=""; port=""
        local ini_used=""
        for ini in "${bases[@]}"; do
            [[ -n $ini && -r $ini ]] || continue
            local vals
            vals=$(awk -v want="$dsn" '
                function trim(s) { gsub(/^[ \t\r]+|[ \t\r]+$/, "", s); return s }
                BEGIN { want = tolower(want); inside = 0 }
                /^[ \t]*[;#]/ { next }
                /^[ \t]*\[/ {
                    sec = $0; sub(/^[ \t]*\[/, "", sec); sub(/\].*$/, "", sec)
                    inside = (tolower(trim(sec)) == want); next
                }
                inside && /=/ {
                    line = $0; i = index(line, "=")
                    key = tolower(trim(substr(line, 1, i - 1))); val = trim(substr(line, i + 1))
                    if (key == "server" || key == "host") print "host\t" val
                    else if (key == "database" || key == "db") print "db\t" val
                    else if (key == "port") print "port\t" val
                    else if (key == "username" || key == "user") print "user\t" val
                    else if (key == "password" || key == "pass") print "pass\t" val
                }
            ' "$ini" 2>/dev/null || true)
            [[ -n $vals ]] || continue
            local k v
            while IFS=$'\t' read -r k v; do
                case $k in
                    host) host=$v ;;
                    db) db=$v ;;
                    port) port=$v ;;
                    user) [[ -z $user ]] && user=$v ;;
                    pass) [[ -z $pass ]] && pass=$v ;;
                esac
            done <<<"$vals"
            ini_used=$ini
            break
        done
        if [[ -z $db && -n $user && -n $pass ]]; then
            client=mariadb
            command -v mariadb >/dev/null 2>&1 || client=mysql
            if command -v "$client" >/dev/null 2>&1; then
                local -a base_args=("$client" --batch --skip-column-names -u "$user" -h "${host:-127.0.0.1}")
                [[ -n $port ]] && base_args+=(-P "$port")
                local found_db
                found_db=$(MYSQL_PWD=$pass "${base_args[@]}" -e \
                    "SELECT TABLE_SCHEMA FROM information_schema.TABLES WHERE TABLE_NAME='cdr' AND TABLE_SCHEMA NOT IN ('mysql','information_schema','performance_schema','sys') ORDER BY (TABLE_SCHEMA='asteriskcdrdb') DESC LIMIT 1" \
                    2>/dev/null || true)
                db=$(head -n1 <<<"$found_db" | tr -d '[:space:]')
            fi
        fi
        ODBC_DETECTED_DSN=$dsn
        ODBC_DETECTED_USER=$user
        ODBC_DETECTED_PASS=$pass
        ODBC_DETECTED_HOST=${host:-127.0.0.1}
        ODBC_DETECTED_PORT=$port
        if [[ -n $db ]]; then
            DB_NAME=$db
            DB_SOURCE="Asterisk ODBC ($odbc_conf, DSN $dsn${ini_used:+, $ini_used})"
            return 0
        fi
        if [[ -n $user || -n $pass ]]; then
            DB_SOURCE="Asterisk ODBC ($odbc_conf, DSN $dsn, но база в odbc.ini не найдена)"
        fi
    done < <(awk '
        function trim(s) { gsub(/^[ \t\r]+|[ \t\r]+$/, "", s); return s }
        /^[ \t]*[;#]/ { next }
        /^[ \t]*\[/ {
            if (dsn != "") print dsn "\t" user "\t" pass
            dsn = ""; user = ""; pass = ""; next
        }
        /^[ \t]*$/ { next }
        {
            line = $0
            if (index(line, "=>") > 0) {
                i = index(line, "=>"); key = substr(line, 1, i - 1); val = substr(line, i + 2)
            } else if (index(line, "=") > 0) {
                i = index(line, "="); key = substr(line, 1, i - 1); val = substr(line, i + 1)
            } else next
            key = tolower(trim(key)); val = trim(val)
            if (key == "dsn") dsn = val
            else if (key == "username") user = val
            else if (key == "password") pass = val
        }
        END { if (dsn != "") print dsn "\t" user "\t" pass }
    ' "$odbc_conf" 2>/dev/null || true)
}

port_in_use() {
    local port=$1
    if command -v ss >/dev/null 2>&1; then
        ss -lntH 2>/dev/null | awk '{print $4}' | grep -Eq "[:.]${port}\$" && return 0
        return 1
    fi
    if command -v netstat >/dev/null 2>&1; then
        netstat -lnt 2>/dev/null | awk '{print $4}' | grep -Eq "[:.]${port}\$" && return 0
        return 1
    fi
    return 1
}

port_owned_by_cdrviewer() {
    local port=$1 file
    for file in \
        /etc/nginx/sites-enabled/cdrviewer /etc/nginx/sites-enabled/cdrviewer.conf \
        /etc/nginx/conf.d/cdrviewer.conf \
        /etc/apache2/sites-enabled/cdrviewer.conf \
        /etc/httpd/conf.d/cdrviewer.conf; do
        [[ -f $file ]] || continue
        if grep -Fq "root $APP_DIR/public" "$file" 2>/dev/null || \
           { [[ $file == *cdrviewer* ]] && grep -Fq "$APP_DIR/public" "$file" 2>/dev/null; }; then
            if grep -Eq "listen[[:space:]]+([^;]*[[:space:]])?${port}([^0-9]|$)|<VirtualHost \\*:${port}>" "$file" 2>/dev/null; then
                return 0
            fi
        fi
    done
    return 1
}

find_free_port() {
    local port=${1:-8080} max=$(( ${1:-8080} + 99 ))
    while (( port <= max )); do
        if ! port_in_use "$port"; then
            printf '%s' "$port"
            return 0
        fi
        port=$((port + 1))
    done
    return 1
}

BACKUP_TS=$(date +%Y%m%d-%H%M%S)
BACKUP_FILES=()
LAST_BACKUP_PATH=""
backup_file() {
    local file=$1
    [[ -f $file ]] || return 0
    local bak="$file.bak.$BACKUP_TS"
    local n=1
    while [[ -e $bak ]]; do
        bak="$file.bak.$BACKUP_TS-$n"
        n=$((n + 1))
    done
    cp -p "$file" "$bak"
    LAST_BACKUP_PATH=$bak
    BACKUP_FILES+=("$bak")
    return 0
}

ACTIVE_WEB_SERVER=$(detect_web_server)
WEB_USER=${OPT_WEB_USER:-$(detect_web_user "$ACTIVE_WEB_SERVER")}
WEB_GROUP=$(id -gn "$WEB_USER" 2>/dev/null || printf '%s' "$WEB_USER")
SQL_CLIENT=$(detect_sql_client)
SQL_ADMIN=$(detect_sql_admin "$SQL_CLIENT")
ASTERISK_GROUP=$(detect_asterisk_group)

ODBC_DETECTED_DSN=""
ODBC_DETECTED_USER=""
ODBC_DETECTED_PASS=""
ODBC_DETECTED_HOST=""
ODBC_DETECTED_PORT=""
load_existing_config

if [[ $EXISTING_CONFIG == 1 ]]; then
    if [[ -n $EXISTING_CONFIG_ERROR ]]; then
        if [[ $CHECK_ONLY == 1 ]]; then
            EXISTING_CONFIG_ERROR="существующий $CONFIG не читается: $EXISTING_CONFIG_ERROR"
        elif [[ $REWRITE_CONFIG_FLAG == 0 ]]; then
            die "существующий $CONFIG не читается ($EXISTING_CONFIG_ERROR). Ничего не изменено. Сохраните его копию, исправьте или запустите с --rewrite-config (старый файл будет сохранён в .bak)."
        fi
    else
        [[ $DB_NAME_SET == 0 && -n $EX_DB_NAME ]] && { DB_NAME=$EX_DB_NAME; DB_SOURCE="config.php ($CONFIG)"; }
        [[ $DB_HOST_SET == 0 && -n $EX_DB_HOST ]] && DB_HOST=$EX_DB_HOST
        [[ $DB_PORT_SET == 0 && -n $EX_DB_PORT ]] && DB_PORT=$EX_DB_PORT
        [[ $DB_SOCKET_SET == 0 && -n $EX_DB_SOCKET ]] && DB_SOCKET=$EX_DB_SOCKET
        [[ $DB_USER_SET == 0 && -n $EX_DB_USER ]] && DB_USER=$EX_DB_USER
        [[ $DB_PASS_SET == 0 && -n $EX_DB_PASS ]] && DB_PASS=$EX_DB_PASS
        [[ $RECORDINGS_SET == 0 ]] && RECORDINGS=$EX_RECORDINGS
        [[ $DATA_DIR_SET == 0 && -n $EX_DATA_DIR ]] && DATA_DIR=$EX_DATA_DIR
        [[ $BACKUP_DIR_SET == 0 && -n ${EX_BACKUP_DIR:-} ]] && BACKUP_DIR=$EX_BACKUP_DIR
        if [[ ${EX_BACKUP_KEEP:-} =~ ^[0-9]+$ && $EX_BACKUP_KEEP -ge 1 && $EX_BACKUP_KEEP -le 100 ]]; then
            BACKUP_KEEP=$EX_BACKUP_KEEP
        fi
        [[ $AMI_HOST_SET == 0 && -n $EX_AMI_HOST ]] && AMI_HOST=$EX_AMI_HOST
        [[ $AMI_PORT_SET == 0 && -n $EX_AMI_PORT ]] && AMI_PORT=$EX_AMI_PORT
        [[ $AMI_USER_SET == 0 && -n $EX_AMI_USER ]] && AMI_USER=$EX_AMI_USER
        [[ $AMI_SECRET_SET == 0 && -n $EX_AMI_SECRET ]] && AMI_SECRET=$EX_AMI_SECRET
        CONTROL_USER=${CONTROL_USER:-$EX_CONTROL_USER}
        CONTROL_SECRET=${CONTROL_SECRET:-$EX_CONTROL_SECRET}
        MONITOR_USER=${MONITOR_USER:-$EX_MONITOR_USER}
        MONITOR_SECRET=${MONITOR_SECRET:-$EX_MONITOR_SECRET}
        AMI_DISABLED=0
        if [[ ${EX_HAS_AMI:-0} != 1 && $AMI_USER_SET == 0 && $AMI_SECRET_SET == 0 && $AMI_HOST_SET == 0 && $AMI_PORT_SET == 0 ]]; then
            AMI_DISABLED=1
            AMI_USER=""; AMI_SECRET=""; AMI_HOST=""; AMI_PORT=""
        fi
    fi
fi
if [[ $EXISTING_CONFIG == 1 && -z $EXISTING_CONFIG_ERROR && -n ${EX_DATA_DIR:-} ]]; then
    EX_DATA_DIR=$(normalize_path "$EX_DATA_DIR")
fi
if [[ $EXISTING_CONFIG == 1 && -z $EXISTING_CONFIG_ERROR && -n ${EX_BACKUP_DIR:-} ]]; then
    EX_BACKUP_DIR=$(normalize_path "$EX_BACKUP_DIR")
fi
# Older config.php files may have no data_dir. src/auth.php then used <APP_DIR>/data.
# Keep that existing directory instead of silently switching to /var/lib/cdrviewer.
if [[ $EXISTING_CONFIG == 1 && -z $EXISTING_CONFIG_ERROR && $DATA_DIR_SET == 0 && -z ${EX_DATA_DIR:-} && -d $APP_DIR/data ]]; then
    DATA_DIR=$APP_DIR/data
    LEGACY_DATA_DIR=1
fi
DATA_DIR=$(normalize_path "$DATA_DIR")
BACKUP_DIR=$(normalize_path "$BACKUP_DIR")
BASE_DB_NAME=${DB_NAME:-}
BASE_DB_USER=${DB_USER:-}
BASE_DB_PASS=${DB_PASS:-}
BASE_DB_HOST=${DB_HOST:-}
BASE_DB_PORT=${DB_PORT:-}
BASE_DB_SOCKET=${DB_SOCKET:-}
BASE_RECORDINGS=${RECORDINGS:-}
BASE_DATA_DIR=${DATA_DIR:-}
BASE_AMI_HOST=${AMI_HOST:-}
BASE_AMI_PORT=${AMI_PORT:-}
BASE_AMI_USER=${AMI_USER:-}
BASE_AMI_SECRET=${AMI_SECRET:-}

if [[ $DB_NAME_SET == 0 && -z $DB_NAME ]]; then
    detect_db_name
fi
if [[ $DB_NAME_SET == 0 && $DB_HOST_SET == 0 && -n $DB_HOST && $DB_HOST == 127.0.0.1 && -n $ODBC_DETECTED_HOST ]]; then
    DB_HOST=$ODBC_DETECTED_HOST
fi
if [[ $DB_HOST_SET == 0 && $EXISTING_CONFIG == 0 && -n $ODBC_DETECTED_HOST ]]; then
    DB_HOST=$ODBC_DETECTED_HOST
fi
if [[ $DB_PORT_SET == 0 && $EXISTING_CONFIG == 0 && -n $ODBC_DETECTED_PORT ]]; then
    DB_PORT=$ODBC_DETECTED_PORT
fi

# Verify the selected HTTP port before asking or writing anything.
PORT_FREE_SUGGEST=""
if port_in_use "$PORT" && ! port_owned_by_cdrviewer "$PORT"; then
    if PORT_FREE_SUGGEST=$(find_free_port 8080); then
        :
    else
        PORT_FREE_SUGGEST=""
    fi
fi

db_preflight() {
    DB_CHECK_STATE="unverified"
    DB_CHECK_DETAIL=""
    DB_CHECK_TABLES=""
    DB_CHECK_OTHER_SCHEMA=""
    DB_CHECK_OTHER_CDR=""
    [[ -n $DB_NAME ]] || { DB_CHECK_STATE="no_db_name"; return 0; }
    [[ -n $SQL_CLIENT ]] || { DB_CHECK_DETAIL="клиент mysql/mariadb не найден"; return 0; }

    local chosen_label=""
    local -a chosen_cmd=()
    local chosen_pass=""
    local chosen_style=""

    try_credentials() {
        local label=$1 user=$2 pass=$3 host=$4 port=$5 socket=$6 out
        [[ -n $user && -n $pass ]] || return 1
        local -a cmd=("$SQL_CLIENT" --batch --skip-column-names)
        if [[ -n $socket ]]; then
            cmd+=(--socket "$socket")
        else
            cmd+=(-h "$host" -P "$port")
        fi
        cmd+=(-u "$user")
        out=$(MYSQL_PWD=$pass "${cmd[@]}" "$DB_NAME" -e 'SELECT 1' 2>/dev/null || true)
        if [[ $out == 1 ]]; then
            chosen_label=$label
            chosen_cmd=("${cmd[@]}")
            chosen_pass=$pass
            chosen_style="creds"
            return 0
        fi
        return 1
    }

    if [[ $EXISTING_CONFIG == 1 && -n $DB_USER && -n $DB_PASS ]]; then
        try_credentials "config.php ($CONFIG)" "$DB_USER" "$DB_PASS" "$DB_HOST" "$DB_PORT" "$DB_SOCKET" || true
    fi
    if [[ -z $chosen_label && -n ${ODBC_DETECTED_USER:-} && -n ${ODBC_DETECTED_PASS:-} ]]; then
        try_credentials "Asterisk ODBC" "$ODBC_DETECTED_USER" "$ODBC_DETECTED_PASS" \
            "${ODBC_DETECTED_HOST:-127.0.0.1}" "${ODBC_DETECTED_PORT:-3306}" "" || true
    fi
    if [[ -z $chosen_label ]]; then
        local out
        out=$("$SQL_CLIENT" --batch --skip-column-names "$DB_NAME" -e 'SELECT 1' 2>/dev/null || true)
        if [[ $out == 1 ]]; then
            chosen_label="администратор БД (без пароля)"
            chosen_cmd=("$SQL_CLIENT" --batch --skip-column-names)
            chosen_pass=""
            chosen_style="admin"
        fi
    fi

    if [[ -z $chosen_label ]]; then
        if [[ -z ${ODBC_DETECTED_USER:-} && -z ${ODBC_DETECTED_PASS:-} && $EXISTING_CONFIG == 0 ]]; then
            DB_CHECK_DETAIL="не найдены ни config.php, ни логин/пароль в /etc/asterisk/res_odbc.conf"
        elif [[ -z ${ODBC_DETECTED_PASS:-} && $EXISTING_CONFIG == 0 ]]; then
            DB_CHECK_DETAIL="имя базы известно, но в /etc/asterisk/res_odbc.conf нет пароля (или ODBC-пользователь недоступен)"
        else
            DB_CHECK_DETAIL="не удалось подключиться под доступными учётными данными"
        fi
        return 0
    fi

    DB_CHECK_STATE="connected"
    DB_CHECK_DETAIL="$chosen_label"
    local q_out
    q_out=$(if [[ -n $chosen_pass ]]; then
        MYSQL_PWD=$chosen_pass "${chosen_cmd[@]}" "$DB_NAME" -e "SHOW TABLES" 2>/dev/null || true
    else
        "${chosen_cmd[@]}" "$DB_NAME" -e "SHOW TABLES" 2>/dev/null || true
    fi)
    if [[ -z $q_out ]]; then
        # Check whether the database exists at all and where cdr lives.
        local dbs
        if [[ -n $chosen_pass ]]; then
            dbs=$(MYSQL_PWD=$chosen_pass "${chosen_cmd[@]}" -e "SHOW DATABASES" 2>/dev/null || true)
        else
            dbs=$( "${chosen_cmd[@]}" -e "SHOW DATABASES" 2>/dev/null || true)
        fi
        if ! grep -qx "$DB_NAME" <<<"$dbs"; then
            DB_CHECK_STATE="no_database"
        else
            DB_CHECK_STATE="empty_database"
        fi
        if [[ -n $chosen_pass ]]; then
            DB_CHECK_OTHER_CDR=$(MYSQL_PWD=$chosen_pass "${chosen_cmd[@]}" -e \
                "SELECT TABLE_SCHEMA FROM information_schema.TABLES WHERE TABLE_NAME='cdr' AND TABLE_SCHEMA NOT IN ('mysql','information_schema','performance_schema','sys')" \
                2>/dev/null | tr '\n' ' ' || true)
        else
            DB_CHECK_OTHER_CDR=$( "${chosen_cmd[@]}" -e \
                "SELECT TABLE_SCHEMA FROM information_schema.TABLES WHERE TABLE_NAME='cdr' AND TABLE_SCHEMA NOT IN ('mysql','information_schema','performance_schema','sys')" \
                2>/dev/null | tr '\n' ' ' || true)
        fi
        return 0
    fi
    DB_CHECK_TABLES=$(tr '\n' ' ' <<<"$q_out" | tr -s ' ')
    if ! grep -qx 'cdr' <<<"$q_out"; then
        DB_CHECK_STATE="no_cdr"
        if [[ -n $chosen_pass ]]; then
            DB_CHECK_OTHER_CDR=$(MYSQL_PWD=$chosen_pass "${chosen_cmd[@]}" -e \
                "SELECT TABLE_SCHEMA FROM information_schema.TABLES WHERE TABLE_NAME='cdr' AND TABLE_SCHEMA NOT IN ('mysql','information_schema','performance_schema','sys')" \
                2>/dev/null | tr '\n' ' ' || true)
        else
            DB_CHECK_OTHER_CDR=$( "${chosen_cmd[@]}" -e \
                "SELECT TABLE_SCHEMA FROM information_schema.TABLES WHERE TABLE_NAME='cdr' AND TABLE_SCHEMA NOT IN ('mysql','information_schema','performance_schema','sys')" \
                2>/dev/null | tr '\n' ' ' || true)
        fi
    fi
}

print_db_manual_help() {
    cat <<EOF
  Что проверить и указать вручную:
    1) Посмотрите базы и таблицы (как администратор MariaDB/MySQL):
         $SQL_ADMIN -e "SHOW DATABASES;"
         $SQL_ADMIN -e "SHOW TABLES FROM ${DB_NAME:-<имя_базы>};"
    2) Где Asterisk пишет CDR (имя DSN и базы):
         grep -n -E 'dsn|username|password' /etc/asterisk/res_odbc.conf
         grep -n -E 'Database|SERVER|PORT' /etc/odbc.ini /etc/asterisk/odbc.ini 2>/dev/null
         grep -n -E 'connection|table' /etc/asterisk/cdr_adaptive_odbc.conf
    3) Если нужно указать базу явно, запустите установку с:
         sudo bash install.sh --host=<адрес> --db-name=<имя_базы>
       или проверку без изменений:
         sudo CDRVIEWER_DB=<имя_базы> CDRVIEWER_DB_USER=<пользователь> CDRVIEWER_DB_PASS=<пароль> bash deploy/probe.sh
EOF
}

print_db_status() {
    db_preflight
    case $DB_CHECK_STATE in
        connected)
            if [[ " $DB_CHECK_TABLES " != *" cdr "* ]]; then
                warn "база $DB_NAME найдена ($DB_CHECK_DETAIL), но таблицы cdr в ней нет"
                [[ -n $DB_CHECK_OTHER_CDR ]] && warn "таблица cdr найдена в другой базе: $DB_CHECK_OTHER_CDR"
                print_db_manual_help
            else
                ok "база $DB_NAME проверена ($DB_CHECK_DETAIL); таблицы: $DB_CHECK_TABLES"
                [[ " $DB_CHECK_TABLES " == *" cel "* ]] || info "cel не найдена — необязательно: карточка звонка будет без этапов"
                [[ " $DB_CHECK_TABLES " == *" queue_log "* ]] || info "queue_log не найдена — необязательно: только отчёты по очередям"
            fi
            ;;
        no_database)
            warn "база $DB_NAME не найдена или недоступна ($DB_CHECK_DETAIL)"
            [[ -n $DB_CHECK_OTHER_CDR ]] && warn "таблица cdr найдена в другой базе: $DB_CHECK_OTHER_CDR"
            print_db_manual_help
            ;;
        empty_database)
            warn "база $DB_NAME пуста — в ней нет таблицы cdr"
            [[ -n $DB_CHECK_OTHER_CDR ]] && warn "таблица cdr найдена в другой базе: $DB_CHECK_OTHER_CDR"
            print_db_manual_help
            ;;
        no_cdr)
            warn "база $DB_NAME доступна ($DB_CHECK_DETAIL), но таблицы cdr в ней нет"
            [[ -n $DB_CHECK_OTHER_CDR ]] && warn "таблица cdr найдена в другой базе: $DB_CHECK_OTHER_CDR"
            print_db_manual_help
            ;;
        *)
            warn "база CDR не проверена подключением: ${DB_CHECK_DETAIL:-не удалось определить}"
            print_db_manual_help
            ;;
    esac
}

check_mode() {
    local failures=0 probe_rc=0 check_rc=0 rc
    local app=$APP_DIR
    [[ -f $app/deploy/check.php ]] || app=$APP_SRC
    local web_user=$WEB_USER

    step "Режим проверки (--check): ничего не меняется"
    say "  Этот режим = deploy/probe.sh (Asterisk и существующая БД)"
    say "              + deploy/check.php (сайт, PHP, права, AMI, HTTP)."
    say "  До установки сайта достаточно: sudo bash deploy/probe.sh"
    say "  Код:     $app"
    say "  FreePBX: $( [[ $IS_FREEPBX == 1 ]] && echo да || echo нет )"
    say "  Порт:    $PORT"
    say "  AMI:     один локальный пользователь (секция ami в $CONFIG)"
    say "  БД:      только чтение (SELECT) через probe.sh; ничего не создаётся и не меняется"
    if [[ $(id -u) -ne 0 ]]; then
        warn "запуск не от root: часть проверок Asterisk и БД может быть недоступна (sudo bash install.sh --check)"
    fi
    if command -v php >/dev/null 2>&1; then
        local php_ver
        php_ver=$(php -r 'echo PHP_VERSION;' 2>/dev/null || echo '?')
        if php -r 'exit(version_compare(PHP_VERSION, "8.1.0", ">=") ? 0 : 1);' 2>/dev/null; then
            ok "PHP $php_ver"
        else
            bad "PHP $php_ver: нужен 8.1 или новее"
            failures=$((failures + 1))
        fi
        local -a missing=()
        local ext
        for ext in pdo_mysql session json ctype pcre; do
            php -m 2>/dev/null | grep -qw "$ext" || missing+=("$ext")
        done
        if [[ ${#missing[@]} -eq 0 ]]; then
            ok "модули PHP: pdo_mysql, session, json, ctype, pcre"
        else
            bad "нет модулей PHP: ${missing[*]}"
            failures=$((failures + 1))
        fi
    else
        bad "PHP не найден: установите php-fpm, php-cli и php-mysql/php-mysqlnd"
        failures=$((failures + 1))
    fi
    local site_installed=0
    if [[ -f $CONFIG ]]; then
        site_installed=1
        if [[ -n $EXISTING_CONFIG_ERROR ]]; then
            bad "конфигурация $CONFIG не читается: $EXISTING_CONFIG_ERROR"
            failures=$((failures + 1))
        else
            ok "конфигурация $CONFIG"
        fi
    else
        info "сайт ещё не установлен: нет $CONFIG (это нормально до запуска install.sh)"
    fi

    local probe=$app/deploy/probe.sh
    if [[ -f $probe ]]; then
        step "Asterisk и БД: deploy/probe.sh"
        if [[ -n ${CDRVIEWER_DB:-} ]]; then
            bash "$probe" || probe_rc=$?
        elif [[ -n $DB_NAME ]]; then
            CDRVIEWER_DB=$DB_NAME bash "$probe" || probe_rc=$?
        else
            bash "$probe" || probe_rc=$?
        fi
        [[ $probe_rc == 0 ]] || failures=$((failures + 1))
    else
        warn "не найден $probe"
    fi

    local checkphp=$app/deploy/check.php
    if [[ -f $checkphp && $site_installed == 1 ]]; then
        step "Сайт, права и данные: deploy/check.php"
        local -a cmd=(php "$checkphp")
        [[ -n $CHECK_URL ]] && cmd+=(--url="$CHECK_URL")
        if [[ $(id -u) -eq 0 && $web_user != root ]]; then
            runuser -u "$web_user" -- "${cmd[@]}" || check_rc=$?
        else
            "${cmd[@]}" || check_rc=$?
        fi
        [[ $check_rc == 0 ]] || failures=$((failures + 1))
    elif [[ ! -f $checkphp ]]; then
        warn "не найден $checkphp"
    fi

    step "Итог проверки"
    if [[ $site_installed == 0 ]]; then
        if [[ $failures == 0 ]]; then
            ok "сайт ещё не установлен; со станцией всё готово — запустите: sudo bash install.sh --host=... "
        else
            bad "замечаний: $failures — смотрите FAIL/WARN выше и шаги в INSTALL.md"
        fi
    elif [[ $failures == 0 ]]; then
        ok "ошибок нет: шаги готовы, откройте $(site_url)"
    else
        bad "замечаний: $failures — смотрите FAIL/WARN выше и шаги в INSTALL.md"
    fi
    cat <<'NEXT'
Подсказки:
- probe.sh: состояние Asterisk, ODBC/БД, таблицы CDR/CEL/queue_log, AMI, записи.
- check.php: PHP/веб-сервер, config.php, права БД, AMI.
- Пустой cel или queue_log — это опции: журнал работает и без них.
NEXT
    return $(( failures > 0 ? 1 : 0 ))
}

if [[ $CHECK_ONLY == 1 ]]; then
    rc=0
    check_mode || rc=$?
    exit "$rc"
fi

if [[ $DRY_RUN == 0 && $(id -u) -ne 0 ]]; then
    echo "Запустите от root: sudo $0" >&2
    exit 2
fi
[[ -f $APP_SRC/public/index.php && -f $APP_SRC/src/cdr.php ]] || {
    echo "Запустите скрипт из распакованного каталога CDRViewer" >&2
    exit 2
}
for required in src/auth.php src/access.php src/departments.php src/journal_access.php src/call_participants.php src/call_access.php; do
    if [[ ! -f $APP_SRC/$required ]]; then
        echo "Дистрибутив неполный: отсутствует $required" >&2
        exit 2
    fi
done
command -v php >/dev/null 2>&1 || {
    echo "PHP не найден. Установите PHP 8.1+ (FPM и CLI с pdo_mysql):" >&2
    echo "  Debian/Ubuntu: apt install php-fpm php-cli php-mysql" >&2
    echo "  RHEL/Rocky/Alma: dnf install php-fpm php-cli php-mysqlnd" >&2
    exit 2
}
php_version=$(php -r 'echo PHP_VERSION;' 2>/dev/null || echo '?')
if ! php -r 'exit(version_compare(PHP_VERSION, "8.1.0", ">=") ? 0 : 1);' 2>/dev/null; then
    if [[ $DRY_RUN == 1 ]]; then
        warn "PHP $php_version старее 8.1: для работы сайта нужен PHP 8.1+ (FPM и CLI с pdo_mysql)"
    else
        die "PHP $php_version: нужен PHP 8.1 или новее. Установите php-fpm, php-cli и php-mysql/php-mysqlnd"
    fi
fi
missing_php=""
for ext in pdo_mysql session json ctype pcre; do
    php -m 2>/dev/null | grep -qw "$ext" || missing_php+=" $ext"
done
if [[ -n $missing_php ]]; then
    if [[ $DRY_RUN == 1 ]]; then
        warn "в PHP CLI нет модулей:$missing_php (нужен php-mysql/php-mysqlnd и стандартные модули)"
    else
        die "в PHP CLI нет модулей:$missing_php. Установите php-mysql (Debian/Ubuntu) или php-mysqlnd (RHEL/Rocky/Alma) и повторите"
    fi
fi

safe() { [[ $1 =~ ^[A-Za-z0-9._@%+/-]*$ ]]; }
php_escape() { local v=$1; v=${v//\\/\\\\}; v=${v//\'/\\\'}; printf '%s' "$v"; }
sql_escape() { local v=$1; v=${v//\\/\\\\}; v=${v//\'/\'\'}; printf '%s' "$v"; }
secret() {
    if command -v openssl >/dev/null 2>&1; then openssl rand -hex 16; else head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n'; fi
}
ask() {
    local __var=$1 prompt=$2 default=${3:-} value
    if [[ $ASSUME_YES == 1 || ! -t 0 ]]; then
        printf -v "$__var" '%s' "$default"
        return
    fi
    read -r -p "$prompt [$default]: " value || value=""
    printf -v "$__var" '%s' "${value:-$default}"
}

step "Параметры"
if [[ $EXISTING_CONFIG == 1 && -z $EXISTING_CONFIG_ERROR && $REWRITE_CONFIG_FLAG == 0 ]]; then
    info "найден существующий $CONFIG — его значения используются по умолчанию; файл сохранится, если параметры не изменятся"
fi
if [[ $LEGACY_DATA_DIR == 1 ]]; then
    info "в существующем $CONFIG нет data_dir: сохраняется прежний каталог данных $DATA_DIR"
fi
if [[ $IS_FREEPBX == 1 && $PORT_SET == 0 ]]; then
    info "FreePBX: порт сайта по умолчанию 8080 (веб-интерфейс FreePBX занимает 80/443)"
fi
if port_in_use "$PORT" && ! port_owned_by_cdrviewer "$PORT"; then
    if [[ -z $PORT_FREE_SUGGEST ]]; then
        PORT_FREE_SUGGEST=$(find_free_port 8080) || PORT_FREE_SUGGEST=""
    fi
    if [[ -n $PORT_FREE_SUGGEST ]]; then
        info "порт $PORT уже занят службой (веб-сервер/другое приложение); свободен порт $PORT_FREE_SUGGEST"
        if [[ $PORT_SET == 0 ]]; then
            PORT=$PORT_FREE_SUGGEST
        fi
    else
        warn "порт $PORT уже занят; свободный порт в диапазоне 8080–8179 не найден"
    fi
fi
if [[ -z $DB_NAME ]]; then
    warn "база CDR не определена автоматически (нет config.php и в /etc/asterisk/res_odbc.conf + odbc.ini не найдено имя базы)"
    print_db_manual_help
    if [[ $ASSUME_YES == 1 || ! -t 0 ]]; then
        die "укажите имя базы явно: sudo bash install.sh --host=<адрес> --db-name=<имя_базы>"
    fi
fi
ask SERVER_NAME "Имя сайта в браузере" "$SERVER_NAME"
if [[ $PORT == 80 ]]; then
    ask PORT "Порт сайта (80; если занят — например 8080)" "$PORT"
else
    ask PORT "Порт сайта (свободный, например $PORT)" "$PORT"
fi
ask ALLOW "Разрешённая сеть (CIDR, пусто — без ограничений)" "$ALLOW"
ask DB_NAME "База CDR (имя существующей базы)" "$DB_NAME"
ask DB_HOST "Сервер БД" "$DB_HOST"
ask DB_USER "Пользователь БД приложения" "$DB_USER"
ask_secret() {
    local __var=$1 prompt=$2 current=${!1:-} value=""
    if [[ $ASSUME_YES == 1 || ! -t 0 ]]; then
        return
    fi
    read -r -s -p "$prompt [Enter — оставить текущий или сгенерировать]: " value || value=""
    echo
    if [[ -n $value ]]; then
        printf -v "$__var" '%s' "$value"
    fi
}
ask_secret DB_PASS "Пароль БД приложения"
if [[ $AMI_DISABLED == 1 ]]; then
    info "в существующем config.php нет секции ami — AMI остаётся отключённым (файл не перезаписывается)"
else
    ask AMI_USER "Локальный AMI-пользователь (один на очередь, паузу и прослушивание)" "$AMI_USER"
    ask_secret AMI_SECRET "Пароль AMI"
fi
ask RECORDINGS "Каталог записей (пусто — без аудио)" "$RECORDINGS"

[[ -n $DB_NAME ]] || { print_db_manual_help; die "база CDR не указана; укажите --db-name=<имя_базы>"; }
[[ -n $DB_PASS ]] || DB_PASS=$(secret)
if [[ $AMI_DISABLED == 0 && -z $AMI_SECRET ]]; then
    AMI_SECRET=$(secret)
fi
[[ $DB_NAME =~ ^[A-Za-z0-9_]+$ ]] || die "недопустимое имя базы: $DB_NAME (разрешены латиница, цифры и _)"
[[ $DB_USER =~ ^[A-Za-z0-9._-]+$ ]] || die "недопустимое имя пользователя БД: $DB_USER"
[[ $SERVER_NAME =~ ^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$ ]] || die "некорректное имя сайта: $SERVER_NAME (укажите имя или IP без схемы и пути)"
[[ $DB_HOST =~ ^[A-Za-z0-9._:-]+$ ]] || die "некорректный сервер БД: $DB_HOST"
[[ -z $DB_SOCKET || $DB_SOCKET =~ ^/[A-Za-z0-9._/-]+$ ]] || die "некорректный путь сокета БД: $DB_SOCKET"
[[ -z $AMI_HOST || $AMI_HOST =~ ^([A-Za-z0-9._-]+|\[[0-9A-Fa-f:]+\])$ ]] || die "некорректный сервер AMI: $AMI_HOST"
if [[ $AMI_DISABLED == 0 ]]; then
    [[ $AMI_USER =~ ^[A-Za-z0-9._@-]+$ ]] || die "некорректный AMI-пользователь: $AMI_USER"
fi
[[ -z $ALLOW || $ALLOW =~ ^[0-9]{1,3}(\.[0-9]{1,3}){0,3}(/[0-9]{1,2})?$ ]] || die "некорректная сеть --allow: $ALLOW (пример 192.0.2.0/24)"
if [[ $DB_PASS != "${BASE_DB_PASS:-}" ]]; then
    safe "$DB_PASS" || die "недопустимые символы в новом пароле БД (разрешены латиница, цифры, ._@%+/-)"
fi
if [[ $AMI_DISABLED == 0 && $AMI_SECRET != "${BASE_AMI_SECRET:-}" ]]; then
    safe "$AMI_SECRET" || die "недопустимые символы в новом пароле AMI (разрешены латиница, цифры, ._@%+/-)"
fi
[[ -n $DB_PASS && $DB_PASS != *$'\n'* && $DB_PASS != *"'"* && $DB_PASS != *'\\'* ]] || die "пароль БД содержит недопустимые для SQL/PHP символы (перевод строки, кавычку или обратный слеш); задайте новый через --db-pass"
[[ $AMI_DISABLED == 1 || ( -n $AMI_SECRET && $AMI_SECRET != *$'\n'* && $AMI_SECRET != *"'"* && $AMI_SECRET != *'\\'* ) ]] || die "пароль AMI содержит недопустимые символы (перевод строки, кавычку или обратный слеш); задайте новый через --ami-secret"
[[ -z $RECORDINGS || $RECORDINGS =~ ^/[A-Za-z0-9._/-]+$ ]] || die "каталог записей должен быть абсолютным путём без пробелов или пустым: $RECORDINGS"
[[ $APP_DIR =~ ^/[A-Za-z0-9._/-]+$ && $APP_DIR != *"/../"* && $APP_DIR != *"/.." && $APP_DIR != *"/./"* ]] || die "некорректный каталог установки --dir: $APP_DIR"
[[ $DATA_DIR =~ ^/[A-Za-z0-9._/-]+$ && $DATA_DIR != *"/../"* && $DATA_DIR != *"/.." && $DATA_DIR != *"/./"* ]] || die "некорректный каталог данных: $DATA_DIR"
[[ $BACKUP_DIR =~ ^/[A-Za-z0-9._@+/-]+$ && $BACKUP_DIR != *"/../"* && $BACKUP_DIR != *"/.." && $BACKUP_DIR != *"/./"* && $BACKUP_DIR != "/" ]] || die "некорректный каталог резервных копий: $BACKUP_DIR"
[[ $BACKUP_KEEP =~ ^[0-9]+$ && $BACKUP_KEEP -ge 1 && $BACKUP_KEEP -le 100 ]] || die "backup_keep должен быть целым числом от 1 до 100: $BACKUP_KEEP"
if has_symlink_component "$BACKUP_DIR"; then
    die "backup_dir не должен содержать символических ссылок: $BACKUP_DIR"
fi
RECORDINGS_NORM=$(normalize_path "$RECORDINGS")
path_real() {
    if command -v realpath >/dev/null 2>&1; then
        realpath -m -- "$1" 2>/dev/null || printf '%s' "$1"
    else
        printf '%s' "$1"
    fi
}
BACKUP_DIR_REAL=$(path_real "$BACKUP_DIR")
APP_DIR_REAL=$(path_real "$APP_DIR")
DATA_DIR_REAL=$(path_real "$DATA_DIR")
CONFIG_DIR_REAL=$(path_real "$CONFIG_DIR")
RECORDINGS_REAL=""
[[ -n $RECORDINGS_NORM ]] && RECORDINGS_REAL=$(path_real "$RECORDINGS_NORM")
ASTERISK_REAL=$(path_real "/etc/asterisk")
if paths_overlap "$BACKUP_DIR" "$APP_DIR" || paths_overlap "$BACKUP_DIR" "$DATA_DIR" || paths_overlap "$BACKUP_DIR" "$CONFIG_DIR" || paths_overlap "$BACKUP_DIR" "/etc/asterisk" || { [[ -n $RECORDINGS_NORM ]] && paths_overlap "$BACKUP_DIR" "$RECORDINGS_NORM"; } \
    || paths_overlap "$BACKUP_DIR_REAL" "$APP_DIR_REAL" || paths_overlap "$BACKUP_DIR_REAL" "$DATA_DIR_REAL" || paths_overlap "$BACKUP_DIR_REAL" "$CONFIG_DIR_REAL" || paths_overlap "$BACKUP_DIR_REAL" "$ASTERISK_REAL" || { [[ -n $RECORDINGS_REAL ]] && paths_overlap "$BACKUP_DIR_REAL" "$RECORDINGS_REAL"; }; then
    die "backup_dir должен находиться вне каталогов приложения, данных, конфигурации, записей и /etc/asterisk: $BACKUP_DIR"
fi
case "$APP_DIR" in
    /|/bin|/boot|/dev|/etc|/home|/lib|/lib64|/opt|/proc|/root|/run|/sbin|/srv|/sys|/tmp|/usr|/usr/*|/var|/var/lib|/var/www)
        die "небезопасный каталог установки --dir=$APP_DIR; укажите отдельный каталог, например /var/www/cdrviewer" ;;
esac
if [[ -d $APP_DIR && "$APP_DIR" != "$APP_SRC" && -n "$(ls -A "$APP_DIR" 2>/dev/null)" ]]; then
    if [[ ! -f $APP_DIR/public/index.php || ! -f $APP_DIR/src/cdr.php ]]; then
        die "каталог $APP_DIR не пуст и не похож на установленный CDRViewer (нет public/index.php и src/cdr.php); выберите другой --dir"
    fi
fi
[[ $DB_PORT =~ ^[0-9]+$ ]] || die "некорректный порт БД: $DB_PORT"
DB_PORT=$((10#$DB_PORT)); (( DB_PORT >= 1 && DB_PORT <= 65535 )) || die "некорректный порт БД: $DB_PORT"
if [[ $AMI_DISABLED == 0 ]]; then
    [[ $AMI_PORT =~ ^[0-9]+$ ]] || die "некорректный порт AMI: $AMI_PORT"
    AMI_PORT=$((10#$AMI_PORT)); (( AMI_PORT >= 1 && AMI_PORT <= 65535 )) || die "некорректный порт AMI: $AMI_PORT"
fi
[[ $PORT =~ ^[0-9]+$ ]] || die "некорректный порт сайта: $PORT"
PORT=$((10#$PORT)); (( PORT >= 1 && PORT <= 65535 )) || die "некорректный порт сайта: $PORT"
if [[ $IS_FREEPBX == 1 && $PORT == 80 ]]; then
    die "FreePBX: порт 80 занят веб-интерфейсом FreePBX; выберите --port=8080 или другой свободный"
fi
if port_in_use "$PORT" && ! port_owned_by_cdrviewer "$PORT"; then
    if [[ -z $PORT_FREE_SUGGEST ]]; then
        PORT_FREE_SUGGEST=$(find_free_port 8080) || PORT_FREE_SUGGEST=""
    fi
    if [[ $DRY_RUN == 1 ]]; then
        if [[ -n $PORT_FREE_SUGGEST ]]; then
            warn "порт $PORT занят; для установки понадобится свободный, например --port=$PORT_FREE_SUGGEST"
        else
            warn "порт $PORT занят; свободный порт не найден"
        fi
    elif [[ -n $PORT_FREE_SUGGEST ]]; then
        if [[ $PORT_SET == 1 ]]; then
            die "порт $PORT занят другой службой; выберите свободный, например: --port=$PORT_FREE_SUGGEST"
        fi
        info "порт $PORT занят, переключаюсь на свободный порт $PORT_FREE_SUGGEST"
        PORT=$PORT_FREE_SUGGEST
    else
        die "порт $PORT занят другой службой; укажите свободный через --port=ПОРТ"
    fi
fi

# Decide whether the existing config.php can stay untouched.
config_differs_from_base() {
    [[ $EXISTING_CONFIG == 1 && -z $EXISTING_CONFIG_ERROR ]] || return 0
    [[ $DB_NAME == "${EX_DB_NAME:-}" ]] || return 0
    [[ $DB_USER == "${EX_DB_USER:-}" ]] || return 0
    [[ $DB_PASS == "${EX_DB_PASS:-}" ]] || return 0
    [[ $DB_HOST == "${EX_DB_HOST:-127.0.0.1}" ]] || return 0
    [[ $DB_PORT == "${EX_DB_PORT:-3306}" ]] || return 0
    [[ $DB_SOCKET == "${EX_DB_SOCKET:-}" ]] || return 0
    [[ $RECORDINGS == "${EX_RECORDINGS:-}" ]] || return 0
    local expected_data_dir
    if [[ -n ${EX_DATA_DIR:-} ]]; then
        expected_data_dir=$EX_DATA_DIR
    elif [[ $LEGACY_DATA_DIR == 1 ]]; then
        expected_data_dir=$APP_DIR/data
    else
        # Existing config had no data_dir and no legacy store: writing the new path explicitly is a change.
        expected_data_dir=""
    fi
    [[ $DATA_DIR == "$expected_data_dir" ]] || return 0
    local expected_backup_dir=${EX_BACKUP_DIR:-/var/backups/cdrviewer}
    expected_backup_dir=$(normalize_path "$expected_backup_dir")
    [[ $BACKUP_DIR == "$expected_backup_dir" ]] || return 0
    local expected_backup_keep=${EX_BACKUP_KEEP:-10}
    [[ $BACKUP_KEEP == "$expected_backup_keep" ]] || return 0
    if [[ $AMI_DISABLED == 0 ]]; then
        [[ $AMI_HOST == "${EX_AMI_HOST:-127.0.0.1}" ]] || return 0
        [[ $AMI_PORT == "${EX_AMI_PORT:-5038}" ]] || return 0
        [[ $AMI_USER == "${EX_AMI_USER:-}" ]] || return 0
        [[ $AMI_SECRET == "${EX_AMI_SECRET:-}" ]] || return 0
    fi
    return 1
}
if [[ $EXISTING_CONFIG == 1 && -z $EXISTING_CONFIG_ERROR ]]; then
    if [[ $REWRITE_CONFIG_FLAG == 1 ]]; then
        REWRITE_CONFIG=1
    elif config_differs_from_base; then
        if [[ $DRY_RUN == 1 ]]; then
            CONFIG_CONFLICT=1
            REWRITE_CONFIG=0
            warn "параметры отличаются от существующего $CONFIG: файл не будет перезаписан без --rewrite-config"
        else
            die "существующий $CONFIG не будет перезаписан: переданные параметры отличаются от него. Укажите --rewrite-config (с бэкапом) или оставьте прежние значения."
        fi
    else
        REWRITE_CONFIG=0
    fi
else
    REWRITE_CONFIG=1
fi

print_db_status

if [[ $AMI_DISABLED == 0 ]]; then
    :
fi

config_php() {
    local ami_block=""
    local e_db_host e_db_socket e_db_name e_db_user e_db_pass e_recordings e_data_dir e_backup_dir
    local e_ami_host e_ami_user e_ami_secret e_control_user e_control_secret e_monitor_user e_monitor_secret
    local show_db_pass=$DB_PASS show_ami_secret=$AMI_SECRET show_control_secret=${CONTROL_SECRET:-} show_monitor_secret=${MONITOR_SECRET:-}
    if [[ $DRY_RUN == 1 ]]; then
        show_db_pass='<скрыто>'
        show_ami_secret='<скрыто>'
        show_control_secret='<скрыто>'
        show_monitor_secret='<скрыто>'
    fi
    e_db_host=$(php_escape "$DB_HOST"); e_db_socket=$(php_escape "$DB_SOCKET"); e_db_name=$(php_escape "$DB_NAME")
    e_db_user=$(php_escape "$DB_USER"); e_db_pass=$(php_escape "$show_db_pass")
    e_recordings=$(php_escape "$RECORDINGS"); e_data_dir=$(php_escape "$DATA_DIR"); e_backup_dir=$(php_escape "$BACKUP_DIR")
    e_ami_host=$(php_escape "$AMI_HOST"); e_ami_user=$(php_escape "$AMI_USER"); e_ami_secret=$(php_escape "$show_ami_secret")
    e_control_user=$(php_escape "${CONTROL_USER:-}"); e_control_secret=$(php_escape "$show_control_secret")
    e_monitor_user=$(php_escape "${MONITOR_USER:-}"); e_monitor_secret=$(php_escape "$show_monitor_secret")
    if [[ $AMI_DISABLED == 0 ]]; then
        if [[ -n ${CONTROL_USER:-} || -n ${MONITOR_USER:-} ]]; then
            ami_block="    // Совместимость с существующим config.php (раздельные AMI-пользователи).
    'ami' => [
        'host' => '$e_ami_host',
        'port' => $AMI_PORT,
        'username' => '$e_ami_user',
        'secret' => '$e_ami_secret',
        'control_username' => '$e_control_user',
        'control_secret' => '$e_control_secret',
        'monitor_username' => '$e_monitor_user',
        'monitor_secret' => '$e_monitor_secret',
    ],"
        else
            ami_block="    // Один локальный AMI-пользователь: очередь, пауза и прослушивание.
    // Отдельные control_* / monitor_* в config.php необязательны.
    'ami' => [
        'host' => '$e_ami_host',
        'port' => $AMI_PORT,
        'username' => '$e_ami_user',
        'secret' => '$e_ami_secret',
    ],"
        fi
    fi
    cat <<PHP
<?php
declare(strict_types=1);

// Создано install.sh $(date -u +%Y-%m-%dT%H:%M:%SZ). Пароли не храните в Git.
return [
    'db' => [
        'host' => '$e_db_host',
        'port' => $DB_PORT,
        'socket' => '$e_db_socket',
        'name' => '$e_db_name',
        'user' => '$e_db_user',
        'password' => '$e_db_pass',
    ],
    'recordings' => '$e_recordings',
    'data_dir' => '$e_data_dir',
    'backup_dir' => '$e_backup_dir',
    'backup_keep' => $BACKUP_KEEP,
$ami_block
];
PHP
}

db_sql() {
    local q_db_user q_db_pass show_db_pass=$DB_PASS grants_admin=${SQL_ADMIN#sudo }
    if [[ $DRY_RUN == 1 ]]; then
        show_db_pass='<скрыто>'
    fi
    q_db_user=$(sql_escape "$DB_USER")
    q_db_pass=$(sql_escape "$show_db_pass")
    cat <<SQL
-- CDRViewer: только права для пользователя приложения.
-- Этот файл НЕ создаёт базу и таблицы, НЕ меняет схему и НЕ трогает данные
-- существующей станции и пользователя, которым пишет Asterisk.
-- На сервере, где CDR/CEL уже пишутся (обычный случай), модель данных остаётся как есть.
--
-- Выполнять один раз от root (чтобы прочитать файл с правами 640):
--   sudo sh -c '$grants_admin < /etc/cdrviewer/db-grants.sql'
--
-- Создаётся отдельный пользователь '$q_db_user' (localhost и 127.0.0.1)
-- только с чтением cdr/cel/queue_log и обновлением cdr.userfield для комментариев.
-- Таблицы cdr/cel/queue_log базы '$DB_NAME' не изменяются; если какая-то из них
-- ещё не создана, грант на неё не выдаётся (повторите файл, когда таблица появится).
-- Пароль совпадает с /etc/cdrviewer/config.php (раздел db).
-- ВАЖНО: если пользователь '$q_db_user' уже существует, его пароль НЕ меняется.
-- Убедитесь, что пароль в config.php совпадает с существующим, либо выберите
-- другое имя через --db-user=<другое_имя>. Гранты ниже только добавляются.
CREATE USER IF NOT EXISTS '$q_db_user'@'localhost' IDENTIFIED BY '$q_db_pass';
CREATE USER IF NOT EXISTS '$q_db_user'@'127.0.0.1' IDENTIFIED BY '$q_db_pass';
SET @has_cdr = (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$DB_NAME' AND TABLE_NAME = 'cdr');
SET @has_cel = (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$DB_NAME' AND TABLE_NAME = 'cel');
SET @has_queue_log = (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$DB_NAME' AND TABLE_NAME = 'queue_log');
SET @stmt = IF(@has_cdr > 0, 'GRANT SELECT, UPDATE (userfield) ON \`$DB_NAME\`.\`cdr\` TO ''$q_db_user''@''localhost''', 'DO 0');
PREPARE cdrv_stmt FROM @stmt; EXECUTE cdrv_stmt; DEALLOCATE PREPARE cdrv_stmt;
SET @stmt = IF(@has_cdr > 0, 'GRANT SELECT, UPDATE (userfield) ON \`$DB_NAME\`.\`cdr\` TO ''$q_db_user''@''127.0.0.1''', 'DO 0');
PREPARE cdrv_stmt FROM @stmt; EXECUTE cdrv_stmt; DEALLOCATE PREPARE cdrv_stmt;
SET @stmt = IF(@has_cel > 0, 'GRANT SELECT ON \`$DB_NAME\`.\`cel\` TO ''$q_db_user''@''localhost''', 'DO 0');
PREPARE cdrv_stmt FROM @stmt; EXECUTE cdrv_stmt; DEALLOCATE PREPARE cdrv_stmt;
SET @stmt = IF(@has_cel > 0, 'GRANT SELECT ON \`$DB_NAME\`.\`cel\` TO ''$q_db_user''@''127.0.0.1''', 'DO 0');
PREPARE cdrv_stmt FROM @stmt; EXECUTE cdrv_stmt; DEALLOCATE PREPARE cdrv_stmt;
SET @stmt = IF(@has_queue_log > 0, 'GRANT SELECT ON \`$DB_NAME\`.\`queue_log\` TO ''$q_db_user''@''localhost''', 'DO 0');
PREPARE cdrv_stmt FROM @stmt; EXECUTE cdrv_stmt; DEALLOCATE PREPARE cdrv_stmt;
SET @stmt = IF(@has_queue_log > 0, 'GRANT SELECT ON \`$DB_NAME\`.\`queue_log\` TO ''$q_db_user''@''127.0.0.1''', 'DO 0');
PREPARE cdrv_stmt FROM @stmt; EXECUTE cdrv_stmt; DEALLOCATE PREPARE cdrv_stmt;
FLUSH PRIVILEGES;
SQL
}

manager_conf() {
    if [[ $AMI_DISABLED == 1 ]]; then
        cat <<'AMI'
; В существующем config.php секция ami отсутствует — AMI для сайта отключён.
; Этот файл не используется; подключение не требуется.
AMI
        return
    fi
    cat <<AMI
; CDRViewer: локальный AMI-пользователь для живых функций через AMI (порт 5038).
; Журнал, аналитика и записи работают без AMI — этот файл необязателен.
; Пароль здесь уже совпадает с /etc/cdrviewer/config.php (раздел ami).
; Пользователь разрешён только с localhost (permit = 127.0.0.1).
;
; Как подключить (без перезаписи manager.conf / manager_custom.conf):
;   рекомендуется:   sudo bash deploy/enable-ami.sh --dry-run
;                    sudo bash deploy/enable-ami.sh
;   вручную:
;     обычный Asterisk: скопировать этот файл в /etc/asterisk/manager_cdrviewer.conf
;                       (chown root:$ASTERISK_GROUP, chmod 640) и ДОПИСАТЬ в конец
;                       manager.conf строку #include manager_cdrviewer.conf
;     FreePBX:          ДОПИСАТЬ секции в конец manager_custom.conf (не заменять файл)
;     затем:            asterisk -rx 'manager reload'
AMI
    local shown_ami=$AMI_SECRET shown_control=${CONTROL_SECRET:-} shown_monitor=${MONITOR_SECRET:-}
    if [[ $DRY_RUN == 1 ]]; then shown_ami='<скрыто>'; shown_control='<скрыто>'; shown_monitor='<скрыто>'; fi
    if [[ -n ${CONTROL_USER:-} || -n ${MONITOR_USER:-} ]]; then
        cat <<AMI
; Режим совместимости: в config.php используются раздельные AMI-пользователи.
[$AMI_USER]
secret = $shown_ami
deny = 0.0.0.0/0.0.0.0
permit = 127.0.0.1/255.255.255.255
read = none
write = reporting,system
AMI
        if [[ -n ${CONTROL_USER:-} ]]; then
            cat <<AMI

[$CONTROL_USER]
secret = $shown_control
deny = 0.0.0.0/0.0.0.0
permit = 127.0.0.1/255.255.255.255
read = none
write = agent
AMI
        fi
        if [[ -n ${MONITOR_USER:-} ]]; then
            cat <<AMI

[$MONITOR_USER]
secret = $shown_monitor
deny = 0.0.0.0/0.0.0.0
permit = 127.0.0.1/255.255.255.255
read = call,system,reporting
write = originate,call,system,reporting
AMI
        fi
    else
        cat <<AMI
[$AMI_USER]
secret = $shown_ami
deny = 0.0.0.0/0.0.0.0
permit = 127.0.0.1/255.255.255.255
read = call,system,reporting
write = agent,originate,call,system,reporting
AMI
    fi
}

vhost_nginx() {
    cat <<NGINX
server {
    listen $PORT;
    server_name $SERVER_NAME;
    root $APP_DIR/public;
    index index.php;
    autoindex off;
    client_max_body_size 16k;
$NGINX_ALLOW
    location ~ /\. { deny all; }
    location / { try_files \$uri \$uri/ =404; }
    location ~ \.php\$ {
        try_files \$uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        fastcgi_pass unix:$FPM_SOCKET;
        fastcgi_read_timeout 60s;
    }
}
NGINX
}

vhost_apache() {
    cat <<APACHE
<VirtualHost *:$PORT>
    ServerName $SERVER_NAME
    DocumentRoot $APP_DIR/public
    DirectoryIndex index.php
    <Directory $APP_DIR/public>
        Options -Indexes
        AllowOverride None
$APACHE_ALLOW
    </Directory>
    <FilesMatch "^\.">
        Require all denied
    </FilesMatch>
    <FilesMatch "\.php\$">
        SetHandler "proxy:unix:$FPM_SOCKET|fcgi://localhost"
    </FilesMatch>
    LimitRequestBody 16384
</VirtualHost>
APACHE
}

NGINX_ALLOW=""
APACHE_ALLOW="    Require all granted"
if [[ -n $ALLOW ]]; then
    NGINX_ALLOW=$(printf '    allow %s;\n    deny all;' "$ALLOW")
    APACHE_ALLOW=$(printf '        Require ip %s' "$ALLOW")
fi

FPM_SOCKET=$(ls /run/php/php*-fpm.sock /run/php-fpm/www.sock /var/run/php-fpm/www.sock 2>/dev/null | head -1 || true)
if [[ -z $FPM_SOCKET ]]; then
    for f in /etc/php-fpm.d/www.conf /etc/php/*/fpm/pool.d/www.conf /etc/php-fpm.conf; do
        [[ -r $f ]] || continue
        sock=$(awk -F= '/^[[:space:]]*listen[[:space:]]*=/{v=$2; gsub(/^[[:space:]]+|[[:space:]]+$/, "", v); if (v ~ /^\//) print v; else if (v ~ /^unix:/) {sub(/^unix:/,"",v); print v}; exit}' "$f" 2>/dev/null || true)
        if [[ -n $sock ]]; then FPM_SOCKET=$sock; break; fi
    done
fi
if [[ -z $FPM_SOCKET ]]; then
    FPM_SOCKET=/run/php/php-fpm.sock
    warn "сокет PHP-FPM не найден; в vhost будет записан $FPM_SOCKET — проверьте 'listen' в конфигурации PHP-FPM и при необходимости поправьте vhost"
fi

if [[ $DRY_RUN == 1 ]]; then
    step "План (--dry-run)"
    say "FreePBX:    $( [[ $IS_FREEPBX == 1 ]] && echo да || echo нет )"
    say "База CDR:   $DB_NAME (${DB_SOURCE:-источник неизвестен})"
    say "Код:        $APP_SRC -> $APP_DIR"
    say "Конфиг:     $CONFIG (640 root:$WEB_GROUP)"
    say "Данные:     $DATA_DIR (770 root:$WEB_GROUP)"
    say "Сайт:       $(site_url), порт $PORT, корень $APP_DIR/public"
    if port_in_use "$PORT"; then
        if port_owned_by_cdrviewer "$PORT"; then
            say "Порт:       $PORT занят существующим CDRViewer (будет обновлён его vhost)"
        else
            say "Порт:       $PORT занят другой службой — потребуется --port=<свободный>"
        fi
    else
        say "Порт:       $PORT свободен"
    fi
    say "Записи:     ${RECORDINGS:-отключены}"
    say "PHP-FPM:    $FPM_SOCKET"
    say "Файлы для Asterisk и БД: $CONFIG_DIR/{db-grants.sql,manager_cdrviewer.conf,asterisk-recording.conf}"
    say "База и таблицы: не создаются и не изменяются; probe.sh только читает"
    if [[ -z ${ALLOW:-} ]]; then say "Доступ:       без сетевых ограничений (для ограничения укажите --allow=<CIDR>)"; fi
    if [[ $EXISTING_CONFIG == 1 && -z $EXISTING_CONFIG_ERROR ]]; then
        if [[ $REWRITE_CONFIG == 1 ]]; then
            say "Config.php: будет перезаписан с бэкапом (параметры изменены или указан --rewrite-config)"
        else
            say "Config.php: существующий сохранён без изменений (значения из него используются)"
        fi
    else
        say "Config.php: будет создан"
    fi
    if [[ $AMI_DISABLED == 1 ]]; then
        say "AMI:        отключён (в существующем config.php нет секции ami)"
    fi
    step "config.php"
    if [[ $EXISTING_CONFIG == 1 && -z $EXISTING_CONFIG_ERROR && $REWRITE_CONFIG == 0 ]]; then
        say "(существующий $CONFIG не будет изменён; ниже — что было бы записано при --rewrite-config; секреты скрыты)"
    fi
    config_php
    step "db-grants.sql (только права приложению; база не меняется)"
    db_sql
    step "manager_cdrviewer.conf"
    manager_conf
    exit 0
fi

step "Код и права"
if [[ "$APP_SRC" == "$APP_DIR" ]]; then
    say "  исходный каталог совпадает с целевым ($APP_DIR): код не копируется; для обновления распакуйте новую версию в отдельный каталог и запустите её install.sh --dir=$APP_DIR"
elif install -d -m 755 "$APP_DIR"; then
    if command -v rsync >/dev/null 2>&1; then
        rsync -a --exclude .git --exclude data --exclude node_modules "$APP_SRC/" "$APP_DIR/"
    else
        tar -C "$APP_SRC" --exclude=./.git --exclude=./data --exclude=./node_modules -cf - . | tar -C "$APP_DIR" -xf -
    fi
    find "$APP_DIR" \( -path "$APP_DIR/data" -o -path "$DATA_DIR" -o -path "$BACKUP_DIR" \) -prune -o -type d -exec chmod 755 {} +
    find "$APP_DIR" \( -path "$APP_DIR/data" -o -path "$DATA_DIR" -o -path "$BACKUP_DIR" \) -prune -o -type f -exec chmod 644 {} +
    # Existing data files (including .lock files) keep their owners; only the code tree becomes root:root.
    find "$APP_DIR" \( -path "$APP_DIR/data" -o -path "$DATA_DIR" -o -path "$BACKUP_DIR" \) -prune -o -exec chown -h root:root {} +
    say "  $APP_DIR"
fi

step "Конфигурация и данные"
# Existing directories are never re-owned or re-chmodded: only create missing ones.
if [[ ! -d $CONFIG_DIR ]]; then
    install -d -m 750 -o root -g "$WEB_GROUP" "$CONFIG_DIR"
    CONFIG_DIR_CREATED=1
fi
if [[ ! -d $DATA_DIR ]]; then
    install -d -m 770 -o root -g "$WEB_GROUP" "$DATA_DIR"
    DATA_DIR_CREATED=1
fi
if [[ ! -d $BACKUP_DIR ]]; then
    install -d -m 770 -o root -g "$WEB_GROUP" "$BACKUP_DIR"
    say "  создан каталог резервных копий $BACKUP_DIR"
elif [[ -L $BACKUP_DIR ]]; then
    warn "каталог резервных копий $BACKUP_DIR является символической ссылкой — замените его обычным каталогом"
else
    say "  существующий каталог резервных копий $BACKUP_DIR не изменялся"
fi
if [[ $REWRITE_CONFIG == 1 ]]; then
    backup_file "$CONFIG"
    local_tmp=$(mktemp)
    chmod 600 "$local_tmp"
    config_php >"$local_tmp"
    install -o root -g "$WEB_GROUP" -m 640 "$local_tmp" "$CONFIG"
    rm -f "$local_tmp"
    if [[ $EXISTING_CONFIG == 1 ]]; then
        say "  $CONFIG перезаписан (старый сохранён в .bak)"
    else
        say "  $CONFIG создан"
    fi
else
    say "  $CONFIG сохранён без изменений (владелец и права не менялись)"
fi
if [[ $CONFIG_DIR_CREATED == 1 ]]; then chmod 750 "$CONFIG_DIR"; fi
if [[ $DATA_DIR_CREATED == 1 ]]; then say "  создан каталог данных $DATA_DIR"; else say "  существующий каталог данных $DATA_DIR не изменялся"; fi
write_generated() {
    local target=$1 mode=$2 owner=$3; shift 3
    local tmp; tmp=$(mktemp); chmod 600 "$tmp"
    "$@" >"$tmp"
    if [[ -f $target ]] && cmp -s "$tmp" "$target"; then
        rm -f "$tmp"
        say "  $target без изменений"
        return 0
    fi
    backup_file "$target"
    install -o "${owner%%:*}" -g "${owner##*:}" -m "$mode" "$tmp" "$target"
    rm -f "$tmp"
    say "  $target обновлён"
    return 0
}
write_generated "$CONFIG_DIR/db-grants.sql" 640 "root:$WEB_GROUP" db_sql
write_generated "$CONFIG_DIR/manager_cdrviewer.conf" 640 "root:$WEB_GROUP" manager_conf
recording_conf() {
    if [[ -n $RECORDINGS ]]; then
        cat <<DIALPLAN
; Записи разговоров. Вызовите Gosub(sub-record,s,1) до Dial/Queue.
; Каталог $RECORDINGS создайте заранее; CDRViewer только читает файлы.
[sub-record]
exten => s,1,GotoIf(\$["\${REC_STARTED}" = "1"]?done)
 same => n,Set(__REC_STARTED=1)
 same => n,Set(CDR(recordingfile)=\${UNIQUEID}.wav)
 same => n,MixMonitor($RECORDINGS/\${UNIQUEID}.wav,b)
 same => n(done),Return()
DIALPLAN
    else
        cat <<'DIALPLAN'
; Записи отключены: recordings пуст в config.php.
DIALPLAN
    fi
}
write_generated "$CONFIG_DIR/asterisk-recording.conf" 644 "root:root" recording_conf
if [[ ${#BACKUP_FILES[@]} -gt 0 ]]; then
    say "  Созданы резервные копии:"
    for b in "${BACKUP_FILES[@]}"; do say "    $b"; done
fi

step "Веб-сервер"
web_server=${ACTIVE_WEB_SERVER:-$(detect_web_server)}
restore_file() {
    local target=$1 had=$2 bak=$3
    if [[ $had == 1 && -n $bak && -f $bak ]]; then
        cp -p "$bak" "$target"
    else
        rm -f "$target"
    fi
}
# Never overwrite a user-managed vhost: create only when absent, and put a proposal in .new otherwise.
# Return: 0 = existing file already matches; 1 = created new; 2 = existing differs, proposal written.
write_vhost_or_propose() {
    local target=$1 generator=$2 tmp
    tmp=$(mktemp); chmod 600 "$tmp"
    "$generator" >"$tmp"
    if [[ -f $target ]]; then
        if cmp -s "$tmp" "$target"; then
            rm -f "$tmp"
            say "  существующий $target уже актуален — не изменяется"
            return 0
        fi
        install -o root -g root -m 644 "$tmp" "$target.new"
        rm -f "$tmp"
        VHOST_PROPOSAL="$target.new"
        say "  существующий $target НЕ изменён (сохранены ваши настройки)."
        say "  предложенный вариант: $target.new — сравните и примените вручную при необходимости."
        return 2
    fi
    install -o root -g root -m 644 "$tmp" "$target"
    rm -f "$tmp"
    say "  создан $target"
    return 1
}
case $web_server in
    nginx)
        vhost_path=""
        created_link=0; link_path=""
        if [[ -d /etc/nginx/sites-available ]]; then
            vhost_path=/etc/nginx/sites-available/cdrviewer
            link_path=/etc/nginx/sites-enabled/cdrviewer
            vhost_rc=0; write_vhost_or_propose "$vhost_path" vhost_nginx || vhost_rc=$?
            if [[ $vhost_rc == 1 ]]; then
                if [[ ! -e $link_path ]]; then ln -sfn "$vhost_path" "$link_path"; created_link=1; fi
            fi
        elif [[ -d /etc/nginx/conf.d ]]; then
            vhost_path=/etc/nginx/conf.d/cdrviewer.conf
            vhost_rc=0; write_vhost_or_propose "$vhost_path" vhost_nginx || vhost_rc=$?
        else
            say "  nginx запущен, но каталог конфигурации не найден: настройте корень $APP_DIR/public вручную"
            vhost_rc=3
        fi
        if [[ ${vhost_rc:-3} == 1 ]]; then
            if nginx -t >/dev/null 2>&1; then
                if systemctl reload nginx >/dev/null 2>&1; then
                    say "  nginx: $vhost_path, порт $PORT, перезагружен"
                else
                    warn "nginx: конфигурация корректна, но reload не выполнен (проверьте systemctl status nginx)"
                fi
            else
                rm -f "$vhost_path"
                [[ $created_link == 1 ]] && rm -f "$link_path"
                WEB_CONFIG_FAILED=1
                say "  nginx: nginx -t не прошёл; новый vhost удалён, проверьте конфигурацию вручную"
            fi
        fi
        ;;
    apache2)
        site=/etc/apache2/sites-available/cdrviewer.conf
        link_path=/etc/apache2/sites-enabled/cdrviewer.conf
        had_link=0; [[ -e $link_path ]] && had_link=1
        vhost_rc=0; write_vhost_or_propose "$site" vhost_apache || vhost_rc=$?
        if [[ $vhost_rc == 1 ]]; then
            a2enmod proxy_fcgi setenvif >/dev/null 2>&1 || true
            a2ensite cdrviewer >/dev/null 2>&1 || true
            port_conf=/etc/apache2/conf-available/cdrviewer-port.conf
            port_link=/etc/apache2/conf-enabled/cdrviewer-port.conf
            had_port=0; bak_port=""; had_port_enabled=0; [[ -e $port_link ]] && had_port_enabled=1
            if [[ -f $port_conf ]]; then had_port=1; backup_file "$port_conf"; bak_port=$LAST_BACKUP_PATH; fi
            if [[ $PORT != 80 ]]; then
                printf '# CDRViewer: отдельный порт, vhost FreePBX на 80/443 не затрагивается.\nListen %s\n' "$PORT" >"$port_conf"
                a2enconf cdrviewer-port >/dev/null 2>&1 || true
            else
                if command -v a2disconf >/dev/null 2>&1; then a2disconf cdrviewer-port >/dev/null 2>&1 || true; fi
            fi
            if apache2ctl configtest >/dev/null 2>&1; then
                if systemctl reload apache2 >/dev/null 2>&1; then
                    say "  apache2: $site, порт $PORT, перезагружен"
                else
                    warn "apache2: конфигурация корректна, но reload не выполнен (проверьте systemctl status apache2)"
                fi
            else
                restore_file "$site" 0 ""
                restore_file "$port_conf" "$had_port" "$bak_port"
                if [[ $had_port_enabled == 1 ]]; then
                    a2enconf cdrviewer-port >/dev/null 2>&1 || ln -sfn ../conf-available/cdrviewer-port.conf "$port_link"
                else
                    a2disconf cdrviewer-port >/dev/null 2>&1 || rm -f "$port_link"
                fi
                if [[ $had_link == 0 ]]; then rm -f "$link_path"; fi
                WEB_CONFIG_FAILED=1
                say "  apache2: apache2ctl configtest не прошёл; новый vhost удалён, проверьте конфигурацию вручную"
            fi
        fi
        ;;
    httpd)
        site=/etc/httpd/conf.d/cdrviewer.conf
        vhost_rc=0; write_vhost_or_propose "$site" vhost_apache || vhost_rc=$?
        if [[ $vhost_rc == 1 ]]; then
            port_conf=/etc/httpd/conf.d/cdrviewer-port.conf
            had_port=0; bak_port=""
            if [[ -f $port_conf ]]; then had_port=1; backup_file "$port_conf"; bak_port=$LAST_BACKUP_PATH; fi
            if [[ $PORT != 80 ]]; then
                printf '# CDRViewer: отдельный порт, vhost FreePBX на 80/443 не затрагивается.\nListen %s\n' "$PORT" >"$port_conf"
            elif [[ $had_port == 1 ]]; then
                rm -f "$port_conf"
            fi
            if command -v httpd >/dev/null 2>&1 && ! httpd -M 2>/dev/null | grep -qi 'proxy_fcgi'; then
                warn "httpd: модуль proxy_fcgi не виден (httpd -M); возможно, нужен mod_proxy_fcgi для PHP-FPM"
            fi
            if httpd -t >/dev/null 2>&1; then
                if systemctl reload httpd >/dev/null 2>&1; then
                    say "  httpd: $site, порт $PORT, перезагружен"
                else
                    warn "httpd: конфигурация корректна, но reload не выполнен (проверьте systemctl status httpd)"
                fi
            else
                restore_file "$site" 0 ""
                restore_file "$port_conf" "$had_port" "$bak_port"
                WEB_CONFIG_FAILED=1
                say "  httpd: httpd -t не прошёл; новый vhost удалён, проверьте конфигурацию вручную"
            fi
        fi
        ;;
    *)
        say "  nginx/apache2/httpd не найдены: настройте корень сайта на $APP_DIR/public вручную"
        ;;
esac

step "Куда что положилось"
cat <<WHERE
  Код сайта:        $APP_DIR
                    веб-корень: $APP_DIR/public (только его отдаёт веб-сервер)
  Настройки сайта:  $CONFIG
                    пароли БД и AMI; root:$WEB_GROUP, 640; не в Git
$(if [[ $EXISTING_CONFIG == 1 && $REWRITE_CONFIG == 0 ]]; then echo "                    СУЩЕСТВУЮЩИЙ файл сохранён без изменений (значения из него использованы)"; else echo "                    создан/обновлён; старый файл (если был) сохранён в .bak"; fi)
  База CDR:         $DB_NAME (${DB_SOURCE:-источник неизвестен})
                    существующая база; не переименовывается и не меняется
  Данные сайта:     $DATA_DIR
                    кабинеты, отделы, шаблоны; root:$WEB_GROUP, 770
  Резервные копии:  $BACKUP_DIR
                    серверные бэкапы файлов проекта; root:$WEB_GROUP, 770
$(if [[ $LEGACY_DATA_DIR == 1 ]]; then echo "                    прежний каталог сохранён: в старом config.php не было data_dir, данные не мигрировались"; fi)
  Права БД:         $CONFIG_DIR/db-grants.sql
                    НЕ создаёт базу и таблицы; существующая БД не меняется.
                    Создаёт пользователя '$DB_USER', если его ещё нет, с SELECT
                    на cdr/cel/queue_log и UPDATE(cdr.userfield) (шаг 1).
                    Существующий пользователь и его пароль не изменяются.
  AMI-пользователь: $CONFIG_DIR/manager_cdrviewer.conf
$(if [[ $AMI_DISABLED == 1 ]]; then echo "                    AMI отключён: в существующем config.php нет секции ami"; else echo "                    ОДИН локальный пользователь '$AMI_USER' (только 127.0.0.1)
                    для живой очереди, паузы и прослушивания (шаг 2);
                    пароль в нём уже совпадает с $CONFIG."; fi)
                    ВАЖНО: install.sh не изменяет /etc/asterisk/* (manager.conf,
                    manager_custom.conf и др.) — подключение только вручную или
                    безопасным скриптом deploy/enable-ami.sh (с бэкапами).
  Записи:           $CONFIG_DIR/asterisk-recording.conf
                    необязательный пример dialplan MixMonitor (шаг 3)
  Сайт в браузере:  $(site_url)
WHERE

step "Дальше: что осталось и на что это влияет"
cat <<NEXT
ШАГ 3 (руководство INSTALL.md). ПРАВА БД ПРИЛОЖЕНИЮ (обязательно)
   ЧТО:        отдельный пользователь MariaDB '$DB_USER' только на чтение
               cdr/cel/queue_log и UPDATE(cdr.userfield). База, таблицы и
               пользователь Asterisk НЕ трогаются.
   ЗАЧЕМ:      без этого сайт не сможет читать CDR.
   ЕСЛИ НЕ СДЕЛАТЬ: сайт откроется, но журнал/аналитика покажут ошибку БД.
   КАК (вариант А, скриптом — эту команду скрипт определил для вашего сервера):
       sudo sh -c '${SQL_ADMIN#sudo } < $CONFIG_DIR/db-grants.sql'
   КАК (вариант Б, вручную): вписать в $CONFIG раздел db уже существующего
       пользователя MariaDB с правами SELECT на cdr/cel/queue_log и
       UPDATE(userfield) на cdr (без UPDATE комментарии не сохранятся).
   БЭКАП:      $SQL_ADMIN -e "SELECT user, host FROM mysql.user;" > /root/mysql-users-\$(date +%F-%H%M).txt
   ПРОВЕРКА:   sudo -u $WEB_USER php $APP_DIR/deploy/check.php --url=$(site_url)

ШАГ 4 (руководство INSTALL.md). AMI-ПОЛЬЗОВАТЕЛЬ (необязательно)
   ЧТО:        один локальный пользователь '$AMI_USER' (только 127.0.0.1).
   ЗАЧЕМ:      «Мониторинг», статусы в адресной книге, пауза, прослушивание.
   ЕСЛИ НЕ СДЕЛАТЬ: журнал, аналитика, карточка звонка и записи работают;
       мониторинг/пауза/прослушивание покажут «Нет связи».
   ВАЖНО:      install.sh не трогает /etc/asterisk/* — manager.conf и
       manager_custom.conf не перезаписываются. Подключение только явно.
   КАК (безопасно, с бэкапами и без перезаписи чужих файлов):
       sudo bash deploy/enable-ami.sh --dry-run    # посмотреть, что будет сделано
       sudo bash deploy/enable-ami.sh              # подключить и выполнить reload
       (скрипт сам делает бэкапы manager.conf/manager_custom.conf и добавляет
       только недостающее; одиночный файл manager_cdrviewer.conf тоже с бэкапом)
   КАК ВРУЧНУЮ (то же самое, но аккуратно):
       # 1) новый отдельный файл — с бэкапом, если уже был
       [ -f /etc/asterisk/manager_cdrviewer.conf ] && sudo cp /etc/asterisk/manager_cdrviewer.conf /etc/asterisk/manager_cdrviewer.conf.bak.\$(date +%F-%H%M)
       sudo install -o root -g $ASTERISK_GROUP -m 640 $CONFIG_DIR/manager_cdrviewer.conf /etc/asterisk/manager_cdrviewer.conf
       # 2) обычный Asterisk: только добавить строку в конец manager.conf
       #    (сначала бэкап; если строка уже есть — ничего не делать):
       sudo cp /etc/asterisk/manager.conf /etc/asterisk/manager.conf.bak.\$(date +%F-%H%M)
       grep -q '^#include manager_cdrviewer.conf' /etc/asterisk/manager.conf || echo '#include manager_cdrviewer.conf' | sudo tee -a /etc/asterisk/manager.conf >/dev/null
       # 3) FreePBX: дописать секции в КОНЕЦ manager_custom.conf (не заменять файл!),
       #    с бэкапом; лучше через deploy/enable-ami.sh
       sudo asterisk -rx 'manager reload'
   БЭКАП:      скрипт deploy/enable-ami.sh делает копии сам; вручную —
       cp manager.conf manager.conf.bak.\$(date +%F-%H%M) перед правкой
   ПРОВЕРКА:   sudo asterisk -rx 'manager show user $AMI_USER' | head -12

ДОПОЛНИТЕЛЬНО (необязательно): ЗАПИСИ РАЗГОВОРОВ
   ЧТО:        пример dialplan $CONFIG_DIR/asterisk-recording.conf и каталог
               ${RECORDINGS:-<выключено>}.
   ЗАЧЕМ:      кнопка воспроизведения в журнале.
   ЕСЛИ НЕ СДЕЛАТЬ: журнал работает, записей и кнопки прослушивания нет.
   КАК:        подключить пример в dialplan (Gosub(sub-record,s,1) до Dial/Queue),
               создать каталог и дать Asterisk право записи.
   БЭКАП:      sudo cp /etc/asterisk/extensions_custom.conf /etc/asterisk/extensions_custom.conf.bak.\$(date +%F-%H%M) 2>/dev/null || true
   ПРОВЕРКА:   сделать тестовый звонок и открыть запись в журнале.

ШАГ 5 (руководство INSTALL.md). ПРОВЕРКА И ПЕРВЫЙ ВХОД
       sudo bash $APP_DIR/install.sh --check --url=$(site_url)
       sudo -u $WEB_USER php $APP_DIR/deploy/check.php --url=$(site_url)
       sudo bash $APP_DIR/deploy/probe.sh
   Откройте $(site_url), нажмите «Войти» и создайте admin.
   Подробности — в INSTALL.md.
NEXT
say "Asterisk-конфиги (/etc/asterisk/manager.conf, manager_custom.conf и др.) этим скриптом не изменялись."
if [[ -n ${VHOST_PROPOSAL:-} ]]; then
    warn "существующий vhost не изменён; предложенный вариант сохранён в $VHOST_PROPOSAL — примените вручную при необходимости."
fi
if [[ -z ${ALLOW:-} ]]; then
    warn "доступ к сайту не ограничен по сети. Для ограничения укажите при установке --allow=<CIDR> или настройте firewall."
fi
if [[ $IS_FREEPBX == 1 && $PORT == 80 ]]; then
    say "FreePBX: порт 80 занят веб-интерфейсом; если сайт не открылся, переустановите с --port=8080."
fi
if [[ $WEB_CONFIG_FAILED == 1 ]]; then
    warn "Конфигурация веб-сервера не применена: изменения vhost откачены. Установка завершена с ошибкой — исправьте конфигурацию и повторите."
    exit 1
fi
