#!/usr/bin/env bash
# CDRViewer: read-only diagnostics of what Asterisk already writes.
# Run on the Asterisk host, as root or as a user allowed to run `asterisk -rx`:
#   sudo bash deploy/probe.sh
# Nothing is changed here: no SQL writes, no AMI actions, no reloads.
# Database and AMI access are taken from /etc/cdrviewer/config.php when the site
# is installed; otherwise read-only credentials are read from Asterisk's ODBC
# config (res_odbc.conf/odbc.ini), or set CDRVIEWER_DB_USER/CDRVIEWER_DB_PASS.
set -uo pipefail

section() { printf '\n== %s\n' "$*"; }
ok() { printf '  OK    %s\n' "$*"; }
info() { printf '  INFO  %s\n' "$*"; }
warn() { warned=$((warned + 1)); printf '  WARN  %s\n' "$*"; }
bad() { failed=$((failed + 1)); printf '  FAIL  %s\n' "$*"; }

DB=${CDRVIEWER_DB:-}
DB_SOURCE=""
DB_USER=${CDRVIEWER_DB_USER:-}
DB_PASS=${CDRVIEWER_DB_PASS:-}
DB_HOST=${CDRVIEWER_DB_HOST:-}
DB_PORT=${CDRVIEWER_DB_PORT:-}
DB_SOCKET=${CDRVIEWER_DB_SOCKET:-}
failed=0
warned=0
need_cdr=0
need_cel=0
need_queue=0
need_ami=0
db_checked=0
has_queues=0
ODBC_CONN=asterisk

config=${CDRVIEWER_CONFIG:-/etc/cdrviewer/config.php}
# Asterisk config group: used in hints for manager_cdrviewer.conf permissions.
ASTERISK_GROUP=""
if [[ -e /etc/asterisk ]]; then
    if [[ -e /etc/asterisk/asterisk.conf ]]; then
        ASTERISK_GROUP=$(stat -c '%G' /etc/asterisk/asterisk.conf 2>/dev/null || true)
    fi
    if [[ -z $ASTERISK_GROUP || $ASTERISK_GROUP == UNKNOWN ]]; then
        ASTERISK_GROUP=$(stat -c '%G' /etc/asterisk 2>/dev/null || true)
    fi
fi
if [[ -z $ASTERISK_GROUP || $ASTERISK_GROUP == UNKNOWN ]] || ! getent group "$ASTERISK_GROUP" >/dev/null 2>&1; then
    if getent group asterisk >/dev/null 2>&1; then
        ASTERISK_GROUP=asterisk
    else
        ASTERISK_GROUP=root
    fi
fi
AMI_USER=${CDRVIEWER_AMI_USER:-}
AMI_CONTROL_USER=""
AMI_MONITOR_USER=""
CFG_DB=""
CFG_DB_HOST=""
CFG_DB_PORT=""
CFG_DB_SOCKET=""
CFG_DB_USER=""
CFG_DB_PASS=""
if [[ -f $config ]]; then
    if ! command -v php >/dev/null 2>&1; then
        warn "найден $config, но PHP CLI недоступен — параметры из него не прочитаны"
    else
        cfg_out=$(php -d display_errors=0 -d log_errors=0 -r '$path = getenv("CDRVIEWER_CONFIG") ?: "/etc/cdrviewer/config.php";
            $c = @require $path; if (!is_array($c)) exit(1);
            $d = is_array($c["db"] ?? null) ? $c["db"] : [];
            $a = is_array($c["ami"] ?? null) ? $c["ami"] : [];
            printf("CFG_DB=%s\nCFG_DB_HOST=%s\nCFG_DB_PORT=%s\nCFG_DB_SOCKET=%s\nCFG_DB_USER=%s\nCFG_DB_PASS=%s\n",
                escapeshellarg((string) ($d["name"] ?? "")), escapeshellarg((string) ($d["host"] ?? "")),
                escapeshellarg((string) ($d["port"] ?? "")), escapeshellarg((string) ($d["socket"] ?? "")),
                escapeshellarg((string) ($d["user"] ?? "")), escapeshellarg((string) ($d["password"] ?? "")));
            printf("CFG_AMI_USER=%s\nCFG_AMI_CONTROL_USER=%s\nCFG_AMI_MONITOR_USER=%s\n",
                escapeshellarg((string) ($a["username"] ?? "")), escapeshellarg((string) ($a["control_username"] ?? "")),
                escapeshellarg((string) ($a["monitor_username"] ?? "")));' 2>/dev/null) || cfg_out=""
        if [[ -z $cfg_out ]]; then
            warn "не удалось прочитать $config (ошибка PHP или файла) — пробую ODBC"
        else
            while IFS= read -r cfg_line; do
                case $cfg_line in
                    CFG_DB=*|CFG_DB_HOST=*|CFG_DB_PORT=*|CFG_DB_SOCKET=*|CFG_DB_USER=*|CFG_DB_PASS=*|CFG_AMI_USER=*|CFG_AMI_CONTROL_USER=*|CFG_AMI_MONITOR_USER=*)
                        eval "$cfg_line" ;;
                esac
            done <<<"$cfg_out"
            [[ -z $DB_USER ]] && DB_USER=${CFG_DB_USER:-}
            [[ -z $DB_PASS ]] && DB_PASS=${CFG_DB_PASS:-}
            [[ -z $DB_HOST ]] && DB_HOST=${CFG_DB_HOST:-}
            [[ -z $DB_PORT ]] && DB_PORT=${CFG_DB_PORT:-}
            [[ -z $DB_SOCKET ]] && DB_SOCKET=${CFG_DB_SOCKET:-}
            if [[ -z $DB && -n $CFG_DB ]]; then
                DB=$CFG_DB
                DB_SOURCE="config.php ($config)"
            fi
            [[ -z $AMI_USER && -n ${CFG_AMI_USER:-} ]] && AMI_USER=$CFG_AMI_USER
            AMI_CONTROL_USER=${CFG_AMI_CONTROL_USER:-}
            AMI_MONITOR_USER=${CFG_AMI_MONITOR_USER:-}
        fi
    fi
