# Разработка CDRViewer

## Структура

```text
public/            веб-корень: index.php, api.php, queue.php, cabinet.php, recording.php, comment.php
public/assets/     app.js, domain.js, styles.css
resources/         dashboard.html (шаблон интерфейса)
src/               PHP-логика: CDR, CEL/history, AMI, авторизация, доступ, отделы, шаблоны, backup, release
deploy/            probe.sh, check.php, enable-ami.sh, update.sh, SQL-схемы и справочник
tests/             Node.js UI/доменные тесты и PHP-тесты
install.sh         установщик
VERSION            версия приложения MAJOR.MINOR.PATCH
CHANGELOG.md       история версий
```

Composer, фреймворки и сборка не используются: только PHP 8.1+, MariaDB/MySQL,
веб-сервер и ванильный JS.

## Как устроено

- **Журнал звонков** склеивает CDR-плечи в один логический звонок по `linkedid`
  (или `uniqueid`/`id`), учитывает CEL и `queue_log` для определения ответа
  сотрудника, очереди и завершения. Подробности — `src/cdr.php`, `src/history.php`,
  `src/incoming.php`.
- **Аналитика** имеет полный профиль `cdr_analytics()` и облегчённый
  `profile=dashboard`, который считает только показатели дашборда и не трогает
  CEL/`queue_log` для исходящих и внутренних звонков. Значения обоих профилей
  должны совпадать для отображаемых метрик.
- **Живые данные** (очереди, абоненты, прослушивание ChanSpy, подсказка в
  разговор) получаются через AMI (`src/ami.php`, `src/monitor.php`). Звонки из
  адресной книги (`src/callback.php`) через `Originate`/`Dial` доступны
  залогиненному пользователю с привязанным номером; цель проверяется по
  свежему списку настоящих PJSIP-эндпоинтов, действует отдельный лимит
  `callback-attempts.json`. AMI необязателен: журнал, аналитика и записи
  работают без него.
- **Доступ к разделам** (`src/access.php`) хранится в `data/access.json` и
  проверяется на каждом API-эндпоинте. Защищённые запросы используют сессию
  PHP; после проверки доступа блокировка сессии освобождается, чтобы долгая
  аналитика не блокировала другие вкладки.
- **Отделы** (`src/departments.php`) — дерево в `data/departments.json`; старый
  плоский формат мигрирует при первом сохранении. Запись идёт под `flock`.
- **Хранилища JSON** (`src/auth.php`) пишутся атомарно через временный файл и
  `rename()`, с общим лимитом 1 МиБ на чтение и запись.
- **Обслуживание** (`src/maintenance.php`, `src/backup.php`, `src/release.php`):
  резервная копия собирается из положительного списка `resources/backup-files.txt`,
  `config.php` и четырёх JSON-хранилищ в приватный снимок; manifest фиксирует
  размеры и SHA-256 файлов, проверяются gzip и состав tar, а сохранённый архив
  сверяется с индексом по SHA-256; серверные копии хранятся в `backup_dir` с индексом
  `.cdrviewer-backups.json` и ограничением `backup_keep`. Проверка версии
  использует GitHub Releases, затем теги; результат кэшируется на 10 минут.
  Обновление из веба не запускается — показывается только команда для root.
  При добавлении файлов дистрибутива обновляйте `resources/backup-files.txt`.
  `resources/backup-files.txt` должен включать сам себя. Серверные копии
  скачиваются и удаляются только по индексу после проверки размера и SHA-256.
  Выбранная вкладка сохраняется в URL-хэше и восстанавливается при загрузке.

## Релизы и теги

- Стабильный выпуск получает версию `MAJOR.MINOR.PATCH` в `VERSION`, `package.json`, `CHANGELOG.md` и README.
- После проверок создаётся аннотированный тег `vX.Y.Z` и публикуется (push) в GitHub. Workflow `.github/workflows/release.yml` на push в `main`/тег `v*` и по `workflow_dispatch` создаёт отсутствующие GitHub Releases с заметками из `CHANGELOG.md` (существующие релизы не изменяет) и помечает самый новый стабильный тег как latest. Кнопка проверки версии читает Releases/latest, а при их отсутствии — теги.
- Архив кода для тега GitHub формирует автоматически; команда обновления в интерфейсе использует именно тег, а не ветку `main`.

## Версии

- Версия приложения хранится в `VERSION` и подставляется `public/index.php` в
  подвал и `<meta name="app-version">`.
- Выпуск патч-версии: обновить `VERSION`, `package.json`, `CHANGELOG.md`.
- При изменении `styles.css`, `app.js` или `domain.js` поднять версии в
  `resources/dashboard.html` (и импорте `domain.js` в `app.js`), а также в
  тестах, где они закреплены.
- Тесты версии: `tests/version.test.mjs`, `tests/settings.test.php`.

## Тесты и проверки

```bash
npm test                              # Node.js >= 20
node --check public/assets/app.js
php tests/settings.test.php           # и остальные tests/*.test.php без incoming_db
for f in install.sh deploy/*.sh; do bash -n "$f"; done
```

`tests/incoming_db.test.php` требует отдельную тестовую БД и
`CDRVIEWER_TEST_TEMP_TABLES=1`; на реальной станции его не запускать.
`tests/reset_admin_test.py` предназначен для локального восстановления пароля
`admin` и требует root.

Клиентские тесты вырезают фрагменты `app.js` по строкам, поэтому порядок
функций и формулировки в некоторых местах важны — смотрите комментарии в
`tests/*.test.mjs`.

## Вёрстка

Для интерфейса используется единая система отступов в
`public/assets/styles.css`:

- `--ui-gap` — между панелями и виджетами;
- `--ui-pad` — внутренние отступы панелей;
- `--ui-control-gap` — между контролами в строке;
- `--ui-button-height`, `--ui-button-pad-x` — обычные кнопки;
- `--space-1..5` — шкала для новых значений.

Новые разовые `margin`/`padding`/`gap` не добавлять; для исключений
использовать существующие плотные строки таблиц и компактные режимы.

## Персональный доступ к журналу

- `src/journal_access.php` — режимы, валидатор масок, структура правил и область доступа.
- `src/call_participants.php`, `src/call_access.php` — подтверждённые участники логического звонка и единая проверка доступа к звонку/полям.
- Правила хранятся в `data/operators.json` (`journalPolicy` и `journalAccess` у пользователей); переключатель режима меняется через действие `saveJournalMode`, права — через `saveUser`, предпросмотр — `previewJournalAccess`.
- При активном персональном режиме повреждённые правила закрывают доступ, а не открывают журнал.
- Тесты: `tests/journal_access.test.php`, `tests/journal_policy_api.test.php`, `tests/call_participants.test.php`, `tests/journal_access_ui.test.mjs`.
