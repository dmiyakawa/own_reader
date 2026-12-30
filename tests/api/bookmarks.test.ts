// ブックマーク(R12)と要旨(R13)。OpenRouter の代わりに、受け取った内容を覚えておくサーバを立てる
import { spawnSync } from 'node:child_process'
import { mkdtempSync, readFileSync, rmSync, statSync } from 'node:fs'
import { createServer, type Server } from 'node:http'
import type { AddressInfo } from 'node:net'
import { tmpdir } from 'node:os'
import { join, resolve } from 'node:path'
import { afterAll, beforeAll, describe, expect, it } from 'vitest'
import { rss2, startServer, T0, type ApiServer } from './server'

const DAY = 86400
const KEY = 'sk-or-test-0123456789'
let s: ApiServer
let ai: Server
let aiReply: { status: number; body: unknown }
// eslint-disable-next-line @typescript-eslint/no-explicit-any
let aiRequests: { auth: string | undefined; body: any }[] = []
const ok = (content: string, finish_reason = 'stop') => ({ status: 200, body: { choices: [{ finish_reason, message: { role: 'assistant', content } }] } })

beforeAll(async () => {
  ai = createServer((req, res) => {
    let raw = ''
    req.on('data', (d) => (raw += d))
    req.on('end', () => {
      aiRequests.push({ auth: req.headers.authorization, body: JSON.parse(raw) })
      res.writeHead(aiReply.status, { 'Content-Type': 'application/json' })
      res.end(JSON.stringify(aiReply.body))
    })
  })
  await new Promise<void>((r) => ai.listen(0, '127.0.0.1', r))
  const port = (ai.address() as AddressInfo).port
  s = await startServer({ OWN_READER_ALLOW_PRIVATE: '1', OWN_READER_OPENROUTER_URL: `http://127.0.0.1:${port}/chat` }, (base) => ({ OWN_READER_OEMBED_URL: `${base}/fixtures/oembed.json` }))
})
afterAll(async () => {
  await s.stop()
  ai.close()
})

const para = '記事の本文が続きます。要旨を作るのに十分な長さの文章です。'.repeat(12)
const pageHtml = (head: string, body = `<nav>メニュー</nav><article><h1>見出し</h1><p>${para}</p><script>bad()</script></article><footer>著作権</footer>`) =>
  `<!DOCTYPE html><html><head>${head}</head><body>${body}</body></html>`

