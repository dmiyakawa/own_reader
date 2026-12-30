# デプロイ手順

置き場所:

| 用途 | パス | 所有者 |
|---|---|---|
| アプリ(index.html, assets/, api.php, lib/, bin/) | `/var/www/html/restricted/own_reader/` | 利用者 |
| データ(SQLite) | `/var/lib/own_reader/` | www-data |
| 定期取得 | `/etc/cron.d/own_reader` | root |

URL は `https://example.com/restricted/own_reader/`。認証は既存の `<Location /restricted/>` がかかる。

## 初回

```sh
# 1. データディレクトリ(root が必要)。DB は初回のアクセスで作られる
sudo install -d -o www-data -g www-data -m 0750 /var/lib/own_reader

# 2. アプリを置く(sudo 不要)。手元(開発マシン)でビルドし、ssh 越しに置く
cd ~/src/own_reader && nvm use && deploy/deploy-app.sh <ホスト>:/var/www/html/restricted/own_reader

# 3. Apache の設定(root が必要)
#    deploy/apache-own_reader.conf の中身を、/etc/apache2/sites-available/default-ssl.conf の
#    <VirtualHost _default_:443> の中(既存のアプリの設定の後など)に貼る。書き換える前に控えを取っておく。
sudo cp -p /etc/apache2/sites-available/default-ssl.conf ~/default-ssl.conf.bak-$(date +%Y%m%d)
sudoedit /etc/apache2/sites-available/default-ssl.conf
sudo apachectl configtest && sudo systemctl reload apache2

# 4. 定期取得(root が必要)
sudo install -m 0644 -o root -g root deploy/cron-own_reader /etc/cron.d/own_reader
```

## 以前の名前(rss)からの切り替え

データの置き場所、cron、Apache の設定を一度に切り替えるスクリプトを用意してある。元のデータ(`/var/lib/rss`)は残す。

```sh
# 手元で。先に新しい場所へアプリを置く(切り替えるまで、この場所は動かない)
deploy/deploy-app.sh <ホスト>:/var/www/html/restricted/own_reader
ssh <ホスト> mkdir -p own_reader-migrate
scp deploy/migrate-from-rss.sh deploy/cron-own_reader <ホスト>:own_reader-migrate/

# サーバの上で
sudo sh ~/own_reader-migrate/migrate-from-rss.sh /etc/apache2/sites-available/default-ssl.conf
```

途中で失敗したら、Apache と cron を元に戻して終わる。

## 確認

ブラウザで `https://example.com/restricted/own_reader/` を開き、ログインしてから次を確かめる。

- 設定画面でフィードを登録すると、記事が一覧に出る
- 次の URL がどれも 404 になる
  - `https://example.com/restricted/own_reader/lib/db.php`
  - `https://example.com/restricted/own_reader/bin/fetch.php`
- 定期取得が動いている(15 分ほど待ってから)

```sh
journalctl -t own_reader --since today
# 手で 1 回動かすとき
sudo -u www-data php /var/www/html/restricted/own_reader/bin/fetch.php
```

取得の時期が来たフィードがなく、削除する記事もない回は、何も出力しない。
PHP のエラーは、画面からの操作なら `/var/log/apache2/error.log` に `own_reader:` を頭に付けて出る。

## 更新

手元(開発マシン)で実行する。ビルドは手元で行い、rsync で ssh 越しに置くので、サーバ側に Node やソースは要らない。

```sh
cd ~/src/own_reader && nvm use
deploy/deploy-app.sh -n <ホスト>:/var/www/html/restricted/own_reader   # 中身が変わるファイルを見るだけ
deploy/deploy-app.sh    <ホスト>:/var/www/html/restricted/own_reader
```

サーバの上で直接置くときは、置き場所をパスだけにする(既定は `/var/www/html/restricted/own_reader`)。

DB のスキーマは、新しい版の最初のアクセス(画面か cron)で自動的に移行される(`api/lib/db.php` の `migrations()`)。

## バックアップ

DB は使用中でも壊さずに複製できるよう、SQLite の `VACUUM INTO` を使う。OpenRouter のキー(`openrouter.key`)は入らない。フィードの一覧だけなら、設定画面から OPML で書き出せる。

```sh
sudo -u www-data php -r '(new PDO("sqlite:/var/lib/own_reader/own_reader.sqlite"))->exec("VACUUM INTO \"/var/lib/own_reader/backup.sqlite\"");'
sudo cp /var/lib/own_reader/backup.sqlite ~/own_reader-$(date +%Y%m%d).sqlite && sudo chown "$USER" ~/own_reader-$(date +%Y%m%d).sqlite
sudo rm /var/lib/own_reader/backup.sqlite
```
