<?php
declare(strict_types=1);

// ブックマーク(R12)。フィードに属さない記事として articles に入れ、一覧・本文・既読・要旨は記事と同じ処理を使う。

/**
 * URL を登録する。ページが読めなくても、URL を題名にして登録する(warning に理由を入れる)。
 * 登録済みの URL なら、その記事を created: false で返す。
 */
function create_bookmark(array $data): Reply
{
    $url = normalize_feed_url(req_string($data, 'url', 2000));
    $url = x_post_url($url) ?? $url;
    $hash = sha1($url);
    $existing = find_bookmark($hash);
    if ($existing !== null) {
        return new Reply(200, get_article($existing) + ['created' => false, 'warning' => null]);
    }
    $page = null;
    $warning = null;
    try {
        $page = fetch_page($url);
    } catch (HttpError $e) {
        $warning = $e->getMessage();
    }
    $host = (string)parse_url($url, PHP_URL_HOST);
    $description = $page['description'] ?? '';
    // X の投稿は、中のリンクを開けるように HTML のまま使う
    $html = $page['html'] ?? ($description === '' ? '' : '<p>' . htmlspecialchars($description, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</p>');
    $content = sanitize_html($html, $url);
    $now = now_utc();
    $created = with_write_tx(function (PDO $pdo) use ($page, $url, $hash, $host, $content, $now) {
        // ページを取っている間に同じ URL が登録されていたら、何もしない
        $st = $pdo->prepare('INSERT OR IGNORE INTO articles
            (feed_id, feed_title, guid_hash, url, title, author, content, published_at, created_at, is_bookmark)
            VALUES (NULL, ?, ?, ?, ?, ?, ?, ?, ?, 1)');
        // 一覧は登録した順に並べたいので、published_at には登録した時刻を入れる
        $st->execute([
            ($page['site'] ?? '') !== '' ? $page['site'] : $host,
            $hash,
            $url,
            ($page['title'] ?? '') !== '' ? $page['title'] : $url,
            $page['author'] ?? '',
            $content,
            $now,
            $now,
        ]);
        return $st->rowCount() > 0;
    });
    return new Reply($created ? 201 : 200, get_article((int)find_bookmark($hash)) + ['created' => $created, 'warning' => $warning]);
}

function find_bookmark(string $hash): ?int
{
    $st = db()->prepare('SELECT id FROM articles WHERE is_bookmark = 1 AND guid_hash = ?');
    $st->execute([$hash]);
    $id = $st->fetchColumn();
    return $id === false ? null : (int)$id;
}

/** ブックマークを削除する。フィードの記事は、取り込み直されないための印が要るので、ここでは消さない */
function delete_bookmark(int $id): void
{
    with_write_tx(function (PDO $pdo) use ($id) {
        $st = $pdo->prepare('DELETE FROM articles WHERE id = ? AND is_bookmark = 1');
        $st->execute([$id]);
        if ($st->rowCount() === 0) {
            throw new HttpError(404, 'not_found', 'ブックマークがありません');
        }
    });
}