fi
# Read the existing Asterisk ODBC config (read-only) even when credentials are
# incomplete: at least the database name and DSN can be detected.
ODBC_CONF=${CDRVIEWER_ODBC_CONF:-/etc/asterisk/res_odbc.conf}
ODBC_DETECTED_DSN=""
ODBC_DETECTED_DB=""
ODBC_DETECTED_HOST=""
ODBC_DETECTED_PORT=""
ODBC_DETECTED_USER=""
ODBC_DETECTED_PASS=""
ODBC_INI_USED=""
if [[ -r $ODBC_CONF ]]; then
    while IFS=$'\t' read -r c_dsn c_user c_pass; do
        [[ -n $c_dsn ]] || continue
        c_host=""; c_db=""; c_port=""; c_ini=""
        for ini in "${CDRVIEWER_ODBC_INI:-}" /etc/odbc.ini /etc/asterisk/odbc.ini; do
            [[ -n $ini && -r $ini ]] || continue
            vals=$(awk -v want="$c_dsn" '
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
            while IFS=$'\t' read -r k v; do
                case $k in
                    host) c_host=$v ;;
                    db) c_db=$v ;;
                    port) c_port=$v ;;
                    user) [[ -z $c_user ]] && c_user=$v ;;
                    pass) [[ -z $c_pass ]] && c_pass=$v ;;
                esac
            done <<<"$vals"
            c_ini=$ini
            break
        done
        if [[ -z $ODBC_DETECTED_DSN ]]; then
            ODBC_DETECTED_DSN=$c_dsn
            ODBC_DETECTED_USER=$c_user
            ODBC_DETECTED_PASS=$c_pass
            ODBC_DETECTED_DB=$c_db
            ODBC_DETECTED_HOST=${c_host:-127.0.0.1}
            ODBC_DETECTED_PORT=$c_port
        fi
        if [[ -n $c_db && -z $DB ]]; then
            DB=$c_db
            [[ -n $c_ini ]] && ODBC_INI_USED=$c_ini
            DB_SOURCE="Asterisk ODBC ($ODBC_CONF, DSN $c_dsn${c_ini:+, $c_ini})"
            [[ -z $DB_HOST && -n $c_host ]] && DB_HOST=$c_host
            [[ -z $DB_USER && -n $c_user ]] && DB_USER=$c_user
            [[ -z $DB_PASS && -n $c_pass ]] && DB_PASS=$c_pass
            # Do not stop here if another DSN might be the configured CDR connection later.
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
    ' "$ODBC_CONF" 2>/dev/null || true)
fi
if [[ -n ${CDRVIEWER_DB:-} ]]; then
    DB=$CDRVIEWER_DB
    DB_SOURCE="переменная CDRVIEWER_DB"
fi
if [[ -z $DB && -n $ODBC_DETECTED_USER && -n $ODBC_DETECTED_PASS ]]; then
    # DB name is not in odbc.ini; ask the server where the cdr table lives.
    client=mariadb
    command -v mariadb >/dev/null 2>&1 || client=mysql
    if command -v "$client" >/dev/null 2>&1; then
        found=$(MYSQL_PWD=$ODBC_DETECTED_PASS "$client" --batch --skip-column-names \
            -u "$ODBC_DETECTED_USER" -h "${ODBC_DETECTED_HOST:-127.0.0.1}" \
            ${ODBC_DETECTED_PORT:+-P "$ODBC_DETECTED_PORT"} -e \
            "SELECT TABLE_SCHEMA FROM information_schema.TABLES WHERE TABLE_NAME='cdr' AND TABLE_SCHEMA NOT IN ('mysql','information_schema','performance_schema','sys') ORDER BY (TABLE_SCHEMA='asteriskcdrdb') DESC LIMIT 1" \
            2>/dev/null | head -n1 | tr -d '[:space:]' || true)
        if [[ -n $found ]]; then
            DB=$found
            DB_SOURCE="Asterisk ODBC ($ODBC_CONF, DSN $ODBC_DETECTED_DSN; база найдена через information_schema)"
            [[ -z $DB_HOST ]] && DB_HOST=${ODBC_DETECTED_HOST:-127.0.0.1}
            [[ -z $DB_USER ]] && DB_USER=$ODBC_DETECTED_USER
            [[ -z $DB_PASS ]] && DB_PASS=$ODBC_DETECTED_PASS
        fi
    fi
