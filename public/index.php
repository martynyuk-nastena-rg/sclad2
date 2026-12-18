<?php
declare(strict_types=1);

require __DIR__ . '/../SqlStore.php';
require __DIR__ . '/../View.php';

function fields(string $encoded): array
{
    $result = [];
    foreach (explode('&', $encoded) as $pair) {
        if ($pair === '') {
            continue;
        }
        [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
        $key = urldecode($key);
        if (array_key_exists($key, $result)) {
            throw new Failure(422, 'Повторяющиеся поля.');
        }
        $result[$key] = urldecode($value);
    }
    return $result;
}

function form(string $csrf): array
{
    $mime = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
    if ($mime !== 'application/x-www-form-urlencoded') {
        throw new Failure(415, 'Требуется отправка HTML-формы.');
    }
    $body = file_get_contents('php://input', false, null, 0, 8193);
    if ($body === false || strlen($body) > 8192) {
        throw new Failure(413, 'Форма слишком велика.');
    }
    $data = fields($body);
    if (!hash_equals($csrf, $data['csrf'] ?? '')) {
        throw new Failure(403, 'Обновите форму.');
    }
    return $data;
}

function code(?string $value, bool $required = false): string
{
    $value = trim($value ?? '');
    if (($required || $value !== '') && !preg_match('/\A[A-Z0-9][A-Z0-9_-]{0,31}\z/', $value)) {
        throw new Failure(422, 'Код должен содержать 1–32 допустимых символа.');
    }
    return $value;
}

function integer(string $value, int $min, int $max): int
{
    $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => [
        'min_range' => $min, 'max_range' => $max,
    ]]);
    if ($number === false) {
        throw new Failure(422, 'Проверьте формат и диапазон числа.');
    }
    return $number;
}

function allowRole(string $actual, string $expected): void
{
    if ($actual !== $expected) {
        throw new Failure(403, 'Недостаточно прав для операции.');
    }
}

function route(string $method, string $path, string $role, string $csrf, SqlStore $store): void
{
    if ($method === 'GET') {
        $args = fields($_SERVER['QUERY_STRING'] ?? '');
        $sku = code($args['sku'] ?? '');
        switch ($path) {
            case '/':
                render(200, 'Складской учёт',
                    '<p>Текущая роль — <strong>' . html($role) . '</strong>.</p>'
                    . '<p>В справочниках создаются товары и ячейки. '
                    . 'В разделе «Операция» кладовщик проводит приход, расход или перемещение.</p>');
                return;
            case '/catalog':
                render(200, 'Справочники', catalog($store, $role === 'admin', $csrf));
                return;
            case '/operation':
                allowRole($role, 'operator');
                render(200, 'Новая операция', operation($csrf));
                return;
            case '/balances':
                $offset = integer($args['offset'] ?? '0', 0, PHP_INT_MAX);
                render(200, 'Остатки', balances($store, $sku, $offset));
                return;
            case '/history':
                $after = integer($args['after'] ?? '0', 0, PHP_INT_MAX);
                render(200, 'Журнал движений', history($store, $sku, $after, $args['result'] ?? ''));
                return;
        }
    } elseif ($method === 'POST') {
        if ($path === '/catalog') {
            allowRole($role, 'admin');
            $data = form($csrf);
            $group = $data['group'] ?? '';
            $name = trim($data['name'] ?? '');
            if (!in_array($group, ['products', 'locations'], true)
                    || !preg_match('/\A.{1,120}\z/us', $name)) {
                throw new Failure(422, 'Проверьте справочник и наименование.');
            }
            try {
                $store->createRef($group, code($data['code'] ?? null, true), $name);
            } catch (PDOException $error) {
                if ((($error->errorInfo[1] ?? 0) & 255) === 19) {
                    throw new Failure(409, 'Такой код уже существует.');
                }
                throw $error;
            }
            header('Location: /catalog', true, 303);
            return;
        }
        if ($path === '/operation') {
            allowRole($role, 'operator');
            $data = form($csrf);
            $key = $data['request_key'] ?? '';
            if (!preg_match('/\A[0-9a-f]{32}\z/', $key)) {
                throw new Failure(422, 'Некорректный ключ операции.');
            }
            $source = code($data['source'] ?? null);
            $target = code($data['target'] ?? null);
            $command = new Command(
                code($data['sku'] ?? null, true), $data['kind'] ?? '',
                $source === '' ? null : $source, $target === '' ? null : $target,
                integer($data['quantity'] ?? '', 1, 1_000_000_000)
            );
            $posting = (new Warehouse($store))->post($role, $key, $command);
            $query = http_build_query([
                'sku' => $command->sku,
                'after' => $store->movementPageAfter($command->sku, $posting->id),
                'result' => $posting->created ? 'created' : 'replay',
            ]);
            header('Location: /history?' . $query . '#movement-' . $posting->id, true, 303);
            return;
        }
    } else {
        header('Allow: GET, POST');
        throw new Failure(405, 'Метод не поддерживается.');
    }
    throw new Failure(404, 'Страница не найдена.');
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path === '/style.css' && PHP_SAPI === 'cli-server') {
    return false;
}
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

try {
    $users = [];
    foreach (['admin', 'operator', 'auditor'] as $role) {
        $secret = getenv('WAREHOUSE_' . strtoupper($role) . '_PASSWORD');
        if ($secret === false || strlen($secret) < 16) {
            throw new RuntimeException('Set a password (16+ bytes) for ' . $role);
        }
        $users[$role] = $secret;
    }
    if (count(array_unique($users)) !== count($users)) {
        throw new RuntimeException('Use a different password for each account.');
    }
    $role = $_SERVER['PHP_AUTH_USER'] ?? '';
    if (!isset($users[$role]) || !hash_equals($users[$role], $_SERVER['PHP_AUTH_PW'] ?? '')) {
        header('WWW-Authenticate: Basic realm="Warehouse", charset="UTF-8"');
        throw new Failure(401, 'Требуются учётные данные.');
    }
    $csrf = hash_hmac('sha256', 'warehouse/form/v1/' . $role, $users[$role]);
    $store = new SqlStore(getenv('WAREHOUSE_DB') ?: dirname(__DIR__) . '/warehouse.db');
    route($_SERVER['REQUEST_METHOD'], is_string($path) ? $path : '/', $role, $csrf, $store);
} catch (Failure $error) {
    render($error->status, 'Операция не выполнена', '<p>' . html($error->getMessage()) . '</p>');
} catch (PDOException $error) {
    $code = ($error->errorInfo[1] ?? 0) & 255;
    if (in_array($code, [5, 6], true)) {
        header('Retry-After: 1');
        render(503, 'Хранилище занято', '<p>Повторите сохранённый запрос.</p>');
    } else {
        error_log($error->getMessage());
        render(500, 'Ошибка хранилища', '<p>Операция прервана.</p>');
    }
} catch (Throwable $error) {
    error_log($error->getMessage());
    render(500, 'Ошибка сервера', '<p>Операция прервана.</p>');
}
