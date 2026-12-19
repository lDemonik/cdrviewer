#!/bin/bash
# Local recovery only. Passwords travel to PHP through a pipe, never arguments.
set -euo pipefail
APP="$(cd "$(dirname "$0")/.." && pwd)"

if [[ "$#" -ne 0 ]]; then
    echo 'Аргументы не принимаются. Запуск: sudo bash deploy/reset-admin.sh' >&2
    exit 1
fi
if [[ "$EUID" -ne 0 ]]; then
    echo 'Запустите скрипт через sudo или от root' >&2
    exit 1
fi
if [[ ! -t 0 || ! -t 2 ]]; then
    echo 'Нужен интерактивный терминал SSH. Передача пароля через аргументы или stdin запрещена' >&2
    exit 1
fi
# The data directory may be set in the server config, not only in CDRVIEWER_DATA_DIR.
DATA="$(php -r 'require $argv[1] . "/src/auth.php"; echo cdr_data_dir();' "$APP")"
if [[ ! -f "$DATA/operators.json" || -L "$DATA/operators.json" ]]; then
    echo 'Обычный файл operators.json не найден. Сначала создайте admin через сайт' >&2
    exit 1
fi
php -r 'exit(extension_loaded("posix") ? 0 : 1);' || {
    echo 'Нужен PHP CLI с расширением POSIX' >&2
    exit 1
}
trap 'printf "\nСброс отменён\n" >&2; exit 130' INT TERM HUP
IFS= read -r -s -p 'Новый пароль admin: ' password
printf '\n' >&2
IFS= read -r -s -p 'Повторите пароль: ' confirmation
printf '\n' >&2
if [[ "$password" != "$confirmation" ]]; then
    echo 'Пароли не совпадают. Изменений нет' >&2
    exit 1
fi
printf '%s\n' "$password" | php -r '
require $argv[1] . "/src/auth.php";
try {
    $file = cdr_data_dir() . "/operators.json";
    $info = stat($file);
    if ($info === false || is_link($file)) {
        throw new RuntimeException("Файл кабинетов недоступен");
    }
    // Keep the existing owner/group on atomic replacement and on new lock files.
    if (!posix_setegid($info["gid"]) || !posix_seteuid($info["uid"])) {
        throw new RuntimeException("Не удалось сохранить владельца файла кабинетов");
    }
    $password = stream_get_contents(STDIN, 202);
    if ($password === false || !str_ends_with($password, "\n") || strlen($password) > 201) {
        throw new DomainException("Пароль: от 4 до 200 символов");
    }
    cdr_admin_password_reset(substr($password, 0, -1));
    echo "Пароль admin изменён. Старые сеансы admin завершены\n";
} catch (Throwable $error) {
    fwrite(STDERR, "Ошибка: " . $error->getMessage() . "\n");
    exit(1);
}
' "$APP"
