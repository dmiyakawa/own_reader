<?php
declare(strict_types=1);

// 記事のページ(HTML)を取り、題名・要約・本文の文字を取り出す(R12, R13)。
// ページの URL はフィードにも書かれている外から来た値なので、内側のネットワークへは取りに行かない。

/**
 * ページを取る。取れない、HTML ではないときは HttpError(422)。
 * 返り値: ['url' => 転送された後の URL, 'title', 'description', 'site', 'author', 'text']。
 * X の投稿には 'html'(投稿文)も付ける。
 */
function fetch_page(string $url): array
{
    $post = x_post_url($url);
    if ($post !== null) {
        return fetch_x_post($post);
    }
    $r = http_get_public($url, 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.1');
    if (!in_array($r->contentType, ['', 'text/html', 'application/xhtml+xml'], true)) {
        throw new HttpError(422, 'page_unavailable', "HTML のページではありません({$r->contentType})");
    }
    return ['url' => $r->finalUrl] + parse_page($r->body, $r->charset);
}

/** 内側のネットワークへはつながずに取る。取れないときは HttpError(422) */
function http_get_public(string $url, string $accept): FetchResult
{
    $headers = [];
    $body = '';
    $ch = make_curl($url, null, null, $headers, $body);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: ' . $accept, 'Accept-Language: ja,en;q=0.7']);
    if (!private_hosts_allowed()) {
        // 名前を引いた後の、実際につながった相手で判断する。転送のたびに呼ばれる
        curl_setopt($ch, CURLOPT_PREREQFUNCTION, fn($ch, string $ip) => is_public_ip($ip) ? CURL_PREREQFUNC_OK : CURL_PREREQFUNC_ABORT);
        curl_setopt($ch, CURLOPT_PROXY, '');
    }
    curl_exec($ch);
    $r = finish_curl($ch, $headers, $body);
    if ($r->status === 0) {
        throw new HttpError(422, 'page_unavailable', 'ページを取得できません: ' . $r->error);
    }
    if ($r->status < 200 || $r->status >= 300) {
        throw new HttpError(422, 'page_unavailable', "ページを取得できません: HTTP {$r->status}");
    }
    return $r;
}

/** X(Twitter)の投稿の URL なら、共有のときに付く ?s= などを除いた形にする。違えば null */
function x_post_url(string $url): ?string
{
    return preg_match('#^https?://(?:www\.|mobile\.)?(?:x|twitter)\.com/(\w+)(?:/web)?/status/(\d+)(?:[/?\#]|$)#i', $url, $m)
        ? "https://x.com/$m[1]/status/$m[2]"
        : null;
}

/** X のページは JavaScript なしでは中身がないので、公式の埋め込み用 API(oEmbed。ログイン不要)で投稿文を読む */
function fetch_x_post(string $url): array
{
    $endpoint = 'https://publish.x.com/oembed';
    if (PHP_SAPI === 'cli-server' && (string)getenv('OWN_READER_OEMBED_URL') !== '') {
        $endpoint = (string)getenv('OWN_READER_OEMBED_URL'); // テスト用
    }
    $r = http_get_public($endpoint . '?' . http_build_query(['url' => $url, 'omit_script' => '1', 'dnt' => '1']), 'application/json');
    $data = json_decode($r->body, true);
    // html は <blockquote><p>投稿文</p>— 名前 (@id) <a>日付</a></blockquote>
    $p = is_string($data['html'] ?? null) ? load_page($data['html'], 'UTF-8')->querySelector('blockquote > p') : null;
    if ($p === null) {
        throw new HttpError(422, 'page_unavailable', 'X の投稿を読めません');
    }
    $html = sanitize_html('<p>' . $p->innerHTML . '</p>', $url);
    $text = html_text($html);
    $author = plain_text((string)($data['author_name'] ?? ''), 200);
    $short = plain_text($text);
    return [
        'url' => $url,
        'title' => ($author !== '' ? "$author: " : '') . (mb_strlen($short) > 100 ? mb_substr($short, 0, 100) . '…' : $short),
        'description' => $short,
        'site' => 'X',
        'author' => $author,
        'text' => $text,
        'html' => $html,
    ];
}

function is_public_ip(string $ip): bool
{
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
}

/** テストでは 127.0.0.1 のページを読む。組み込みサーバのときだけ効く */
function private_hosts_allowed(): bool
{
    return PHP_SAPI === 'cli-server' && getenv('OWN_READER_ALLOW_PRIVATE') === '1';
}

function load_page(string $html, ?string $charset): Dom\HTMLDocument
{
    // createFromString は meta の指定を見ないので、HTTP で指定がなければ自分で探す
    $charset ??= preg_match('/<meta[^>]+charset\s*=\s*["\']?\s*([\w\-]+)/i', substr($html, 0, 4096), $m) ? $m[1] : 'UTF-8';
    try {
        return Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR, $charset);
    } catch (ValueError) {
        // 知らない文字コードの名前
        return Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
    }
}