fi
[[ -n $DB ]] || DB_SOURCE="${DB_SOURCE:-база не определена автоматически}"
[[ -n $AMI_USER ]] || AMI_USER=cdrviewer


if [[ ${1:-} == -h || ${1:-} == --help ]]; then
    sed -n '2,8p' "$0" | sed 's/^# \{0,1\}//'
    echo
    echo "Переменные: CDRVIEWER_DB, CDRVIEWER_DB_HOST, CDRVIEWER_DB_PORT, CDRVIEWER_DB_USER,"
    echo "            CDRVIEWER_DB_PASS, CDRVIEWER_DB_SOCKET, CDRVIEWER_CONFIG,"
    echo "            CDRVIEWER_ODBC_CONF, CDRVIEWER_ODBC_INI"
    exit 0
fi

section "Asterisk"
ASTERISK_CLI_OK=0
if command -v asterisk >/dev/null 2>&1; then
    if asterisk -rx 'core show version' >/dev/null 2>&1; then
        ASTERISK_CLI_OK=1
    else
        warn "Asterisk CLI недоступен (asterisk не запущен или нет прав на asterisk -rx; нужен root)"
    fi
fi
if [[ $ASTERISK_CLI_OK == 1 ]]; then
    modules=$(
        asterisk -rx 'module show like odbc' 2>/dev/null
        asterisk -rx 'module show like cel' 2>/dev/null
        asterisk -rx 'module show like cdr' 2>/dev/null
        asterisk -rx 'module show like mixmonitor' 2>/dev/null
    )
    for module in res_odbc.so res_config_odbc.so cdr_adaptive_odbc.so cel_odbc.so app_mixmonitor.so; do
        if grep -q "$module" <<<"$modules"; then
            ok "$module загружен"
        else
            warn "$module не загружен"
        fi
    done
    ami_info() { asterisk -rx "manager show user $1" 2>/dev/null || true; }
    ami_check_user() {
        local user=$1 label=$2 user_info
        user_info=$(ami_info "$user")
        if grep -q 'username' <<<"$user_info"; then
            ok "AMI-пользователь $user есть ($label)"
            return 0
        fi
        warn "AMI-пользователь $user не заведён — нужен для: $label (необязательно)"
        need_ami=1
        return 1
    }
    if [[ -n $AMI_CONTROL_USER || -n $AMI_MONITOR_USER ]]; then
        ami_check_user "$AMI_USER" "живая очередь, статусы абонентов, адресная книга" || true
        [[ -n $AMI_CONTROL_USER ]] && { ami_check_user "$AMI_CONTROL_USER" "пауза оператора" || true; }
        [[ -n $AMI_MONITOR_USER ]] && { ami_check_user "$AMI_MONITOR_USER" "прослушивание и подсказка" || true; }
    elif ami_check_user "$AMI_USER" "живая очередь, статусы абонентов, пауза и прослушивание"; then
        info_block=$(ami_info "$AMI_USER")
        readperm=$(awk -F: '/read perm/ {print $2}' <<<"$info_block" | tr -d ' \t')
        writeperm=$(awk -F: '/write perm/ {print $2}' <<<"$info_block" | tr -d ' \t')
        missing=""
        if [[ -z $readperm && -z $writeperm ]]; then
            info "права AMI-пользователя $AMI_USER не разобраны — проверьте: asterisk -rx 'manager show user $AMI_USER'"
        else
            for perm in call system reporting; do
                [[ ",$readperm," == *",$perm,"* ]] || missing+=" read=$perm"
            done
            for perm in agent originate call system reporting; do
                [[ ",$writeperm," == *",$perm,"* ]] || missing+=" write=$perm"
            done
            if [[ -n $missing ]]; then
                warn "у AMI-пользователя $AMI_USER не хватает прав:$missing (нужны read = call,system,reporting и write = agent,originate,call,system,reporting)"
                need_ami=1
            else
                ok "права AMI-пользователя $AMI_USER достаточны для очереди, паузы и прослушивания"
            fi
        fi
    fi
    odbc=$(asterisk -rx 'odbc show' 2>/dev/null)
    if grep -qE '^[[:space:]]*Name:' <<<"$odbc"; then
        ok "ODBC-подключений: $(grep -cE '^[[:space:]]*Name:' <<<"$odbc")"
        ODBC_CONN=$(awk -F: '/^[[:space:]]*Name:/ {gsub(/^[ \t]+|[ \t]+$/, "", $2); print $2; exit}' <<<"$odbc")
        [[ -n $ODBC_CONN ]] || ODBC_CONN=asterisk
    else
        warn "asterisk -rx 'odbc show' не показал подключений"
    fi
    queue_show=$(asterisk -rx 'queue show' 2>/dev/null || true)
    if grep -qiE 'has [0-9]+ calls|Members:' <<<"$queue_show"; then
        has_queues=1
        info "очередей в Asterisk: $(grep -cE 'has [0-9]+ calls' <<<"$queue_show" | tr -d ' ')"
    else
        info "очередей в Asterisk нет (queue show пуст)"
    fi
