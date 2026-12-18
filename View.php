<?php
declare(strict_types=1);

function html(string|int|null $value): string
{
    return htmlspecialchars((string) ($value ?? '—'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function render(int $status, string $title, string $body): void
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    $title = html($title);
    echo <<<HTML
    <!doctype html><html lang="ru"><head><meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>$title | Складской учёт</title><link rel="stylesheet" href="/style.css">
    </head><body><nav aria-label="Разделы склада"><a href="/">Главная</a>
    <a href="/catalog">Справочники</a><a href="/operation">Операция</a>
    <a href="/balances">Остатки</a><a href="/history">Журнал</a></nav>
    <main><h1>$title</h1>$body</main></body></html>
    HTML;
}

function hiddenToken(string $csrf): string
{
    return '<input type="hidden" name="csrf" value="' . html($csrf) . '">';
}

function operation(string $csrf): string
{
    $token = hiddenToken($csrf);
    $key = bin2hex(random_bytes(16));
    return <<<HTML
    <p>Введите код товара и адреса из справочников. Для прихода заполните только
    ячейку назначения, для расхода — только исходную, для перемещения — обе.</p>
    <form method="post">
    $token<input type="hidden" name="request_key" value="$key">
    <label>Тип<select name="kind"><option value="receipt">Приход</option>
    <option value="issue">Расход</option><option value="transfer">Перемещение</option>
    </select></label><label>Код товара<input name="sku" required maxlength="32"></label>
    <label>Исходная ячейка<input name="source" maxlength="32"></label>
    <label>Ячейка назначения<input name="target" maxlength="32"></label>
    <label>Количество<input name="quantity" type="number" min="1" max="1000000000" required></label>
    <button>Провести операцию</button></form>
    HTML;
}

function catalog(SqlStore $store, bool $admin, string $csrf): string
{
    $token = hiddenToken($csrf);
    $body = $admin ? <<<HTML
    <form method="post">$token
    <label>Справочник<select name="group"><option value="products">Товары</option>
    <option value="locations">Ячейки</option></select></label>
    <label>Код<input name="code" maxlength="32" required></label>
    <label>Наименование<input name="name" maxlength="120" required></label>
    <button>Добавить запись</button></form>
    HTML : '';
    $body .= '<p>Показано до 100 записей в каждом справочнике.</p>';
    foreach (['products' => 'Товары', 'locations' => 'Ячейки'] as $group => $title) {
        $body .= "<h2>$title</h2><ul>";
        foreach ($store->refs($group) as $ref) {
            $body .= '<li>' . html($ref['code']) . ' — ' . html($ref['name']) . '</li>';
        }
        $body .= '</ul>';
    }
    return $body;
}

function filterForm(string $sku): string
{
    return '<form method="get"><label>Код товара<input name="sku" maxlength="32" value="'
        . html($sku) . '"></label><button>Найти</button></form>';
}

function cells(string $rowId, string|int|null ...$values): string
{
    return '<tr' . ($rowId === '' ? '' : ' id="' . html($rowId) . '"') . '><td>'
        . implode('</td><td>', array_map('html', $values)) . '</td></tr>';
}

function pageLink(string $path, array $query, string $label): string
{
    return '<p><a href="' . html($path . '?' . http_build_query($query)) . '">'
        . html($label) . '</a></p>';
}

function balances(SqlStore $store, string $sku, int $offset): string
{
    $body = filterForm($sku);
    $rows = $store->balances($sku, $offset);
    $size = SqlStore::BALANCES_PAGE_SIZE;
    if (!$rows) {
        $body .= '<p>Остатков на этой странице нет.</p>';
    } else {
        $body .= '<div class="scroll"><table><thead><tr>'
            . '<th>Товар</th><th>Ячейка</th><th>Количество</th></tr></thead><tbody>';
        foreach (array_slice($rows, 0, $size) as $row) {
            $body .= cells('', $row['sku'], $row['location'], $row['quantity']);
        }
        $body .= '</tbody></table></div>';
    }
    if ($offset > 0) {
        $body .= pageLink('/balances', ['sku' => $sku, 'offset' => max(0, $offset - $size)],
            'Предыдущая страница');
    }
    if (count($rows) > $size) {
        $body .= pageLink('/balances', ['sku' => $sku, 'offset' => $offset + $size],
            'Следующая страница');
    }
    return $body;
}

function history(SqlStore $store, string $sku, int $after, string $result): string
{
    $body = filterForm($sku) . match ($result) {
        'created' => '<p role="status">Операция проведена.</p>',
        'replay' => '<p role="status">Операция уже была проведена.</p>',
        default => '',
    };
    if ($after > 0) {
        $body .= pageLink('/history', ['sku' => $sku], 'Первая страница');
    }
    $rows = $store->movements($sku, $after);
    if (!$rows) {
        return $body . '<p>Движений на этой странице нет.</p>';
    }
    $body .= '<div class="scroll"><table><thead><tr><th>№</th><th>Время UTC</th>'
        . '<th>Роль</th><th>Товар</th><th>Операция</th><th>Из</th><th>В</th>'
        . '<th>Кол-во</th></tr></thead><tbody>';
    $page = array_slice($rows, 0, SqlStore::HISTORY_PAGE_SIZE);
    foreach ($page as $m) {
        $kind = match ($m['kind']) {
            'receipt' => 'Приход',
            'issue' => 'Расход',
            default => 'Перемещение',
        };
        $body .= cells('movement-' . $m['id'], $m['id'], $m['created_at'], $m['actor'], $m['sku'], $kind,
            $m['source'], $m['target'], $m['quantity']);
    }
    $body .= '</tbody></table></div>';
    if (count($rows) > SqlStore::HISTORY_PAGE_SIZE) {
        $body .= pageLink('/history', ['sku' => $sku, 'after' => end($page)['id']], 'Следующая страница');
    }
    return $body;
}
