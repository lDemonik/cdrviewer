# Развёртывание и обслуживание CDRViewer

CDRViewer подключается к работающему или новому Asterisk как отдельное
приложение. Основная пошаговая установка с предварительными проверками — в
[INSTALL.md](../INSTALL.md) и `install.sh`. Этот документ — подробный
справочник для ручной/нестандартной установки, удалённых серверов и тонкой
настройки. `deploy/probe.sh` и `deploy/check.php` предназначены для
диагностики: они не устанавливают приложение и не меняют конфигурацию, но
обращаются к работающим службам и выполняют диагностические запросы.
`deploy/enable-ami.sh` подключает AMI-пользователя с резервными копиями
изменяемых файлов и без перезаписи чужих секций manager-конфигов.

Примеры ниже для Ubuntu 24.04, PHP 8.3, MariaDB 10.11, Asterisk 20/22.
Пути, имена БД, адреса и пользователей замените своими. На существующей
станции не перезаписывайте файлы целиком: добавляйте нужные секции с учётом
текущих настроек. Для FreePBX и подобных систем используйте их механизмы
пользовательских конфигураций.

## 1. Зависимости и код

На веб-сервере нужны Linux, PHP 8.1+ (FPM и CLI), PDO MySQL, session,
json, ctype, pcre. POSIX нужен для локального восстановления admin.
Composer и Node.js для работы приложения не нужны.

Выберите **один** веб-сервер:

```bash
sudo apt update
sudo apt install php8.3-fpm php8.3-cli php8.3-mysql php8.3-common
sudo apt install nginx
# Либо вместо nginx:
# sudo apt install apache2
```

На сервере Asterisk для записи в БД нужны unixODBC, драйвер MariaDB и модули
`res_odbc`, `res_config_odbc`, `cdr_adaptive_odbc`, `cel_odbc`, `app_mixmonitor`.
У пакетного или собранного Asterisk состав модулей проверяйте отдельно.

```bash
sudo apt install unixodbc odbc-mariadb
# Только если БД размещается здесь и ещё не установлена:
# sudo apt install mariadb-server
```

Разместите код из Git или архива в `/var/www/cdrviewer`. Только `public/`
будет корнем сайта. Создайте конфигурацию и каталог данных:

```bash
sudo chown -R root:root /var/www/cdrviewer
sudo find /var/www/cdrviewer -type d -exec chmod 755 {} \;
sudo find /var/www/cdrviewer -type f -exec chmod 644 {} \;
sudo install -d -o root -g www-data -m 750 /etc/cdrviewer
sudo install -d -o root -g www-data -m 770 /var/lib/cdrviewer
sudo install -o root -g www-data -m 640 deploy/config.example.php /etc/cdrviewer/config.php
```

Команды из `deploy/` выполняются из корня проекта. Если FPM работает не как
`www-data`, используйте его пользователя и группу. Не давайте PHP права
изменять код или `config.php`. Пароли вводите в редакторе,
не передавайте их в аргументах команд и не добавляйте рабочие настройки в Git.

При переносе старого `data/` сохраните весь каталог, включая `operators.json`,
шаблоны и блокировки; задайте `data_dir` на него либо скопируйте с сохранением
владельцев. Не создавайте пустую замену рабочим кабинетам.

## 2. Таблицы и пользователи БД

БД может находиться на сервере АТС, веб-сервере или отдельном узле.
У Asterisk и CDRViewer должны быть разные пользователи БД.

Имя базы CDR может отличаться (например, `asteriskcdrdb` или `asterisk`):
его печатает `deploy/probe.sh` в строке `INFO база:` и подставляет `install.sh`.
Для новой базы выполните от администратора СУБД:

