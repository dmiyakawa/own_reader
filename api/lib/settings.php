<?php
declare(strict_types=1);

/** キー操作の名前と既定のキー。画面側(web/src/keys.ts)と揃える */
const DEFAULT_KEYMAP = [
    'next' => ['n', 'j'],
    'prev' => ['p', 'k'],
    'toggle_clip' => ['s'],
    'toggle_read' => ['u'],
    'open_original' => ['o', 'v'],
    'scroll_down' => ['Space'],
    'scroll_up' => ['Shift+Space'],
    'mark_all_read' => ['A'],
    'next_feed' => ['N'],
    'prev_feed' => ['P'],
    'reload' => ['r'],
    'clear_read' => ['c'],
    'help' => ['?'],
    'summarize' => ['m'],
];

function default_settings(): array
{
    return [
        'fetch_interval_minutes' => 30,
        'keep_read_days' => 30,
        'keep_unread_days' => 90,
        'mark_read_on_open' => true,
        'sort_order' => 'newest',
        'unread_only' => true,
        'summary_model' => 'anthropic/claude-haiku-5.5',
        'keymap' => DEFAULT_KEYMAP,
    ];
}

/** 保存されている設定を既定の値に重ねたもの */
function get_settings(): array
{
    $settings = default_settings();
    foreach (db()->query('SELECT key, value FROM settings') as $row) {
        if (!array_key_exists($row['key'], $settings)) {
            continue;
        }
        $value = json_decode($row['value'], true);
        if ($row['key'] === 'keymap' && is_array($value)) {
            // 後から増えた操作には既定のキーを使う
            $settings['keymap'] = array_merge(DEFAULT_KEYMAP, array_intersect_key($value, DEFAULT_KEYMAP));
        } else {
            $settings[$row['key']] = $value;
        }
    }
    return $settings;
}

/** 画面に渡す設定。OpenRouter のキーは、あるかどうかだけを伝える */
function settings_view(): array
{
    return get_settings() + ['openrouter_key_set' => openrouter_key() !== ''];
}

/** OpenRouter のモデル名(例: anthropic/claude-haiku-5.5、deepseek/deepseek-v4.1-flash:free) */
function validate_model(string $model): string
{
    $model = trim($model);
    if (!preg_match('#^~?[\w.\-]+/[\w.\-]+(:[\w.\-]+)?$#', $model)) {
        throw new HttpError(400, 'invalid_field', 'モデルは「提供元/モデル名」の形で入れてください');
    }
    return $model;
}

/** 送られた項目だけを検証して保存し、保存後の設定全体を返す */
function put_settings(array $data): array
{
    $clean = [];
    foreach ($data as $key => $_) {
        $clean[$key] = match ($key) {
            'fetch_interval_minutes' => req_int($data, $key, 15, 1440),
            'keep_read_days', 'keep_unread_days' => req_int($data, $key, 0, 3650),
            'mark_read_on_open', 'unread_only' => req_bool($data, $key),
            'sort_order' => in_array($data[$key], ['newest', 'oldest'], true)
                ? $data[$key]
                : throw new HttpError(400, 'invalid_field', 'sort_order は newest か oldest にしてください'),
            'summary_model' => validate_model(req_string($data, $key, 100)),
            'keymap' => validate_keymap($data[$key]),
            default => throw new HttpError(400, 'invalid_field', "$key という設定はありません"),
        };
    }
    with_write_tx(function (PDO $pdo) use ($clean) {
        $st = $pdo->prepare('INSERT INTO settings(key, value) VALUES (?, ?)
            ON CONFLICT(key) DO UPDATE SET value = excluded.value');
        foreach ($clean as $key => $value) {
            $st->execute([$key, json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        }
    });
    return get_settings();
}

function validate_keymap(mixed $map): array
{
    if (!is_array($map) || array_is_list($map) && $map !== []) {
        throw new HttpError(400, 'invalid_field', 'keymap はオブジェクトにしてください');
    }
    $out = [];
    foreach ($map as $action => $keys) {
        if (!array_key_exists($action, DEFAULT_KEYMAP)) {
            throw new HttpError(400, 'invalid_field', "$action という操作はありません");
        }
        if (!is_array($keys) || !array_is_list($keys) || count($keys) > 8) {
            throw new HttpError(400, 'invalid_field', "$action のキーは 8 個までの配列にしてください");
        }
        foreach ($keys as $k) {
            if (!is_string($k) || $k === '' || strlen($k) > 40 || !mb_check_encoding($k, 'UTF-8')) {
                throw new HttpError(400, 'invalid_field', "$action のキーの名前が正しくありません");
            }
        }
        $out[$action] = array_values(array_unique($keys));
    }
    return $out;
}