describe('ブックマーク', () => {
  it('ページの題名と要約を取り込み、すべての記事と未読数には入れない', async () => {
    const url = s.fixture('og.html', pageHtml(`<meta charset="utf-8"><title>title 要素</title>
      <meta property="og:title" content="記事の題名 &amp; 続き"><meta property="og:site_name" content="テストサイト">
      <meta name="description" content="description の方"><meta property="og:description" content="要約です。<b>太字</b><script>x</script>">`))
    const r = await s.call('POST', 'bookmarks', { url })
    expect(r.status).toBe(201)
    expect(r.json).toMatchObject({ created: true, warning: null, is_bookmark: true, feed_id: null, title: '記事の題名 & 続き', feed_title: 'テストサイト', url })
    expect(r.json.content).toContain('要約です。')
    expect(r.json.content).not.toMatch(/<script|<b>/)
    expect((await s.call('GET', 'articles?view=bookmarks&unread=1')).json.items).toHaveLength(1)
    expect((await s.call('GET', 'articles?view=all')).json.items).toHaveLength(0)
    expect((await s.call('GET', 'tree')).json).toMatchObject({ unread: 0, bookmarks: 1 })

    // 同じ URL は増やさない
    const again = await s.call('POST', 'bookmarks', { url })
    expect(again.status).toBe(200)
    expect(again.json).toMatchObject({ created: false, id: r.json.id })
  })

  it('og がなければ title と description を使う。Shift_JIS のページも読める', async () => {
    const plain = await s.call('POST', 'bookmarks', { url: s.fixture('plain.html', pageHtml('<title>ただの題名</title><meta name="description" content="ただの説明">')) })
    expect(plain.json).toMatchObject({ title: 'ただの題名', feed_title: '127.0.0.1' })
    expect(plain.json.content).toContain('ただの説明')
    // 「日本」の Shift_JIS(fixtures の .html は charset=utf-8 で返るので、拡張子を変えて meta の指定で読ませる)
    const sjis = Buffer.concat([Buffer.from('<html><head><meta charset="shift_jis"><title>'), Buffer.from([0x93, 0xfa, 0x96, 0x7b]), Buffer.from('</title></head><body></body></html>')])
    expect((await s.call('POST', 'bookmarks', { url: s.fixture('sjis.htm', sjis) })).json.title).toBe('日本')
  })

  it('ページが読めなくても URL を題名にして登録し、理由を返す。http(s) でない URL は断る', async () => {
    const url = s.fixtureUrl('missing.html')
    const r = await s.call('POST', 'bookmarks', { url })
    expect(r.status).toBe(201)
    expect(r.json).toMatchObject({ title: url, content: '' })
    expect(r.json.warning).toContain('404')
    expect((await s.call('POST', 'bookmarks', { url: 'javascript://x/%0aalert(1)' })).status).toBe(400)
    expect((await s.call('POST', 'bookmarks', { url: 'file:///etc/passwd' })).status).toBe(400)
  })

  it('X の投稿は oEmbed で読み、共有のときに付くクエリを除いて重複を防ぐ', async () => {
    s.fixture('oembed.json', JSON.stringify({
      author_name: '投稿者',
      html: '<blockquote class="twitter-tweet"><p lang="ja">一行目<br>二行目 <a href="https://t.co/abc">https://t.co/abc</a><script>x()</script></p>&mdash; 投稿者 (@a) <a href="https://x.com/a/status/1">日付</a></blockquote>',
    }))
    const r = await s.call('POST', 'bookmarks', { url: 'https://x.com/a/status/123?s=46&t=xyz' })
    expect(r.json).toMatchObject({ url: 'https://x.com/a/status/123', title: '投稿者: 一行目 二行目 https://t.co/abc', feed_title: 'X', author: '投稿者', warning: null })
    expect(r.json.content).toContain('href="https://t.co/abc"')
    expect(r.json.content).not.toMatch(/<script|日付/)
    const again = await s.call('POST', 'bookmarks', { url: 'https://twitter.com/a/status/123?s=20' })
    expect(again.json).toMatchObject({ created: false, id: r.json.id })

    // 消された投稿など、読めないときも URL は登録する
    s.fixture('oembed.json', '{"error":"x"}')
    const gone = await s.call('POST', 'bookmarks', { url: 'https://x.com/a/status/404' })
    expect(gone.json).toMatchObject({ created: true, title: 'https://x.com/a/status/404', warning: 'X の投稿を読めません' })
  })

  it('古い記事の削除では消えず、自分で消せる。フィードの記事はこの API では消せない', async () => {
    const before = (await s.call('GET', 'tree')).json.bookmarks
    const f = await s.call('POST', 'feeds', { url: s.fixture('f.xml', rss2([{ guid: '1', title: 'フィードの記事' }])), category_id: null })
    const [item] = (await s.call('GET', 'articles?view=all')).json.items
    expect((await s.call('DELETE', `articles/${item.id}`)).status).toBe(404)
    await s.call('DELETE', `feeds/${f.json.id}`)

    const marks = (await s.call('GET', 'articles?view=bookmarks')).json.items
    await s.call('PATCH', `articles/${marks[0].id}`, { read: true })
    s.setNow(T0 + 1000 * DAY)
    expect(s.runCron().status).toBe(0)
    s.setNow(T0)
    expect((await s.call('GET', 'tree')).json.bookmarks).toBe(before)
    expect((await s.call('DELETE', `articles/${marks[0].id}`)).status).toBe(204)
    expect((await s.call('GET', 'tree')).json.bookmarks).toBe(before - 1)
  })
})