```sql
CREATE DATABASE asteriskcdrdb CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Создайте таблицы, выбрав нужную БД:

```bash
sudo mariadb asteriskcdrdb < deploy/sql/cdr.sql
sudo mariadb asteriskcdrdb < deploy/sql/cel.sql
sudo mariadb asteriskcdrdb < deploy/sql/queue_log.sql
```

Схемы находятся в этих трёх файлах. `cdr` содержит идентификаторы, время,
каналы, длительности, `userfield` и `recordingfile`; `cel` содержит этапы
с микросекундным временем, `uniqueid`, `linkedid`, `extra`; `queue_log` —
`time`, `callid`, очередь, агента, событие и `data1`–`data5`.
Индексы времени, uniqueid/linkedid и callid нужны для быстрого поиска.
На работающей станции, где Asterisk уже пишет CDR/CEL (обычный случай),
**ничего создавать не нужно** — `deploy/probe.sh` только проверяет
существующие таблицы и свежесть записей, а `db-grants.sql` от `install.sh`
добавляет лишь пользователя приложения и гранты, не меняя базу и данные.

`CREATE TABLE IF NOT EXISTS` **не обновляет** существующую схему. На рабочей
БД сначала сравните `SHOW CREATE TABLE` со схемами и сделайте бэкап;
недостающие поля и индексы добавляйте отдельной согласованной миграцией.
Не удаляйте старые таблицы ради установки.

### Пользователь БД приложения

Пример для локального подключения (пароли ниже замените в редакторе/защищённой
SQL-сессии):

```sql
CREATE USER 'cdrviewer'@'localhost' IDENTIFIED BY 'CHANGE_ME';
GRANT SELECT, UPDATE (userfield) ON asteriskcdrdb.cdr TO 'cdrviewer'@'localhost';
GRANT SELECT ON asteriskcdrdb.cel TO 'cdrviewer'@'localhost';
GRANT SELECT ON asteriskcdrdb.queue_log TO 'cdrviewer'@'localhost';
```

Приложению не нужны INSERT, DELETE, CREATE, ALTER, GRANT OPTION или доступ
к другим базам. Комментарии меняют только `cdr.userfield`.
При удалённой БД замените `localhost` на адрес **веб-сервера**; не используйте
`%` без необходимости. Настройте bind-address и межсетевой экран только для
нужных узлов. Текущий клиент не настраивает TLS БД: используйте защищённую
частную сеть/VPN или локальный защищённый туннель.

### Пользователь БД Asterisk

Если у АТС уже есть рабочая запись CDR/CEL, сохраните её.
Для новой интеграции пример минимальных прав записи:

```sql
CREATE USER 'asterisk_writer'@'localhost' IDENTIFIED BY 'OTHER_SECRET';
GRANT SELECT, INSERT ON asteriskcdrdb.cdr TO 'asterisk_writer'@'localhost';
GRANT SELECT, INSERT ON asteriskcdrdb.cel TO 'asterisk_writer'@'localhost';
GRANT SELECT, INSERT ON asteriskcdrdb.queue_log TO 'asterisk_writer'@'localhost';
```

При удалённой БД здесь указывают адрес **АТС**, не веб-сервера.

## 3. Asterisk: запись в БД

### ODBC

Имя драйвера найдите через `odbcinst -q -d`, пример `/etc/odbc.ini`:

```ini
[asterisk-cdr]
Driver = MariaDB Unicode
SERVER = 127.0.0.1
PORT = 3306
DATABASE = asteriskcdrdb
CHARSET = utf8mb4
```

`/etc/asterisk/res_odbc.conf`:

```ini
[asterisk]
enabled => yes
dsn => asterisk-cdr
username => asterisk_writer
password => OTHER_SECRET
pre-connect => yes
```

Файлы с паролями должны читаться Asterisk, но не PHP и посторонними
пользователями, например `root:asterisk 640`.

### CDR

`/etc/asterisk/cdr.conf`, дополнения в `[general]`:

```ini
[general]
enable = yes
unanswered = yes
```

`/etc/asterisk/cdr_adaptive_odbc.conf`:

```ini
[cdrviewer]
connection = asterisk
table = cdr
alias start => calldate
```

Не включайте второй backend, пишущий те же CDR в ту же таблицу.
Для группировки нескольких строк звонка нужны заполненные `uniqueid`
и `linkedid`. Пользовательское поле `recordingfile` задаёт dialplan.

### CEL

`/etc/asterisk/cel.conf`:

```ini
[general]
enable = yes
events = ALL
apps = all
```

`/etc/asterisk/cel_odbc.conf`:

```ini
[celviewer]
connection = asterisk
table = cel
```

CEL нужен для точного ответа оператора, этапов и переводов. Без него
приложение использует только доступные CDR и события очереди.

### queue_log

В существующую секцию `[settings]` `/etc/asterisk/extconfig.conf`:

```ini
[settings]
queue_log => odbc,asterisk,queue_log
```

В `[general]` `/etc/asterisk/logger.conf`:

```ini
[general]
queue_log = yes
queue_log_to_file = yes
queue_adaptive_realtime = yes
```

После создания таблиц и настройки модулей в согласованное время:

```bash
sudo asterisk -rx 'module reload res_odbc.so'
sudo asterisk -rx 'module reload cdr_adaptive_odbc.so'
sudo asterisk -rx 'module reload cel_odbc.so'
sudo asterisk -rx 'core reload'
sudo asterisk -rx 'odbc show'
sudo asterisk -rx 'module show like odbc'
```

Если модуль ещё не загружен, загрузите его через `module load <имя>.so`
и проверьте `modules.conf`. После создания `queue_log` обязательно
перечитайте `res_odbc.so`: модуль кэширует структуру таблиц.
На работающей станции учитывайте влияние reload на её конфигурацию;
CDRViewer сам эти команды не выполняет.

Сделайте тестовый звонок через существующий dialplan/очередь и проверьте
появление строк во всех трёх таблицах. Наличие таблиц само по себе
не означает, что Asterisk пишет в них.

### Записи MixMonitor

Пример подпрограммы dialplan для WAV без внешних конвертеров:

```ini
[sub-record]
exten => s,1,GotoIf($["${REC_STARTED}" = "1"]?done)
 same => n,Set(__REC_STARTED=1)
 same => n,Set(CDR(recordingfile)=${UNIQUEID}.wav)
 same => n,MixMonitor(/rec/${UNIQUEID}.wav,b)
 same => n(done),Return()
