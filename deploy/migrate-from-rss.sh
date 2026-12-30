#!/bin/sh
# 以前の名前 rss から own_reader へ、データ・cron・Apache の設定を切り替える。サーバの上で root で 1 回だけ実行する。
# 使い方: sudo sh migrate-from-rss.sh <Apache の設定ファイル>
# 先に deploy-app.sh で新しいアプリを置いておくこと。同じディレクトリに cron-own_reader が要る。
# 元のデータ(/var/lib/rss)と以前のアプリのディレクトリは消さない。途中で失敗したら Apache と cron を元に戻す。
set -eu
conf=${1:?Apache の設定ファイルを指定してください}
here=$(cd "$(dirname "$0")" && pwd)
app=/var/www/html/restricted/own_reader
old=/var/lib/rss
new=/var/lib/own_reader
stamp=$(date +%Y%m%d%H%M%S)
backup=/root/own_reader-migrate-$stamp

fail() { echo "中止: $*" >&2; exit 1; }
[ "$(id -u)" = 0 ] || fail "root で実行してください"
conf=$(readlink -f "$conf")
[ -f "$conf" ] || fail "$conf がありません"
[ -f "$app/api.php" ] || fail "$app にアプリがありません。先に deploy-app.sh で置いてください"
[ -f "$here/cron-own_reader" ] || fail "cron-own_reader がありません"
[ -f "$old/rss.sqlite" ] || fail "$old/rss.sqlite がありません"
[ ! -e "$new" ] || fail "$new がすでにあります(切り替え済み?)"
grep -q '<Directory /var/www/html/restricted/rss>' "$conf" || fail "$conf に rss の設定が見つかりません"
grep -q 'RedirectMatch 404 "^/restricted/rss/(lib|bin)(/|\$)"' "$conf" || fail "$conf に rss の RedirectMatch が見つかりません"
apachectl configtest || fail "変更前の Apache の設定に誤りがあります"

mkdir -m 0700 "$backup"
cp -p "$conf" "$backup/apache.conf"
[ ! -f /etc/cron.d/rss ] || cp -p /etc/cron.d/rss "$backup/cron-rss"
echo "控え: $backup"

rollback() {
    trap - EXIT
    echo "失敗したので元に戻します" >&2
    cp -p "$backup/apache.conf" "$conf"
    [ ! -f "$backup/cron-rss" ] || cp -p "$backup/cron-rss" /etc/cron.d/rss
    rm -f /etc/cron.d/own_reader
    # このスクリプトが作ったコピーなので、残さず避けておく(元のデータは $old にそのままある)
    [ ! -e "$new" ] || mv "$new" "$backup/data"
    [ ! -e "$new.tmp-$stamp" ] || mv "$new.tmp-$stamp" "$backup/data-tmp"
    apachectl configtest && systemctl reload apache2
    exit 1
}
trap rollback EXIT
trap 'exit 1' INT TERM HUP

# 1. 定期取得を止め、動いている回があれば終わるまで待つ
rm -f /etc/cron.d/rss
[ ! -e "$old/fetch.lock" ] || flock -w 300 "$old/fetch.lock" true

# 2. 以前の URL を新しい URL へ転送する(これ以後、以前のアプリは DB に書かない)
sed -i \
    -e 's#<Directory /var/www/html/restricted/rss>#<Directory /var/www/html/restricted/own_reader>#' \
    -e 's#^\([[:space:]]*\)RedirectMatch 404 "^/restricted/rss/(lib|bin)(/|\$)"#\1RedirectMatch 404 "^/restricted/own_reader/(lib|bin)(/|$)"\n\1\# 以前の名前(rss)で開いたときは移す\n\1Redirect permanent /restricted/rss /restricted/own_reader#' \
    "$conf"
diff "$backup/apache.conf" "$conf" || true
grep -q 'RedirectMatch 404 "^/restricted/own_reader/(lib|bin)' "$conf"
apachectl configtest
systemctl reload apache2
sleep 3 # 以前のアプリが受け付け済みの処理を終えるのを待つ

# 3. データを写す。VACUUM INTO は、WAL に残っている分も含めて 1 つのファイルにする。
#    途中のものをアプリに見せないよう、別の名前で作ってから置き換える
install -d -o www-data -g www-data -m 0750 "$new.tmp-$stamp"
su -s /bin/sh www-data -c "php -r '
    \$o = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
    \$src = new PDO(\"sqlite:$old/rss.sqlite\", null, null, \$o);
    \$src->exec(\"PRAGMA busy_timeout = 10000\");
    \$src->exec(\"VACUUM INTO \\\"$new.tmp-$stamp/own_reader.sqlite\\\"\");
    \$dst = new PDO(\"sqlite:$new.tmp-$stamp/own_reader.sqlite\", null, null, \$o);
    if (\$dst->query(\"PRAGMA integrity_check\")->fetchColumn() !== \"ok\") { fwrite(STDERR, \"integrity_check に失敗\\n\"); exit(1); }
    foreach ([\"feeds\", \"articles\", \"categories\", \"settings\", \"purged\"] as \$t) {
        \$a = \$src->query(\"SELECT COUNT(*) FROM \$t\")->fetchColumn();
        \$b = \$dst->query(\"SELECT COUNT(*) FROM \$t\")->fetchColumn();
        echo \"\$t: \$a -> \$b\\n\";
        if (\$a !== \$b) { fwrite(STDERR, \"件数が合いません\\n\"); exit(1); }
    }
'"
mv "$new.tmp-$stamp" "$new"

# 4. 新しいアプリで 1 回取得し(DB の移行もここで行われる)、動いたら cron に入れる
su -s /bin/sh www-data -c "php $app/bin/fetch.php"
install -m 0644 -o root -g root "$here/cron-own_reader" /etc/cron.d/own_reader

trap - EXIT
echo "切り替えました。/restricted/own_reader/ を開いて確かめてください。"
echo "元のデータは $old、設定の控えは $backup にあります。"
