# Участие в разработке

1. Сделайте fork репозитория и создайте ветку от `main`.
2. Установите Node.js >= 20 (для клиентских тестов) и PHP 8.1+ (для серверных).
3. Перед PR запустите проверки:

```bash
npm test
node --check public/assets/app.js
for f in tests/*.test.php; do
  case "$f" in *incoming_db*) continue;; esac
  php "$f"
done
for f in install.sh deploy/*.sh; do
  bash -n "$f" || exit 1
done
```

4. Не коммитьте `config.php`, `data/`, реальные номера, записи разговоров,
   SSH-ключи, дампы БД и архивы. В тестах, примерах и скриншотах в
   `docs/screenshots/` используйте только заведомо демонстрационные данные.
   О проблемах безопасности сообщайте по [SECURITY.md](SECURITY.md), а не в
   открытых issue.
5. Для изменений интерфейса придерживайтесь правил из
   [docs/development.md](docs/development.md) и обновляйте версии ассетов при
   изменении CSS/JS.
6. Опишите в PR, что изменено и как проверено.
