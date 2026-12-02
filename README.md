# Серверная часть системы управления складом

Локальный веб-прототип на PHP 8.4 и SQLite для адресного складского учёта (приход, расход, перемещение, остатки и журнал операций с ролевым доступом).

## 1. Системные требования

- **PHP 8.4** с расширениями `PDO` и `pdo_sqlite`. Для Windows можно использовать сборку Non Thread Safe или Thread Safe ([скачать PHP для Windows](https://windows.php.net/download/)). Для Linux установите PHP и драйвер через пакетный менеджер, например пакеты `php8.4-cli` и `php8.4-sqlite3` в Debian 13 (при запуске через Docker локальная установка PHP не требуется).
- **Visual Studio Code** или другой редактор со встроенным терминалом.
- **Python 3.10 или выше** — нужен только для автоматических проверок в `verify.py` (скрипт использует стандартную библиотеку Python).
- **Браузер**, например Chrome, Edge или Firefox.

---

## 2. Быстрый запуск через Docker (рекомендуемый способ)

Требуется только запущенный **Docker Desktop**. В официальном образе `php:8.4-cli` расширения `PDO` и `pdo_sqlite` уже встроены.

1. Откройте папку с проектом в VS Code и запустите встроенный терминал (`Ctrl + ~`).
2. Перейдите в каталог, где находится файл `init.php` (если при распаковке архива создалась вложенная папка):

   ```powershell
   Set-Location (Get-ChildItem -Filter init.php -Recurse | Select-Object -First 1 -ExpandProperty DirectoryName)
   ```

3. Запустите контейнер с инициализацией базы данных и встроенным веб-сервером:

   ```powershell
   docker run --rm -it -p 8080:8080 `
     -v "${PWD}:/app" -w /app `
     -e WAREHOUSE_ADMIN_PASSWORD="AdminPassword_2026_Secret" `
     -e WAREHOUSE_OPERATOR_PASSWORD="OperatorPassword_2026_Secret" `
     -e WAREHOUSE_AUDITOR_PASSWORD="AuditorPassword_2026_Secret" `
     php:8.4-cli sh -c "php init.php && php -S 0.0.0.0:8080 -t public public/index.php"
   ```

- При первом запуске Docker скачает образ `php:8.4-cli`, после чего в терминале появятся строки `SQLite initialized.` и `PHP 8.4... Development Server (http://0.0.0.0:8080) started`.
- Файл базы данных `warehouse.db` сохраняется в локальной папке проекта.
- Для остановки сервера нажмите `Ctrl + C` в терминале.

### Запуск автотестов в Docker

В отдельном окне терминала из папки проекта выполните:

```powershell
docker run --rm -v "${PWD}:/app" -w /app python:3.12-alpine sh -c "apk add --no-cache php84 php84-pdo php84-pdo_sqlite && WAREHOUSE_PHP=php84 python3 verify.py"
```

---

## 3. Локальный запуск без Docker (Windows PowerShell)

Если на компьютере установлен PHP 8.4 с включённым расширением `pdo_sqlite`:

```powershell
$env:WAREHOUSE_ADMIN_PASSWORD = "AdminPassword_2026_Secret"
$env:WAREHOUSE_OPERATOR_PASSWORD = "OperatorPassword_2026_Secret"
$env:WAREHOUSE_AUDITOR_PASSWORD = "AuditorPassword_2026_Secret"

php init.php
php -S 127.0.0.1:8080 -t public public/index.php
```

Для запуска интеграционных тестов локально (требуется Python 3):

```powershell
python verify.py
```

---

## 4. Учётные данные для входа (HTTP Basic)

После запуска сервера откройте в браузере адрес **http://127.0.0.1:8080**. Для переключения между ролями используйте окно инкогнито (`Ctrl + Shift + N`), так как браузер кэширует первую авторизацию.

| Роль | Логин | Пароль | Доступные действия |
| :--- | :--- | :--- | :--- |
| Администратор | `admin` | `AdminPassword_2026_Secret` | Создание товаров и ячеек в «Справочниках», просмотр данных |
| Кладовщик | `operator` | `OperatorPassword_2026_Secret` | Проведение операций (приход, расход, перемещение), просмотр данных |
| Контролёр | `auditor` | `AuditorPassword_2026_Secret` | Только просмотр справочников, остатков и журнала движений |

---

## 5. Демонстрационный сценарий проверки

1. Откройте **http://127.0.0.1:8080** и войдите под логином `admin` с паролем `AdminPassword_2026_Secret`.
2. В разделе **«Справочники»** добавьте товар с кодом `P-01` и две ячейки с кодами `A-01` и `B-01`.
3. В окне инкогнито откройте **http://127.0.0.1:8080** и войдите под логином `operator` с паролем `OperatorPassword_2026_Secret`.
4. В разделе **«Операция»** оформите **Приход** `10` шт. товара `P-01` в ячейку `A-01` (исходную ячейку оставьте пустой).
5. Оформите **Перемещение** `4` шт. товара `P-01` из ячейки `A-01` в ячейку `B-01`.
6. В разделе **«Остатки»** проверьте распределение (`A-01` — `6` шт., `B-01` — `4` шт.), а в разделе **«Журнал»** — наличие обеих записей.
