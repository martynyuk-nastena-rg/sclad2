# Серверная часть системы управления складом

## 1. Системные требования

- PHP 8.4 с расширениями `PDO` и `pdo_sqlite` (для Windows подойдёт сборка Non Thread Safe или Thread Safe с официального сайта ([Скачать PHP для Windows](https://windows.php.net/download/)), для Linux — пакеты `php8.4-cli` и `php8.4-sqlite3`). Если запускать через Docker, ставить PHP на компьютер не нужно
- Visual Studio Code или любой другой редактор со встроенным терминалом
- Python 3.10 или выше — нужен только для запуска автотестов `verify.py`. Сторонние библиотеки не требуются
- Любой современный браузер (Chrome, Edge, Firefox)

## 2. Запуск через Docker

Для этого способа нужен только запущенный Docker Desktop. В образе `php:8.4-cli` нужные расширения для SQLite уже есть

1. Откройте папку с проектом в VS Code и вызовите терминал (`Ctrl + ~`)
2. Если при распаковке архива создалась вложенная папка, перейдите в ту, где лежит `init.php`:

   ```powershell
   Set-Location (Get-ChildItem -Filter init.php -Recurse | Select-Object -First 1 -ExpandProperty DirectoryName)
   ```

3. Запустите контейнер, который создаст базу и поднимет сервер:

   ```powershell
   docker run --rm -it -p 8080:8080 `
     -v "${PWD}:/app" -w /app `
     -e WAREHOUSE_ADMIN_PASSWORD="AdminPassword_2026_Secret" `
     -e WAREHOUSE_OPERATOR_PASSWORD="OperatorPassword_2026_Secret" `
     -e WAREHOUSE_AUDITOR_PASSWORD="AuditorPassword_2026_Secret" `
     php:8.4-cli sh -c "php init.php && php -S 0.0.0.0:8080 -t public public/index.php"
   ```

При первом запуске Docker сам скачает нужный образ, после чего в консоли появятся сообщения о создании базы и старте сервера. Файл `warehouse.db` сохранится прямо в папке проекта. Остановить сервер можно сочетанием `Ctrl + C`

Чтобы прогнать автотесты в Docker, откройте второй терминал в папке проекта и выполните:

```powershell
docker run --rm -v "${PWD}:/app" -w /app python:3.12-alpine sh -c "apk add --no-cache php84 php84-pdo php84-pdo_sqlite && WAREHOUSE_PHP=php84 python3 verify.py"
```

## 3. Обычный запуск без Docker (Windows PowerShell)

Если PHP 8.4 уже установлен и в `php.ini` включён `pdo_sqlite`, задайте пароли, создайте базу и запустите встроенный сервер:

```powershell
$env:WAREHOUSE_ADMIN_PASSWORD = "AdminPassword_2026_Secret"
$env:WAREHOUSE_OPERATOR_PASSWORD = "OperatorPassword_2026_Secret"
$env:WAREHOUSE_AUDITOR_PASSWORD = "AuditorPassword_2026_Secret"

php init.php
php -S 127.0.0.1:8080 -t public public/index.php
```

Запуск автотестов локально:

```powershell
python verify.py
```

## 4. Логины и пароли для входа

После запуска откройте в браузере **http://127.0.0.1:8080**. Браузер запоминает первый введённый пароль, поэтому для проверки другой роли удобнее открыть окно инкогнито (`Ctrl + Shift + N`)

| Роль | Логин | Пароль | Что может делать |
| :--- | :--- | :--- | :--- |
| Администратор | `admin` | `AdminPassword_2026_Secret` | Добавляет товары и ячейки в справочники, смотрит остатки и журнал |
| Кладовщик | `operator` | `OperatorPassword_2026_Secret` | Проводит приход, расход и перемещение, смотрит остатки и журнал |
| Контролёр | `auditor` | `AuditorPassword_2026_Secret` | Только просматривает справочники, остатки и журнал |

В «Остатках» можно перейти к предыдущей или следующей странице, сохранив фильтр по коду товара. После сохранения операции или безопасного повтора открывается страница журнала с этой записью.

## 5. Как проверить работу сайта

1. Зайдите на **http://127.0.0.1:8080** под логином `admin` (пароль `AdminPassword_2026_Secret`)
2. Откройте «Справочники» и добавьте товар `P-01`, а затем две ячейки: `A-01` и `B-01`
3. В окне инкогнито откройте тот же адрес и войдите как `operator` (пароль `OperatorPassword_2026_Secret`)
4. Перейдите в «Операцию» и оформите **Приход**: товар `P-01`, ячейка назначения `A-01`, количество `10` (исходную ячейку оставьте пустой)
5. В разделе «Операция» заполните поля формы:

   - Тип — **Перемещение**
   - Код товара — `P-01`
   - Исходная ячейка — `A-01`
   - Ячейка назначения — `B-01`
   - Количество — `4`

   Нажмите **«Провести операцию»**.

6. Откройте «Остатки» и проверьте, что в `A-01` осталось `6` штук, а в `B-01` стало `4`. В «Журнале» должны отображаться обе операции