```

Вызывайте `Gosub(sub-record,s,1)` на входящем канале до Dial/Queue.
Каталог `/rec` создаётся заранее и доступен Asterisk на запись.
В БД хранится относительный путь, в `config.php` — корневой каталог.
Для подкаталогов их заранее создаёт инфраструктура записи.
CDRViewer не создаёт каталоги и не запускает конвертацию.

Веб-пользователю нужны чтение файлов и проход по каталогам, не запись.
Права/ACL и наследование для новых записей задайте с учётом пользователя
Asterisk и политики хранения. При удалённой АТС смонтируйте каталог записей
на веб-сервере только для чтения. Без монтирования журнал работает, аудио нет.
Пустой `recordings` в настройках отключает прослушивание.
Аудио отдаётся только PHP, не создавайте alias веб-сервера на `/rec`.

## 4. AMI

AMI нужен живым виджетам, паузе, прослушиванию и звонкам из адресной книги
(кнопка «Позвонить»). Для одного журнала его можно не настраивать. Пользователя создаёт администратор, не приложение.

Так как сайт и Asterisk обычно на одном сервере, достаточно **одного**
локального AMI-пользователя с объединёнными правами:

```ini
[general]
enabled = yes
webenabled = no
bindaddr = 127.0.0.1
port = 5038

[cdrviewer]
secret = CHANGE_ME
deny = 0.0.0.0/0.0.0.0
permit = 127.0.0.1/255.255.255.255
read = call,system,reporting
write = agent,originate,call,system,reporting
```

| Права | Для чего |
| --- | --- |
| `reporting`, `system` | `QueueStatus`, `PJSIPShowEndpoints`, `DeviceStateList`, `Getvar`, `CoreShowChannels` |
| `agent` | `QueuePause` — пауза оператора в личном кабинете |
| `call`, `originate` | `ChanSpy` — прослушивание и подсказка; `Originate` — звонок из адресной книги |

Звонок из адресной книги использует `Originate` с `Channel: PJSIP/<свой номер>` и приложением `Dial` на выбранный PJSIP-эндпоинт: сначала звонит сотруднику, после ответа — абоненту. Прямой `Dial(PJSIP/...)` обходит обычный dialplan станции (переадресации, группы вызова, MixMonitor и т.п.); для стандартных числовых PJSIP-эндпоинтов дополнительный dialplan не нужен, но при нестандартной маршрутизации проверьте поведение на тестовой станции. Сервер разрешает только реальные PJSIP-эндпоинты из свежего списка абонентов (числовое имя эндпоинта может оказаться транком или служебным устройством — проверьте назначение) и ограничивает частоту: не чаще одного раза в 2 секунды и не более 10 попыток за 5 минут на аккаунт. При прямом `Originate` поля контекста и `dst` в CDR могут отличаться от обычного внутреннего звонка — проверьте направление звонка и запись на тестовой АТС.

Права `command`, `all` и `config` приложению не нужны. Пользователь ограничен
`permit = 127.0.0.1`, пароль передаётся в `config.php` (`ami.username`,
`ami.secret`). `install.sh` создаёт готовый
`/etc/cdrviewer/manager_cdrviewer.conf` с тем же паролем. Безопасно подключить
его можно скриптом `deploy/enable-ami.sh` (с бэкапами, `--dry-run` для плана):
он добавляет `#include manager_cdrviewer.conf` в `manager.conf` или блок в
`manager_custom.conf` на FreePBX, не перезаписывая существующие файлы.
Права файлов, например `root:asterisk 640`.