elif ! command -v asterisk >/dev/null 2>&1; then
    warn "Asterisk CLI не найден: запустите скрипт на сервере АТС"
fi

section "Таблицы и свежие записи за 24 часа"
# Read-only check of the existing CDR database. Credentials come from config.php,
# CDRVIEWER_DB_* or Asterisk's res_odbc.conf; nothing is created or changed here.
[[ -n $DB_SOURCE ]] && info "существующая БД проверяется через $DB_SOURCE (только SELECT)"

# Detect the SQL client actually installed and the admin command that works here.
SQL_CLIENT=""
if command -v mariadb >/dev/null 2>&1; then
    SQL_CLIENT=mariadb
elif command -v mysql >/dev/null 2>&1; then
    SQL_CLIENT=mysql
fi
ADMIN_SQL=""
if [[ -n $SQL_CLIENT ]]; then
    if "$SQL_CLIENT" --batch --skip-column-names -e 'SELECT 1' >/dev/null 2>&1; then
        ADMIN_SQL="$SQL_CLIENT"
    elif [[ $(id -u) -eq 0 ]]; then
        ADMIN_SQL="$SQL_CLIENT -uroot -p"
    elif command -v sudo >/dev/null 2>&1; then
        ADMIN_SQL="sudo $SQL_CLIENT"
    else
        ADMIN_SQL="$SQL_CLIENT -uroot -p"
    fi
else
    ADMIN_SQL="mysql -uroot -p"
fi

print_manual_db_help() {
    cat <<EOF
  Что проверить вручную:
    $ADMIN_SQL -e "SHOW DATABASES;"
    $ADMIN_SQL -e "SHOW TABLES FROM ${DB:-<имя_базы>};"
    grep -n -E 'dsn|username|password' /etc/asterisk/res_odbc.conf
    grep -n -E 'Database|SERVER|PORT' /etc/odbc.ini /etc/asterisk/odbc.ini 2>/dev/null
    grep -n -E 'connection|table' /etc/asterisk/cdr_adaptive_odbc.conf
  Затем запустите проверку от root, чтобы она прочитала config.php или ODBC:
    sudo bash deploy/probe.sh
  Если пароля к БД нет, проверьте таблицы под администратором (команды выше) — это тоже безопасно.
EOF
}

