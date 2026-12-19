#!/usr/bin/env bash
# CDRViewer: safely connect the local AMI user to Asterisk.
# Never overwrites manager.conf or manager_custom.conf:
#   - regular Asterisk: copies manager_cdrviewer.conf, appends the #include line
#     to manager.conf only if missing;
#   - FreePBX: appends/updates one marked block in manager_custom.conf only.
# Existing files are backed up before any change; --dry-run changes nothing.
#
#   sudo bash deploy/enable-ami.sh --dry-run
#   sudo bash deploy/enable-ami.sh
#
# Options: --source=FILE, --asterisk-dir=DIR, --mode=regular|freepbx, --no-reload
set -euo pipefail

SOURCE=/etc/cdrviewer/manager_cdrviewer.conf
ASTERISK_DIR=/etc/asterisk
MODE=""
NO_RELOAD=0
DRY_RUN=0

for arg in "$@"; do
    case $arg in
        -h | --help)
            sed -n '2,14p' "$0" | sed 's/^# \{0,1\}//'
            echo
            echo "Опции: --dry-run, --source=ФАЙЛ, --asterisk-dir=КАТАЛОГ,"
            echo "       --mode=regular|freepbx, --no-reload"
            exit 0
            ;;
        --dry-run) DRY_RUN=1 ;;
        --no-reload) NO_RELOAD=1 ;;
        --source=*) SOURCE=${arg#*=} ;;
        --asterisk-dir=*) ASTERISK_DIR=${arg#*=} ;;
        --mode=regular) MODE=regular ;;
        --mode=freepbx) MODE=freepbx ;;
        *) echo "Неизвестная опция: $arg (см. --help)" >&2; exit 2 ;;
    esac
done

say() { printf '%s\n' "$*"; }
step() { printf '\n== %s\n' "$*"; }
die() { printf 'Ошибка: %s\n' "$*" >&2; exit 1; }

if [[ $DRY_RUN == 0 && $(id -u) -ne 0 ]]; then
    die "запустите от root: sudo $0 $*"
fi
[[ -e $SOURCE ]] || die "нет файла $SOURCE — сначала выполните install.sh"
[[ -r $SOURCE ]] || die "нет доступа на чтение $SOURCE — запустите с sudo (файл 640 root)"
[[ -d $ASTERISK_DIR ]] || die "каталог Asterisk не найден: $ASTERISK_DIR"

if [[ -z $MODE ]]; then
    if [[ -f /etc/freepbx.conf ]] || command -v fwconsole >/dev/null 2>&1; then
        MODE=freepbx
    else
        MODE=regular
    fi
fi