describe('要旨', () => {
  let id: number
  it('キーがなければ呼ばない。キーは設定の応答に出さず、自分だけが読めるファイルに置く', async () => {
    id = (await s.call('POST', 'bookmarks', { url: s.fixture('sum.html', pageHtml('<title>要旨の記事</title>')) })).json.id
    expect((await s.call('POST', `articles/${id}/summary`)).status).toBe(409)
    expect(aiRequests).toHaveLength(0)

    expect((await s.call('PUT', 'openrouter-key', { key: 'bad key with spaces' })).status).toBe(400)
    const put = await s.call('PUT', 'openrouter-key', { key: KEY })
    expect(put.json.openrouter_key_set).toBe(true)
    expect(put.text + (await s.call('GET', 'settings')).text).not.toContain(KEY)
    const file = join(s.dataDir, 'openrouter.key')
    expect(readFileSync(file, 'utf8').trim()).toBe(KEY)
    expect(statSync(file).mode & 0o777).toBe(0o600)
  })

  it('ページの本文を送り、返った要旨を記事に残す。モデルは設定で変えられる', async () => {
    aiReply = ok('一文の要旨。\n・要点1')
    await s.call('PUT', 'settings', { summary_model: 'deepseek/deepseek-v4.1-flash:free' })
    expect((await s.call('PUT', 'settings', { summary_model: 'おかしな名前' })).status).toBe(400)
    const r = await s.call('POST', `articles/${id}/summary`)
    expect(r.status).toBe(200)
    expect(r.json).toMatchObject({ ai_summary: '一文の要旨。\n・要点1', ai_summary_model: 'deepseek/deepseek-v4.1-flash:free' })
    const sent = aiRequests.at(-1)!
    expect(sent.auth).toBe(`Bearer ${KEY}`)
    expect(sent.body.model).toBe('deepseek/deepseek-v4.1-flash:free')
    const text = sent.body.messages[1].content
    expect(text).toContain('記事の本文が続きます')
    expect(text).not.toMatch(/bad\(\)|メニュー|著作権/)
    expect((await s.call('GET', `articles/${id}`)).json.ai_summary).toBe('一文の要旨。\n・要点1')
  })

  it('フィードの記事でも作れる。本文が十分に長ければ、元のページは取りに行かず、送る量にも上限がある', async () => {
    aiReply = ok('要旨')
    const body = `<p>${'あ'.repeat(30000)}</p>`
    await s.call('POST', 'feeds', { url: s.fixture('g.xml', rss2([{ guid: 'long', title: '長い記事', body, link: s.fixtureUrl('nothing.html') }])), category_id: null })
    const [item] = (await s.call('GET', 'articles?view=all')).json.items
    expect((await s.call('POST', `articles/${item.id}/summary`)).status).toBe(200)
    expect(aiRequests.at(-1)!.body.messages[1].content.length).toBeLessThan(20200)
  })

  it('失敗は 502 で返し(401 にしない)、前の要旨を消さない', async () => {
    for (const reply of [
      { status: 401, body: { error: { code: 401, message: 'no auth' } } },
      { status: 402, body: { error: { code: 402, message: 'credits' } } },
      { status: 200, body: { error: { code: 502, message: 'provider down' } } },
      { status: 200, body: { choices: [{ finish_reason: 'error', message: { content: '途中' }, error: { message: 'cut' } }] } },
      ok('', 'length'),
    ]) {
      aiReply = reply
      const r = await s.call('POST', `articles/${id}/summary`)
      expect(r.status).toBe(502)
      expect(r.json.error.code).toBe('openrouter')
    }
    expect((await s.call('GET', `articles/${id}`)).json.ai_summary).toBe('一文の要旨。\n・要点1')
  })

  it('本文がなければ、OpenRouter を呼ばずに断る', async () => {
    const n = aiRequests.length
    const e = await s.call('POST', 'bookmarks', { url: s.fixture('empty.html', pageHtml('<title>空</title>', '<p>短い</p>')) })
    expect((await s.call('POST', `articles/${e.json.id}/summary`)).status).toBe(422)
    expect(aiRequests).toHaveLength(n)
    expect((await s.call('PUT', 'openrouter-key', { key: '' })).json.openrouter_key_set).toBe(false)
  })
})

describe('内側のネットワーク', () => {
  it('ふだんは、内側のアドレスのページを取りに行かない', async () => {
    const strict = await startServer()
    try {
      const r = await strict.call('POST', 'bookmarks', { url: strict.fixture('secret.html', pageHtml('<title>内側の秘密</title>')) })
      expect(r.json.warning).toContain('取得できません')
      expect(r.text).not.toContain('内側の秘密')
    } finally {
      await strict.stop()
    }
  })
})

describe('移行', () => {
  it('版 1 の DB を開くと、記事を残したまま列が増える', () => {
    const dir = mkdtempSync(join(tmpdir(), 'own_reader-test-'))
    try {
      const lib = resolve(import.meta.dirname, '../../api/lib')
      const php = `require '${lib}/db.php';
        $p = new PDO('sqlite:' . data_dir() . '/own_reader.sqlite');
        foreach (migrations()[1] as $q) { $p->exec($q); }
        $p->exec('PRAGMA user_version = 1');
        $p->exec("INSERT INTO articles(guid_hash, title, published_at, created_at, clipped) VALUES ('h', '前の記事', 'x', 'x', 1)");
        unset($p);
        echo json_encode([db()->query('SELECT title, clipped, is_bookmark, ai_summary FROM articles')->fetch(), db()->query('PRAGMA user_version')->fetchColumn()], JSON_UNESCAPED_UNICODE);`
      const r = spawnSync('php', ['-r', php], { env: { ...process.env, OWN_READER_DATA_DIR: dir }, encoding: 'utf8' })
      expect(r.stderr).toBe('')
      expect(JSON.parse(r.stdout)).toEqual([{ title: '前の記事', clipped: 1, is_bookmark: 0, ai_summary: null }, 2])
    } finally {
      rmSync(dir, { recursive: true, force: true })
    }
  })
})