DB_ESC=${DB//\'/\'\'}
SQL_ARGS=()
SQL_PASS=""
DB_CHECKED_LABEL=""
DB_CHECKED_REASON=""
db_ready=0
db_checked=0

try_sql_candidate() {
    local label=$1 user=$2 pass=$3 host=$4 port=$5 socket=$6
    local -a cmd=("$SQL_CLIENT" --batch --skip-column-names)
    if [[ -n $socket ]]; then
        cmd+=(--socket "$socket")
    else
        [[ -n $host ]] && cmd+=(-h "$host")
        [[ -n $port ]] && cmd+=(-P "$port")
    fi
    [[ -n $user ]] && cmd+=(-u "$user")
    local out
    if [[ -n ${DB:-} ]]; then
        if [[ -n $pass ]]; then
            out=$(MYSQL_PWD="$pass" "${cmd[@]}" "$DB" -e 'SELECT 1' 2>/dev/null || true)
        else
            out=$("${cmd[@]}" "$DB" -e 'SELECT 1' 2>/dev/null || true)
        fi
        if [[ $out == 1 ]]; then
            SQL_ARGS=("${cmd[@]}" "$DB")
            SQL_PASS=$pass
            DB_CHECKED_LABEL=$label
            return 0
        fi
    else
        if [[ -n $pass ]]; then
            out=$(MYSQL_PWD="$pass" "${cmd[@]}" -e 'SELECT 1' 2>/dev/null || true)
        else
            out=$("${cmd[@]}" -e 'SELECT 1' 2>/dev/null || true)
        fi
        if [[ $out == 1 ]]; then
            # Database name was not configured; find the schema that holds cdr.
            local found
            if [[ -n $pass ]]; then
                found=$(MYSQL_PWD="$pass" "${cmd[@]}" -e \
                    "SELECT TABLE_SCHEMA FROM information_schema.TABLES WHERE TABLE_NAME='cdr' AND TABLE_SCHEMA NOT IN ('mysql','information_schema','performance_schema','sys') ORDER BY (TABLE_SCHEMA='asteriskcdrdb') DESC LIMIT 1" \
                    2>/dev/null | head -n1 | tr -d '[:space:]' || true)
            else
                found=$("${cmd[@]}" -e \
                    "SELECT TABLE_SCHEMA FROM information_schema.TABLES WHERE TABLE_NAME='cdr' AND TABLE_SCHEMA NOT IN ('mysql','information_schema','performance_schema','sys') ORDER BY (TABLE_SCHEMA='asteriskcdrdb') DESC LIMIT 1" \
                    2>/dev/null | head -n1 | tr -d '[:space:]' || true)
            fi
            if [[ -n $found ]]; then
                DB=$found
                DB_ESC=${DB//\'/\'\'}
                DB_SOURCE="найдена через $label"
                SQL_ARGS=("${cmd[@]}" "$DB")
                SQL_PASS=$pass
                DB_CHECKED_LABEL=$label
                return 0
            fi
        fi
    fi
    return 1
}

if [[ -n $SQL_CLIENT ]]; then
    if [[ -n ${DB_USER:-} || -n ${DB_PASS:-} ]]; then
        try_sql_candidate "конфиг/ODBC (${DB_USER:-—})" \
            "${DB_USER:-}" "${DB_PASS:-}" "${DB_HOST:-127.0.0.1}" "${DB_PORT:-3306}" "${DB_SOCKET:-}" || true
    fi
    if [[ -z ${DB_CHECKED_LABEL:-} && ( -n ${ODBC_DETECTED_USER:-} || -n ${ODBC_DETECTED_PASS:-} ) ]]; then
        try_sql_candidate "Asterisk ODBC (${ODBC_DETECTED_USER:-—})" \
            "${ODBC_DETECTED_USER:-}" "${ODBC_DETECTED_PASS:-}" \
            "${ODBC_DETECTED_HOST:-127.0.0.1}" "${ODBC_DETECTED_PORT:-3306}" "" || true
    fi
    if [[ -z ${DB_CHECKED_LABEL:-} ]]; then
        try_sql_candidate "администратор БД (без пароля)" "" "" "" "" "" || true
    fi
fi

if [[ -n $DB ]]; then
    info "база: $DB (источник: ${DB_SOURCE:-неизвестен}); клиент: ${SQL_CLIENT:-не найден}"
else
    info "база: не определена (клиент: ${SQL_CLIENT:-не найден})"
fi

sql() {
    local -a cmd=("${SQL_ARGS[@]}")
    if [[ -n ${SQL_PASS:-} ]]; then
        MYSQL_PWD="$SQL_PASS" "${cmd[@]}" -e "$1" 2>/dev/null
    else
        "${cmd[@]}" -e "$1" 2>/dev/null
    fi
}

if [[ -n $SQL_CLIENT ]]; then
    if [[ -n $DB && -n ${DB_CHECKED_LABEL:-} ]]; then
        db_ready=1
        db_checked=1
        info "подключение к БД: $DB_CHECKED_LABEL"
    elif [[ -z $DB ]]; then
        warn "база CDR не определена автоматически"
        if [[ -z ${ODBC_DETECTED_DSN:-} && ! -r ${CDRVIEWER_ODBC_CONF:-/etc/asterisk/res_odbc.conf} ]]; then
            info "файл /etc/asterisk/res_odbc.conf не найден или не читается"
        elif [[ -z ${ODBC_DETECTED_USER:-} || -z ${ODBC_DETECTED_PASS:-} ]]; then
            info "в /etc/asterisk/res_odbc.conf не найдены логин/пароль подключения (или DSN не указан в odbc.ini)"
        fi
        print_manual_db_help
    else
        warn "не удалось подключиться к БД $DB (${DB_SOURCE:-источник неизвестен})"
        if [[ -z ${DB_PASS:-} && -z ${ODBC_DETECTED_PASS:-} ]]; then
            info "пароль к БД не задан (ни в config.php, ни в res_odbc.conf/odbc.ini)"
        fi
        print_manual_db_help
    fi
else
    warn "клиент MariaDB/MySQL не найден (установите mariadb-client или mysql-client)"
fi

table_exists() {
    local table=$1
    [[ -n $DB && $db_ready == 1 ]] || return 1
    [[ $(sql "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$DB_ESC' AND TABLE_NAME='$table'") == 1 ]] && return 0
    # Fallback for restricted users: direct probe.
    [[ $(sql "SELECT 1 FROM \`$table\` LIMIT 0") == 1 ]] && return 0
    return 1
}

if [[ $db_ready == 1 ]]; then
    for table in cdr cel queue_log; do
        if table_exists "$table"; then
            ok "таблица $table есть"
        else
            case $table in
                cdr)
                    bad "нет таблицы cdr в базе $DB — без неё журнал не работает"
                    need_cdr=1
                    other=$(sql "SELECT GROUP_CONCAT(TABLE_SCHEMA) FROM information_schema.TABLES WHERE TABLE_NAME='cdr' AND TABLE_SCHEMA <> '$DB_ESC' AND TABLE_SCHEMA NOT IN ('mysql','information_schema','performance_schema','sys')" || true)
                    [[ -n $other ]] && info "таблица cdr найдена в другой базе: $other (задайте CDRVIEWER_DB=<имя>)"
                    ;;
                cel)
                    warn "нет таблицы cel (необязательно: карточка звонка будет без этапов, ответ по CDR)"
                    need_cel=1
                    ;;
                queue_log)
                    if [[ $has_queues == 1 ]]; then
                        warn "нет таблицы queue_log (необязательно: отчёты по очередям будут пусты; живой мониторинг работает через AMI и без неё)"
                        need_queue=1
                        other=$(sql "SELECT GROUP_CONCAT(TABLE_SCHEMA) FROM information_schema.TABLES WHERE TABLE_NAME = 'queue_log' AND TABLE_SCHEMA <> '$DB_ESC'" || true)
                        if [[ -n $other ]]; then
                            info "внимание: таблица queue_log найдена в другой базе ($other), а CDRViewer читает $DB"
                        fi
                    else
                        info "таблицы queue_log нет — очередей в Asterisk нет, она не нужна"
                    fi
                    ;;
            esac
        fi
    done
    check_rows() {
        local table=$1 column=$2 row count last
        row=$(sql "SELECT COUNT(*), IFNULL(DATE_FORMAT(MAX($column), '%Y-%m-%d %H:%i'), '—')
            FROM \`$table\` WHERE $column > NOW() - INTERVAL 1 DAY" || true)
        [[ -z $row ]] && return
        count=${row%%$'\t'*}
        last=${row##*$'\t'}
        if [[ ${count:-0} -gt 0 ]]; then
            ok "$table: за сутки $count, последняя запись $last"
        else
            case $table in
                cdr)
                    warn "cdr: за сутки записей нет — если не было звонков, это нормально; проверьте тестовым звонком"
                    ;;
                cel)
                    warn "cel: за сутки ничего не записано (необязательно)"
                    need_cel=1
                    ;;
                queue_log)
                    if [[ $has_queues == 1 ]]; then
                        warn "queue_log: за сутки ничего не записано (необязательно: отчёты по очередям будут пусты)"
                        need_queue=1
                    else
                        info "queue_log: за сутки ничего не записано — очередей в Asterisk нет"
                    fi
                    ;;
            esac
        fi
    }
    check_rows cdr calldate
    check_rows cel eventtime
    table_exists queue_log && check_rows queue_log time

    fill() {
        local column=$1 percent has_col
        has_col=$(sql "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='$DB_ESC' AND TABLE_NAME='cdr' AND COLUMN_NAME='$column'")
        if [[ $has_col == 0 ]]; then
            info "cdr.$column отсутствует в таблице cdr"
            return
        fi
        percent=$(sql "SELECT IF(COUNT(*) = 0, NULL, ROUND(100 * SUM($column IS NOT NULL AND $column <> '') / COUNT(*)))
            FROM cdr WHERE calldate > NOW() - INTERVAL 1 DAY" || true)
        [[ -n $percent && $percent != NULL ]] && info "cdr.$column заполнен у $percent% звонков за сутки"
    }
    fill linkedid
    fill uniqueid
    fill recordingfile
else
    info "таблицы и запись в БД не проверены."
    info "  Ручная проверка (от администратора СУБД):"
    info "  SELECT 'cdr' t, COUNT(*) c, MAX(calldate) last FROM ${DB:-asteriskcdrdb}.cdr WHERE calldate > NOW() - INTERVAL 1 DAY"
    info "  UNION ALL SELECT 'cel', COUNT(*), MAX(eventtime) FROM cel WHERE eventtime > NOW() - INTERVAL 1 DAY"
    info "  UNION ALL SELECT 'queue_log', COUNT(*), MAX(time) FROM queue_log WHERE time > NOW() - INTERVAL 1 DAY;"
fi

block_cdr() {
    local conn=${ODBC_CONN:-asterisk}
    cat <<BLOCK
=== ЧЕГО НЕ ХВАТАЕТ: запись CDR в базу (обязательно) ===
ЧТО: Asterisk не пишет строки звонков в таблицу cdr базы $DB.
ЗАЧЕМ: без CDR не работают журнал, аналитика, карточка звонка и статистика кабинетов.
ЕСЛИ НЕ НАСТРОИТЬ: сайт откроется, но журнал и отчёты будут пустыми.
ГДЕ НАСТРАИВАТЬ: /etc/odbc.ini, /etc/asterisk/res_odbc.conf,
                 /etc/asterisk/cdr_adaptive_odbc.conf, /etc/asterisk/cdr.conf.
БЭКАП ПЕРЕД ПРАВКОЙ:
  sudo cp /etc/asterisk/cdr.conf /etc/asterisk/cdr.conf.bak.\$(date +%F-%H%M)
  sudo cp /etc/asterisk/cdr_adaptive_odbc.conf /etc/asterisk/cdr_adaptive_odbc.conf.bak.\$(date +%F-%H%M)
  sudo cp /etc/asterisk/res_odbc.conf /etc/asterisk/res_odbc.conf.bak.\$(date +%F-%H%M)
  sudo cp /etc/odbc.ini /etc/odbc.ini.bak.\$(date +%F-%H%M) 2>/dev/null || true
КАК НАСТРОИТЬ ВРУЧНУЮ (дописать в существующие файлы, не заменять целиком):

  /etc/odbc.ini — DSN на MariaDB:
    [asterisk-cdr]
    Driver = MariaDB Unicode
    SERVER = 127.0.0.1
    DATABASE = $DB

  /etc/asterisk/res_odbc.conf — подключение:
    [$conn]
    enabled => yes
    dsn => asterisk-cdr
    username => asterisk_writer
    password => <секрет>
    pre-connect => yes

  /etc/asterisk/cdr_adaptive_odbc.conf:
    [cdrviewer]
    connection = $conn
    table = cdr
    alias start => calldate

  /etc/asterisk/cdr.conf, секция [general]:
    enable = yes
    unanswered = yes

ПРИМЕНИТЬ:
  asterisk -rx 'module reload res_odbc.so'
  asterisk -rx 'module reload cdr_adaptive_odbc.so'
  asterisk -rx 'core reload'
ПРОВЕРКА ПОСЛЕ: сделать тестовый звонок и повторить -> bash deploy/probe.sh
КАК СКРИПТОМ: install.sh конфиги Asterisk не меняет (живая АТС); правка вручную
по этому блоку. На FreePBX второй backend CDR не включайте.
BLOCK
}

block_cel() {
    local conn=${ODBC_CONN:-asterisk}
    cat <<BLOCK
=== ЧЕГО НЕ ХВАТАЕТ: запись CEL в базу (необязательно) ===
ЧТО: Asterisk не пишет события звонка в таблицу cel базы $DB.
ЗАЧЕМ: этапы звонка в карточке, точный ответ сотрудника, переводы.
ЕСЛИ НЕ НАСТРОИТЬ: журнал и аналитика работают; карточка звонка будет без
  этапов, ответ сотрудника определяется по резервному признаку CDR.
ГДЕ НАСТРАИВАТЬ: таблица cel, /etc/asterisk/cel.conf, /etc/asterisk/cel_odbc.conf.
БЭКАП ПЕРЕД ПРАВКОЙ:
  sudo cp /etc/asterisk/cel.conf /etc/asterisk/cel.conf.bak.\$(date +%F-%H%M) 2>/dev/null || true
  sudo cp /etc/asterisk/cel_odbc.conf /etc/asterisk/cel_odbc.conf.bak.\$(date +%F-%H%M) 2>/dev/null || true
КАК НАСТРОИТЬ ВРУЧНУЮ:
  1) если таблицы cel нет (из каталога cdrviewer; существующие таблицы не трогаются):
       $ADMIN_SQL $DB < deploy/sql/cel.sql
  2) /etc/asterisk/cel.conf, секция [general]:
       enable = yes
       events = ALL
       apps = all
  3) /etc/asterisk/cel_odbc.conf:
       [celviewer]
       connection = $conn
       table = cel
ПРИМЕНИТЬ:
  asterisk -rx 'module reload cel_odbc.so'
ПРОВЕРКА ПОСЛЕ: сделать тестовый звонок и повторить -> bash deploy/probe.sh
КАК СКРИПТОМ: install.sh конфиги Asterisk не меняет; правка вручную.
На FreePBX CEL включается в Advanced Settings, существующие cel*.conf не перезаписывать.
BLOCK
}

block_queue() {
    local conn=${ODBC_CONN:-asterisk}
    cat <<BLOCK
=== ЧЕГО НЕ ХВАТАЕТ: запись queue_log в базу (необязательно) ===
ЧТО: события очередей не пишутся в таблицу queue_log базы $DB.
ЗАЧЕМ: отчёты по очередям — время ожидания, брошенные клиентом, «Качество и потери».
ЕСЛИ НЕ НАСТРОИТЬ: журнал, аналитика по CDR, карточка звонка, записи, адресная
  книга, личные кабинеты и живой мониторинг очередей через AMI работают;
  пустыми будут только отчёты по очередям.
ГДЕ НАСТРАИВАТЬ: таблица queue_log, /etc/asterisk/extconfig.conf,
  /etc/asterisk/logger.conf.
БЭКАП ПЕРЕД ПРАВКОЙ:
  sudo cp /etc/asterisk/extconfig.conf /etc/asterisk/extconfig.conf.bak.\$(date +%F-%H%M)
  sudo cp /etc/asterisk/logger.conf /etc/asterisk/logger.conf.bak.\$(date +%F-%H%M)
КАК НАСТРОИТЬ ВРУЧНУЮ:
  1) если таблицы queue_log нет (из каталога cdrviewer; существующие cdr/cel
     и данные не затрагиваются). База берётся из строки «база:» выше — сейчас это $DB:
       $ADMIN_SQL $DB < deploy/sql/queue_log.sql
  2) /etc/asterisk/extconfig.conf, в существующую секцию [settings]:
       queue_log => odbc,$conn,queue_log
     ($conn — имя ODBC-подключения из asterisk -rx 'odbc show')
  3) /etc/asterisk/logger.conf, в существующую секцию [general]:
       queue_log = yes
       queue_log_to_file = yes
       queue_adaptive_realtime = yes
  Файлы уже есть на любой АТС; проверьте, что в них было:
       ls -l /etc/asterisk/extconfig.conf /etc/asterisk/logger.conf
       grep -n -A10 '^\[settings\]' /etc/asterisk/extconfig.conf
       grep -n -A15 '^\[general\]' /etc/asterisk/logger.conf
ПРИМЕНИТЬ (res_odbc кэширует структуру таблиц):
  sudo asterisk -rx 'module reload res_odbc.so'
  sudo asterisk -rx 'core reload'
ПРОВЕРКА ПОСЛЕ: сделать тестовый звонок в очередь -> bash deploy/probe.sh
КАК СКРИПТОМ: install.sh конфиги Asterisk не меняет; правка вручную.
Если очередей в Asterisk нет — этот шаг можно пропустить.
BLOCK
}

block_ami() {
    local has_config=0
    [[ -f $config ]] && has_config=1
    cat <<BLOCK
=== ЧЕГО НЕ ХВАТАЕТ: AMI-пользователь для сайта (необязательно) ===
ЧТО: нет пользователя AMI для CDRViewer (порт 5038, только localhost).
ЗАЧЕМ: через AMI сайт спрашивает живые очереди и статусы абонентов, ставит
  паузу оператору и запускает прослушивание/подсказку (ChanSpy).
ЕСЛИ НЕ НАСТРОИТЬ: журнал, аналитика, карточка звонка и записи работают;
  недоступны «Мониторинг», статусы в адресной книге, пауза и прослушивание.
ГДЕ НАСТРАИВАТЬ: /etc/asterisk/manager.conf или manager_custom.conf (FreePBX).
БЭКАП ПЕРЕД ПРАВКОЙ:
  sudo cp /etc/asterisk/manager.conf /etc/asterisk/manager.conf.bak.\$(date +%F-%H%M)
  sudo cp /etc/asterisk/manager_custom.conf /etc/asterisk/manager_custom.conf.bak.\$(date +%F-%H%M) 2>/dev/null || true
КАК НАСТРОИТЬ СКРИПТОМ (рекомендуется, безопасно):
  1) Сначала установите сайт: sudo bash install.sh --host=<адрес>
     install.sh создаст /etc/cdrviewer/config.php и /etc/cdrviewer/manager_cdrviewer.conf
     с ОДНИМ локальным пользователем '$AMI_USER' и одинаковым сгенерированным паролем.
     Сам install.sh НЕ изменяет /etc/asterisk/* (manager.conf, manager_custom.conf).
  2) Затем подключите AMI скриптом deploy/enable-ami.sh. Он делает бэкапы и не
     перезаписывает существующие конфиги: в обычном Asterisk копирует отдельный
     manager_cdrviewer.conf и добавляет только недостающую строку #include;
     на FreePBX дописывает/обновляет один размеченный блок в manager_custom.conf.
       sudo bash deploy/enable-ami.sh --dry-run    # посмотреть план
       sudo bash deploy/enable-ami.sh              # подключить и reload
BLOCK
    if [[ $has_config == 1 ]]; then
        cat <<BLOCK
КАК НАСТРОИТЬ ВРУЧНУЮ (пароль берите из config.php, ключ ami.secret):
  [$AMI_USER]
  secret = <из /etc/cdrviewer/config.php>
  deny = 0.0.0.0/0.0.0.0
  permit = 127.0.0.1/255.255.255.255
  read = call,system,reporting
  write = agent,originate,call,system,reporting
BLOCK
    else
        cat <<BLOCK
КАК НАСТРОИТЬ ВРУЧНУЮ (сайт ещё не установлен, config.php нет):
  Придумайте длинный случайный пароль (например: openssl rand -hex 16)
  и впишите его в manager.conf или manager_custom.conf:
  [$AMI_USER]
  secret = <придуманный пароль>
  deny = 0.0.0.0/0.0.0.0
  permit = 127.0.0.1/255.255.255.255
  read = call,system,reporting
  write = agent,originate,call,system,reporting
  Затем при установке сайта передайте тот же пароль:
    sudo bash install.sh --host=<адрес> --ami-secret=<этот пароль>
  (или после установки впишите его в /etc/cdrviewer/config.php, раздел ami.secret).
  Если пароль забыли — можно назначить новый: повторите секцию здесь и в
  manager.conf, выполните manager reload, затем обновите config.php и перезапустите сайт.
BLOCK
    fi
    cat <<BLOCK
ПРОВЕРКА ПОСЛЕ:
  asterisk -rx 'manager show user $AMI_USER' | head -12
  bash deploy/probe.sh
BLOCK
}

section "Чего не хватает и что с этим делать"
if [[ $need_cdr == 0 && $need_cel == 0 && $need_queue == 0 && $need_ami == 0 ]]; then
    if [[ $db_checked == 1 ]]; then
        ok "всё, что нужно продукту, уже включено"
    else
        info "модули и AMI проверены; таблицы и запись в БД не проверены (нет доступа к БД)"
    fi
else
    [[ $need_cdr == 1 ]] && { block_cdr; echo; }
    [[ $need_cel == 1 ]] && { block_cel; echo; }
    [[ $need_queue == 1 ]] && { block_queue; echo; }
    [[ $need_ami == 1 ]] && { block_ami; echo; }
    echo "После правок перечитайте нужное и повторите проверку:"
    if [[ $need_cdr == 1 || $need_cel == 1 || $need_queue == 1 ]]; then
        echo "  asterisk -rx 'module reload res_odbc.so'"
    fi
    if [[ $need_ami == 1 || $need_cdr == 1 || $need_cel == 1 || $need_queue == 1 ]]; then
        echo "  asterisk -rx 'manager reload'"
    fi
    echo "  bash deploy/probe.sh"
    echo "Права базы, config.php и остальные шаги — в INSTALL.md."
fi
if [[ $db_checked == 0 ]]; then
    cat <<'NEXT'
Доступ к БД не проверен — смотрите подсказки выше. Запустите от root, чтобы
прочитать /etc/cdrviewer/config.php или ODBC:
  sudo bash deploy/probe.sh
NEXT
fi

printf '\nИтог: %s ошибок, %s предупреждений. Скрипт только читает.\n' "$failed" "$warned"
[[ $failed -eq 0 ]]