AMI_USER=$(awk '
    /^[[:space:]]*\[/ {
        sec = $0; sub(/^[[:space:]]*\[/, "", sec); sub(/\].*$/, "", sec)
        gsub(/^[[:space:]]+|[[:space:]]+$/, "", sec)
        if (sec != "") { print sec; exit }
    }' "$SOURCE")
[[ -n $AMI_USER ]] || die "в $SOURCE не найдена секция [пользователь]"
if ! [[ $AMI_USER =~ ^[A-Za-z0-9._@-]+$ ]]; then
    die "недопустимое имя AMI-пользователя в $SOURCE: $AMI_USER"
fi

detect_group() {
    local g=""
    if [[ -e "$ASTERISK_DIR/asterisk.conf" ]]; then
        g=$(stat -c '%G' "$ASTERISK_DIR/asterisk.conf" 2>/dev/null || true)
    fi
    if [[ -z $g || $g == UNKNOWN ]]; then
        g=$(stat -c '%G' "$ASTERISK_DIR" 2>/dev/null || true)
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

ASTERISK_GROUP=$(detect_group)
TS=$(date +%F-%H%M%S)
backup() {
    local file=$1
    [[ -f $file ]] || return 0
    local bak="$file.bak.$TS"
    local n=1
    while [[ -e $bak ]]; do
        bak="$file.bak.$TS-$n"
        n=$((n + 1))
    done
    if [[ $DRY_RUN == 1 ]]; then
        say "  [dry-run] будет создан бэкап: $bak"
    else
        cp -p "$file" "$bak"
        say "  бэкап: $bak"
    fi
}

step "Подключение AMI-пользователя $AMI_USER"
say "  Источник: $SOURCE"
say "  Каталог:  $ASTERISK_DIR"
say "  Режим:    $MODE"
say "  Действие: существующие manager.conf/manager_custom.conf не перезаписываются,"

extract_section() {
    awk -v user="$AMI_USER" '
        function trim(s) { gsub(/^[[:space:]]+|[[:space:]]+$/, "", s); return s }
        BEGIN { found = 0 }
        {
            line = $0
            if (line ~ /^[[:space:]]*\[/) {
                sec = line
                sub(/^[[:space:]]*\[/, "", sec)
                sub(/\].*$/, "", sec)
                sec = trim(sec)
                if (sec == user) { found = 1; print; next }
                if (found) exit
            }
            if (found) print
        }
    ' "$SOURCE"
}

has_section() {
    local file=$1 user=$2
    awk -v user="$user" '
        function trim(s) { gsub(/^[[:space:]]+|[[:space:]]+$/, "", s); return s }
        /^[[:space:]]*\[/ {
            sec = $0; sub(/^[[:space:]]*\[/, "", sec); sub(/\].*$/, "", sec)
            if (trim(sec) == user) { found = 1; exit }
        }
        END { exit(found ? 0 : 1) }
    ' "$file" 2>/dev/null
}

if [[ $MODE == regular ]]; then
    target="$ASTERISK_DIR/manager_cdrviewer.conf"
    include_file="$ASTERISK_DIR/manager.conf"
    [[ -f $include_file ]] || die "не найден $include_file — проверьте путь Asterisk (--asterisk-dir)"
    say "            в manager.conf добавляется только недостающая строка #include."
    if has_section "$include_file" "$AMI_USER"; then
        die "пользователь [$AMI_USER] уже определён прямо в $include_file; чтобы не создавать дубликат, ничего не изменено. Уберите старую секцию вручную или переустановите с другим --ami-user"
    fi
    step "Шаг 1. Файл $target"
    section_text=$(extract_section)
    [[ -n $section_text ]] || die "не удалось извлечь секцию [$AMI_USER] из $SOURCE"
    tmp_section=$(mktemp)
    chmod 600 "$tmp_section"
    trap 'rm -f "$tmp_section"' EXIT
    printf '%s\n' "$section_text" >"$tmp_section"
    if [[ -f $target ]] && cmp -s "$tmp_section" "$target"; then
        say "  файл уже совпадает с нужной секцией — не меняется"
        rm -f "$tmp_section"; trap - EXIT
    else
        backup "$target"
        if [[ $DRY_RUN == 1 ]]; then
            say "  [dry-run] будет записан $target (секция [$AMI_USER] из $SOURCE, root:$ASTERISK_GROUP, 640)"
            rm -f "$tmp_section"; trap - EXIT
        else
            install -o root -g "$ASTERISK_GROUP" -m 640 "$tmp_section" "$target"
            rm -f "$tmp_section"; trap - EXIT
            say "  создан/обновлён: $target (root:$ASTERISK_GROUP, 640)"
        fi
    fi

    step "Шаг 2. Строка #include в $include_file"
    if grep -Eq '^[[:space:]]*#include[[:space:]]+"?manager_cdrviewer\.conf"?[[:space:]]*(;.*)?$' "$include_file"; then
        say "  строка #include manager_cdrviewer.conf уже есть — не добавляется"
    else
        backup "$include_file"
        if [[ $DRY_RUN == 1 ]]; then
            say "  [dry-run] в конец $include_file будет добавлена строка: #include manager_cdrviewer.conf"
        else
            [[ -z $(tail -c 1 "$include_file") ]] || printf '\n' >>"$include_file"
            printf '#include manager_cdrviewer.conf\n' >>"$include_file"
            say "  добавлено в конец $include_file: #include manager_cdrviewer.conf"
        fi
    fi
else
    custom="$ASTERISK_DIR/manager_custom.conf"
    say "            в manager_custom.conf обновляется только блок CDRViewer."
    step "Шаг 1. Блок CDRViewer в $custom"
    section_text=$(extract_section)
    [[ -n $section_text ]] || die "не удалось извлечь секцию [$AMI_USER] из $SOURCE"
    if [[ ! -f $custom ]]; then
        if [[ $DRY_RUN == 1 ]]; then
            say "  [dry-run] будет создан $custom с блоком CDRViewer"
        else
            : >"$custom"
            chown root:"$ASTERISK_GROUP" "$custom" 2>/dev/null || true
            chmod 640 "$custom"
            say "  создан $custom"
        fi
    fi
    # Check for another [user] section outside our managed block.
    outside_dup=0
    if [[ -f $custom ]]; then
        outside_dup=$(awk -v user="$AMI_USER" '
            function trim(s) { gsub(/^[[:space:]]+|[[:space:]]+$/, "", s); return s }
            /^;[[:space:]]*>>> CDRViewer AMI begin/ { inblock = 1; next }
            /^;[[:space:]]*<<< CDRViewer AMI end/   { inblock = 0; next }
            !inblock && /^[[:space:]]*\[/ {
                sec = $0; sub(/^[[:space:]]*\[/, "", sec); sub(/\].*$/, "", sec)
                if (trim(sec) == user) { print 1; exit }
            }
        ' "$custom")
    fi
    if [[ $outside_dup == 1 ]]; then
        die "в $custom уже есть секция [$AMI_USER] вне блока CDRViewer; файл не изменён, поправьте вручную"
    fi
    block=$(printf '; >>> CDRViewer AMI begin >>>\n%s\n; <<< CDRViewer AMI end <<<\n' "$section_text")
    if [[ -f $custom ]] && grep -q '^;[[:space:]]*>>> CDRViewer AMI begin' "$custom"; then
        begin_n=$(grep -c '^;[[:space:]]*>>> CDRViewer AMI begin' "$custom" || true)
        end_n=$(grep -c '^;[[:space:]]*<<< CDRViewer AMI end' "$custom" || true)
        if [[ $begin_n != 1 || $end_n != 1 ]]; then
            die "в $custom найдены повреждённые метки блока CDRViewer (begin=$begin_n, end=$end_n); файл не изменён, поправьте вручную"
        fi
        if ! awk '
            /^;[[:space:]]*>>> CDRViewer AMI begin/ { begin_line = NR }
            /^;[[:space:]]*<<< CDRViewer AMI end/ { end_line = NR }
            END { exit (begin_line > 0 && end_line > begin_line ? 0 : 1) }
        ' "$custom"; then
            die "в $custom метка конца блока CDRViewer стоит раньше начала; файл не изменён"
        fi
        backup "$custom"
        if [[ $DRY_RUN == 1 ]]; then
            say "  [dry-run] блок CDRViewer в $custom будет обновлён (остальное содержимое сохранится)"
        else
            tmp=$(mktemp)
            clean=$(mktemp)
            chmod 600 "$tmp" "$clean"
            trap 'rm -f "$tmp" "$clean"' EXIT
            awk '
                BEGIN { inblock = 0 }
                /^;[[:space:]]*>>> CDRViewer AMI begin/ { inblock = 1; next }
                /^;[[:space:]]*<<< CDRViewer AMI end/   { inblock = 0; next }
                !inblock { print }
            ' "$custom" >"$tmp"
            awk 'NF { last = NR } { lines[NR] = $0 }
                END { for (i = 1; i <= last; i++) print lines[i] }' "$tmp" >"$clean"
            if [[ -s $clean ]]; then
                printf '\n' >>"$clean"
            fi
            printf '%s\n' "$block" >>"$clean"
            mode=$(stat -c '%a' "$custom" 2>/dev/null || echo 640)
            owner=$(stat -c '%U:%G' "$custom" 2>/dev/null || echo "root:$ASTERISK_GROUP")
            install -m "$mode" -o "${owner%%:*}" -g "${owner##*:}" "$clean" "$custom"
            rm -f "$tmp" "$clean"
            trap - EXIT
            say "  блок CDRViewer обновлён в $custom (остальные секции сохранены)"
        fi
    else
        backup "$custom"
        if [[ $DRY_RUN == 1 ]]; then
            say "  [dry-run] в конец $custom будет добавлен блок CDRViewer"
        else
            [[ ! -s $custom ]] || [[ -z $(tail -c 1 "$custom") ]] || printf '\n' >>"$custom"
            [[ ! -s $custom ]] || printf '\n' >>"$custom"
            printf '%s\n' "$block" >>"$custom"
            say "  блок CDRViewer добавлен в конец $custom (существующее содержимое сохранено)"
        fi
    fi
fi

if [[ $DRY_RUN == 1 ]]; then
    step "Это был --dry-run: ничего не изменено"
    exit 0
fi

if [[ $NO_RELOAD == 1 ]]; then
    step "Reload пропущен (--no-reload). Выполните вручную: asterisk -rx 'manager reload'"
    exit 0
fi

step "Перезагрузка AMI"
if command -v asterisk >/dev/null 2>&1; then
    if reload_out=$(asterisk -rx 'manager reload' 2>&1); then
        say "  выполнено: asterisk -rx 'manager reload'"
    else
        say "  ВНИМАНИЕ: asterisk -rx 'manager reload' завершился с ошибкой: $reload_out"
    fi
    if [[ $MODE == freepbx ]] && command -v fwconsole >/dev/null 2>&1; then
        if ! fwconsole reload >/dev/null 2>&1; then
            say "  ВНИМАНИЕ: fwconsole reload завершился с ошибкой"
        fi
    fi
    if asterisk -rx "manager show user $AMI_USER" 2>/dev/null | grep -q 'username'; then
        say "  OK: AMI-пользователь $AMI_USER виден в Asterisk"
    else
        say "  ВНИМАНИЕ: Asterisk не показывает пользователя $AMI_USER — проверьте конфиг и логи"
    fi
else
    say "  asterisk не найден в PATH; выполните manager reload на сервере АТС вручную"
fi