```bash
sudo asterisk -rx 'manager reload'
sudo asterisk -rx 'manager show user cdrviewer'
```

Если нужен более строгий доступ, секция `ami` поддерживает раздельные
`control_username` / `control_secret` (пауза, `write = agent`) и
`monitor_username` / `monitor_secret` (прослушивание и звонки из адресной книги,
`read = call,system,reporting`, `write = originate,call,system,reporting`). Если эти ключи отсутствуют,
используется основной `ami.username` / `ami.secret`.

Для удалённой АТС: `bindaddr` — её частный адрес; `permit` — точный адрес
веб-сервера, порт 5038 разрешён только ему. В `config.php` укажите адрес АТС.
AMI передаёт пароль и события без шифрования: используйте частную сеть/VPN
или локальный защищённый туннель. Не открывайте AMI в Интернет.

## 5. config.php

Все подключения, секреты и пути находятся в `/etc/cdrviewer/config.php`.
Заполните образец `deploy/config.example.php`:

- `db`: name, user, password, host/port либо socket (socket имеет приоритет).
- `ami`: host/port, username/secret — один локальный пользователь для очередей,
  паузы и прослушивания. Необязательные `control_username`/`control_secret` и
  `monitor_username`/`monitor_secret` позволяют разделить роли; если их нет,
  используется основной пользователь.
- `recordings`: локальный корень записей либо пустая строка.
- `data_dir`: записываемый каталог кабинетов и шаблонов вне `public/`.
- `backup_dir`: каталог серверных резервных копий проекта, по умолчанию
  `/var/backups/cdrviewer`. Должен быть абсолютным путём вне `public/`, кода,
  `data_dir`, каталога конфигурации и записей; рекомендуемые права
  `root:web_group`, 770. Создать для существующей установки:
  `sudo install -d -o root -g www-data -m 770 /var/backups/cdrviewer`
  (подставьте фактического пользователя PHP-FPM).
- `backup_keep`: сколько последних серверных копий хранить, от 1 до 100
  (по умолчанию 10). Автоудаление затрагивает только копии, созданные через
  панель и зарегистрированные в её индексе; чужие файлы не удаляются.

В кабинете администратора блок «Обслуживание» создаёт архив только из файлов
проекта (код, `config.php`, сгенерированные файлы и JSON-данные кабинетов) без
базы данных, `/etc/asterisk` и записей разговоров; в панели показывается путь
`backup_dir`, а зарегистрированные копии можно скачать или удалить. Архив
содержит пароли и хеши — см. [SECURITY.md](../SECURITY.md). Проверка версии обращается к GitHub
Releases/тегам; команда обновления показывается для ручного запуска под root.
Подробности и восстановление — в [INSTALL.md](../INSTALL.md).

Другой основной конфиг задаётся `CDRVIEWER_CONFIG`. Для CLI:

```bash
sudo -u www-data env CDRVIEWER_CONFIG=/srv/cdrviewer/config.php php deploy/check.php
```

Для сайта задайте тот же путь в конфигурации FPM/виртуального хоста.
`CDRVIEWER_DATA_DIR` при наличии переопределяет `data_dir`, в основном
для изолированных тестов. Не храните пароли в переменных веб-запроса.

### Автопоиск очередей и абонентов

CDRViewer не читает `pjsip.conf`, `sip.conf` или `queues.conf` напрямую.
Он спрашивает Asterisk через AMI:

- `QueueStatus` без имени очереди возвращает все очереди и участников.
- `PJSIPShowEndpoints` возвращает все PJSIP-эндпоинты с учётом includes,
  шаблонов и realtime.
- `Getvar PJSIP_ENDPOINT(<номер>,callerid)` даёт имя абонента.
- `DeviceStateList`, `Getvar DEVICE_STATE` и `CoreShowChannels` дают состояния.

Отдельный `monitoring.php` не нужен. Имена задаются в Asterisk:
`callerid` в `pjsip.conf` и `membername` в `queues.conf`. AMI-пользователю
нужны `read = call,system,reporting`, `write = reporting,system` (у единого
пользователя также `agent` и `originate`). Автопоиск рассчитан на PJSIP;
для chan_sip потребуется отдельная поддержка `SIPpeers`, если такая станция
появится.