function parse_page(string $html, ?string $charset): array
{
    if (trim($html) === '') {
        throw new HttpError(422, 'page_unavailable', 'ページが空です');
    }
    $doc = load_page($html, $charset);
    $meta = [];
    foreach ($doc->querySelectorAll('meta[content]') as $m) {
        $key = strtolower(trim((string)($m->getAttribute('property') ?? $m->getAttribute('name') ?? '')));
        $value = trim((string)$m->getAttribute('content'));
        if ($key !== '' && $value !== '') {
            $meta[$key] ??= $value;
        }
    }
    $pick = function (int $max, string ...$keys) use ($meta): string {
        foreach ($keys as $k) {
            $v = plain_text($meta[$k] ?? '', $max);
            if ($v !== '') {
                return $v;
            }
        }
        return '';
    };
    $title = $pick(500, 'og:title', 'twitter:title');
    if ($title === '') {
        $title = plain_text((string)$doc->querySelector('title')?->textContent, 500);
    }
    return [
        'title' => $title,
        'description' => $pick(2000, 'og:description', 'description', 'twitter:description'),
        'site' => $pick(200, 'og:site_name', 'application-name'),
        'author' => $pick(200, 'author'),
        'text' => document_text($doc),
    ];
}

/** ページの本文らしいところの文字。article か main があればその中、なければ全体から、本文でない部分を除く */
function document_text(Dom\HTMLDocument $doc): string
{
    foreach (iterator_to_array($doc->querySelectorAll('script, style, noscript, template, svg, iframe, form, nav, aside, footer')) as $el) {
        $el->remove();
    }
    $best = '';
    // article が複数ある(関連記事の一覧など)ときは、一番長いものを本文とみなす
    foreach ($doc->querySelectorAll('article, main, [role="main"]') as $el) {
        $t = node_text($el);
        if (mb_strlen($t) > mb_strlen($best)) {
            $best = $t;
        }
    }
    return mb_strlen($best) >= 200 || $doc->body === null ? $best : node_text($doc->body);
}

function node_text(Dom\Node $node): string
{
    // 段落などの切れ目で改行する。textContent だけだと、隣り合う要素の文字がつながってしまう
    $out = '';
    $walk = function (Dom\Node $n) use (&$walk, &$out): void {
        foreach ($n->childNodes as $c) {
            if ($c instanceof Dom\Text) {
                $out .= preg_replace('/\s+/u', ' ', $c->textContent) ?? '';
            } elseif ($c instanceof Dom\Element) {
                $block = in_array(strtolower($c->localName), ['p', 'div', 'br', 'li', 'tr', 'section', 'article', 'header', 'blockquote', 'pre',
                    'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'dt', 'dd', 'figure', 'table', 'ul', 'ol'], true);
                $out .= $block ? "\n" : '';
                $walk($c);
                $out .= $block ? "\n" : '';
            }
        }
    };
    $walk($node);
    return trim(preg_replace('/\s*\n\s*/u', "\n", $out) ?? '');
}

/** DB に入っている本文(無害化した HTML)の文字 */
function html_text(string $html): string
{
    if (trim($html) === '') {
        return '';
    }
    $body = load_page('<!DOCTYPE html><html><body>' . $html, 'UTF-8')->body;
    return $body === null ? '' : node_text($body);
}