## 6. Веб-сервер

Выберите nginx **или** Apache2. Корень сайта всегда только `public/`.
Журнал, аналитика и записи не требуют входа. Ограничьте сайт доверенной
сетью/VPN, настройте HTTPS до передачи рабочих паролей.
Примеры ниже показывают виртуальный хост HTTP; сертификаты и сетевые
ограничения добавляет администратор. Не отключайте чужие сайты.

### nginx + PHP-FPM

`/etc/nginx/sites-available/cdrviewer`:

```nginx
server {
    listen 80;
    server_name cdrviewer.example;
    root /var/www/cdrviewer/public;
    index index.php;
    autoindex off;
    client_max_body_size 16k;

    # Пример: разрешите свою сеть, затем запретите остальные адреса.
    # allow 192.0.2.0/24;
    # deny all;

    location ~ /\. { deny all; }
    location / { try_files $uri $uri/ =404; }
    location ~ \.php$ {
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        # Для нестандартного пути:
        # fastcgi_param CDRVIEWER_CONFIG /srv/cdrviewer/config.php;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_read_timeout 60s;
    }
}
```

```bash
sudo ln -s /etc/nginx/sites-available/cdrviewer /etc/nginx/sites-enabled/cdrviewer
sudo nginx -t
# Только после успешной проверки:
sudo systemctl reload nginx
```

### Apache2 + PHP-FPM

```bash
sudo a2enmod proxy_fcgi setenvif
sudo a2enconf php8.3-fpm
```

`/etc/apache2/sites-available/cdrviewer.conf`:

```apache
<VirtualHost *:80>
    ServerName cdrviewer.example
    DocumentRoot /var/www/cdrviewer/public
    DirectoryIndex index.php
    <Directory /var/www/cdrviewer/public>
        Options -Indexes
        AllowOverride None
        Require all granted
        # Вместо Require all granted для закрытой сети:
        # Require ip 192.0.2.0/24
    </Directory>
    <FilesMatch "^\.">
        Require all denied
    </FilesMatch>
    <FilesMatch "\.php$">
        SetHandler "proxy:unix:/run/php/php8.3-fpm.sock|fcgi://localhost"
    </FilesMatch>
    # Для нестандартного конфига:
    # ProxyFCGISetEnvIf "true" CDRVIEWER_CONFIG "/srv/cdrviewer/config.php"
    LimitRequestBody 16384
</VirtualHost>
```

```bash
sudo a2ensite cdrviewer
sudo apache2ctl configtest
# Только после успешной проверки:
sudo systemctl reload apache2
```

Путь сокета уточните в pool-конфиге FPM. Не включайте одновременно nginx
и Apache на одном порту/адресе. Проверьте `date.timezone` в FPM и CLI:
ОС, Asterisk и БД должны согласованно записывать и читать время.

## 7. Чек-лист и первый вход

```bash
sudo -u www-data php deploy/check.php --url=http://cdrviewer.example/
```

Проверяется PHP, доступ к коду/конфигам/данным, подключение к БД, поля
и индексы таблиц, свежесть данных, гранты, время СУБД, доступность записей,
AMI, выбранные очереди и устройства, HTTP и закрытые служебные пути.
Проверка выводит количества, но не строки звонков, секреты и контакты.
Без `--url` HTTP-проверки пропускаются. CLI и FPM могут иметь разные ini:
проверка CLI не заменяет проверку сайта.

Ошибки дают код выхода 1, предупреждения — 0. Пустая таблица или неизвестное
устройство требуют тестового звонка/проверки АТС, не переустановки приложения.
Проверка ничего не создаёт, не выдаёт права и не отправляет команды управления.
Пользователь паузы проверяется только входом; `write = agent` сверяется
вручную, затем паузу проверяют в кабинете на тестовом номере.

До открытия сайта пользователям создайте admin через «Войти», затем кабинеты
и привязки номеров. Проверьте журнал, карточку, запись с перемоткой,
живые статусы, тестовую паузу и возврат на линию.

## 8. Обновление и переход со старой установки

1. Сохраните БД, `/etc/cdrviewer`, каталог данных и конфигурацию веб-сервера.
2. Обновляйте сначала тестовую копию; выполните проверки из раздела
   [«Тесты и проверки»](../docs/development.md#тесты-и-проверки).
3. Обновите код и проверьте `php -l`, затем чек-лист и сайт.
4. Не заменяйте рабочие конфиги примерами и не удаляйте `operators.json`.
5. Для отката используйте сохранённый релиз и соответствующий ему конфиг.

При переходе с прежнего установщика до обновления рабочего кода:

- Перенесите старые dsn/user/password в секцию `db` нового config.php.
  Старый формат не поддерживается. Сохраните путь записей и существующий data_dir.
- Перенесите host/port и пары логин/секрет из `ami.php` в секцию `ami`.
- Проверьте, что PJSIP-эндпоинты и очереди видны в Asterisk: CDRViewer
  обнаруживает их через AMI автоматически.
- AMI-пользователю задайте `read = call,system,reporting`, `write = agent,originate,call,system,reporting`, выполните `manager reload`.
- После проверки удалите старый `/etc/cdrviewer/monitoring.php`: он больше
  не используется.
- Остановите старый сборщик:
  `sudo systemctl disable --now cdrviewer-extensions.timer`,
  затем `sudo systemctl stop cdrviewer-extensions.service`.
  После бэкапа вручную удалите только его unit-файлы и скрипт, выполните
  `systemctl daemon-reload`. Root-опрос АТС больше не нужен.
- После успешной проверки уберите старые `ami.php` и `install.conf` из
  рабочего каталога конфигурации в защищённый бэкап. Чужие AMI-конфиги не трогайте.
- Существующую очистку истории пересматривайте отдельно, она не включается
  и не выключается приложением.

## 9. Необязательная очистка истории

Приложение не удаляет историю и аудиозаписи. Срок хранения определяет
администратор. `history-cleanup.sh`, `retention.conf`, `cron-cdrviewer` —
необязательные примеры ручного обслуживания, не часть установки.

Скрипт удаляет старые строки cdr/cel/queue_log порциями по 5000, но не аудио.
Имя БД берётся из `config.php` (`db.name`) либо `CDRVIEWER_RETENTION_DB`;
учётные данные и адрес — из настроек CLI `mariadb`, **не** из PHP-конфига.
Запускайте от отдельного пользователя обслуживания с DELETE, не от PHP;
для удалённой БД задайте защищённый `~/.my.cnf` этого пользователя.

Перед включением: бэкап, проверка адреса/БД CLI, часового пояса MariaDB,
дней хранения и результата dry-run:

```bash
sudo install -m 600 deploy/retention.conf /etc/cdrviewer/retention.conf
sudo bash deploy/history-cleanup.sh --dry-run
# Только после проверки и отдельного решения включите расписание:
# sudo install -m 644 deploy/cron-cdrviewer /etc/cron.d/cdrviewer
```

Путь проекта в cron замените своим. `CDRVIEWER_RETENTION_CONF` задаёт другой
retention.conf. Если скрипт скопирован вне проекта, задайте
`CDRVIEWER_APP_DIR` или явно `CDRVIEWER_RETENTION_DB`.
База и записи могут иметь разные сроки хранения; удалением аудио управляйте
отдельно. Результат очистки — syslog с тегом `cdrviewer-history`.

## 10. Сброс забытого пароля admin

По SSH с интерактивным терминалом:

```bash
sudo bash /var/www/cdrviewer/deploy/reset-admin.sh
```

Под root sudo не нужен, для удалённого запуска используйте `ssh -t`.
Скрипт сам определяет путь приложения, читает `data_dir` из config.php
и дважды запрашивает новый пароль без отображения ввода.
Аргументы и неинтерактивный ввод запрещены.
Не передавайте пароль через командную строку, env или файл, не включайте
`bash -x`. Минимум 4 символа, максимум 200 байт; используйте длинный пароль.

Меняются только хеш и токен сеансов существующего admin. Остальные кабинеты,
имя, номер и шаблоны сохраняются. Старые сеансы admin отклоняются следующим
запросом. При ошибке/отмене пароль не меняется. Перезапуск не нужен.
Ограничение после неудачных входов сохраняется до 15 минут.

Нужны Bash, PHP CLI с POSIX, root, терминал и существующий operators.json.
Скрипт сохраняет владельца/группу файла и права 660, использует блокировку
и атомарную замену. Он не создаёт отсутствующего admin, не обращается к AMI
или БД. Не удаляйте operators.json ради восстановления.

Для нестандартного конфига:

```bash
sudo env CDRVIEWER_CONFIG=/srv/cdrviewer/config.php bash /opt/cdrviewer/deploy/reset-admin.sh
```

Проверки на временных данных: `php tests/auth.test.php` и
`sudo python3 tests/reset_admin_test.py`.
