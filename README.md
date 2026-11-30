# WALK QUEST

WALK QUEST は、現在地の近くで撮られた写真を手がかりに、その場所を探す散歩ゲームです。スマートフォンを持って街を歩き、写真に写る建物や道の形を実際の景色と見比べます。現代と昭和の写真から、街の今と昔を知るきっかけをつくります。

## 遊び方

1. 散歩に使える時間と写真の時代を選びます。現地探索では位置情報を許可すると、歩ける範囲にある候補から写真が1枚出題されます。
2. 写真、方角、移動に応じた手がかりを頼りに、撮影地点を探します。
3. 地図に回答ピンを置いて確定すると、正解地点、得点、写真の出典が表示されます。

## 現行の仕様

| 項目 | 仕様 |
| --- | --- |
| 散歩時間 | 往復15・30・45・60分から選択。初期値は30分。目的地までの直線距離の上限は順に約400 m、800 m、1.2 km、1.6 km。 |
| 写真と時代 | 現地探索では、Wikimedia Commons に撮影地点と撮影年を確認できる写真がある地域で遊べます。現代では直近5年の写真を優先し、撮影年を表示します。昭和では撮影時期と場所が分かり、利用条件を満たす写真を出題します。 |
| 出題のばらつき | 方角と距離帯を分けて抽選し、直近4回の出題地点とその約100 m以内の候補を後回しにします。15分で候補がなければ、30分で探し直せます。 |
| ヒント | 8方位と写真のヒントを確認できます。おおよその直線距離は1ラウンド2回まで。移動に応じて「近づきました」「遠ざかりました」を表示します。 |
| 回答と採点 | 回答ピンの60 m以内で確定できます。正解地点からの誤差が10・30・50・100 m以内の順に100・90・70・40点、100 m超は0点です。散歩時間による減点はありません。 |
| 渋谷デモ | 位置情報の許可なしで遊べます。地図をタップして移動を再現し、現代と昭和の出題を試せます。 |

出題範囲は、徒歩70 m/分と道路の迂回係数1.3を使って見積もります。実際の所要時間は道路や信号で変わります。渋谷デモの出題地点と出典は `src/config/walk_spots.php`、写真は `src/storage/app/walk-photos/` にあります。

## 公開環境と位置情報

Render 上で HTTPS の Web アプリとして公開しています。サーバーは PHP と Laravel、地図は Leaflet と OpenStreetMap を使っています。現地探索では、ブラウザで位置情報を許可します。

Wikimedia Commons へ写真検索に送る座標は、小数第2位までに丸めます。現在地から候補までの距離計算と採点はアプリ側で行います。現地の方角・距離ヒントと回答には、取得から60秒以内で測位精度80 m以内の位置情報を使います。

## 今後の展望

### 現代写真の精度と出題範囲を広げる

地形と周辺環境の調査には Google Earth を活用します。出題に使う地上写真の取得には Google Maps Platform の Street View Static API を候補とし、撮影時期と撮影座標が取得できる画像を優先します。歩道から同じ景色を確かめられる地点で出題できるか検証します。

まず複数地域で、15分・30分の範囲で出題できた割合、写真の撮影年、現地の景色との一致を比べます。画像の掲載方法、既存地図との併用、キャッシュの扱い、課金と利用上限を確認してから採用範囲を決めます。

### 昭和写真を増やす

昭和館デジタルアーカイブや自治体の資料から、撮影年・場所・方向を追える写真を集めます。利用条件を資料ごとに確認し、撮影者、出典、利用許諾、必要なクレジットを記録します。

古写真と同じ方向を望める現在の歩道を現地で確かめ、正解地点として登録します。渋谷で出題を増やしながら、現代の写真と見比べられる組み合わせを別の地域にも広げます。

## ローカル起動

既存の Docker Compose 構成を使います。初回はリポジトリのルートで次を実行してください。

```sh
cp -n src/.env.example src/.env
docker compose up -d web
docker compose exec --user "$(id -u):$(id -g)" app composer install
docker compose exec --user "$(id -u):$(id -g)" app php artisan key:generate
docker compose exec app find storage/framework storage/logs bootstrap/cache -type d -exec chgrp www-data '{}' +
docker compose exec app find storage/framework storage/logs bootstrap/cache -type d -exec chmod 2775 '{}' +
```

既存の環境で APP_KEY を設定済みの場合、key:generate は省略してください。2回目以降は `docker compose up -d web` で起動します。[localhost](http://localhost/) を開き、「渋谷デモを試す」で一連の操作を試せます。ゲームはデータベースのマイグレーションやフロントエンドのビルドを必要としません。地図タイルの表示にはインターネット接続が必要です。

## Render で提出用 URL を作る

Web Service の Language に Docker を選び、公開したいブランチを指定します。Root Directory は空欄、Dockerfile Path は `./Dockerfile`、Docker Command は空欄にします。ゲームの画面と API はこのコンテナ単体で動きます。Render が発行する HTTPS URL を開いて動作を確認してください。

初期設定ではアプリキーを起動時に生成します。再起動するとプレイ中の探索は引き継がれません。

## 同じ Wi-Fi のスマートフォンで開く

PC で Docker を起動した状態で、スマートフォンを同じ Wi-Fi に接続します。Windows の Wi-Fi の IPv4 アドレスが 192.168.3.9 の場合、デモは `http://192.168.3.9/` で遊べます。

GPS を使う場合は WSL のリポジトリ直下で `sh docker/mobile/start.sh 192.168.3.9` を実行します。Wi-Fi の IP が変わった場合は新しいアドレスで再実行してください。初回または証明書再発行後は `src/public/walk/mobile-ca.cer` をスマートフォンに渡して CA 証明書としてインストールします。Wi-Fi 経由で取得する場合は `http://192.168.3.9/walk/mobile-ca.cer` を開き、証明書の SHA-256 指紋が起動時の出力と一致することを確認してください。iPhone は「設定 → 一般 → 情報 → 証明書信頼設定」で「WALK QUEST local Wi-Fi CA」を信頼します。Android は「暗号化と認証情報」から CA 証明書をインストールします。

スマートフォンで `https://192.168.3.9:8443/` を開き、位置情報を許可してください。この URL が使える範囲は PC と通信できるローカルネットワーク内です。

## テスト

```sh
docker compose exec app php artisan test --filter=WalkQuestTest
```

## 参考資料

- [Google Earth 公式リファレンス](https://developers.google.com/maps/documentation/earth/quick-reference)
- [Street View Static API 画像メタデータ](https://developers.google.com/maps/documentation/streetview/metadata)
- [Street View Static API ポリシーと出典表記](https://developers.google.com/maps/documentation/streetview/policies)
- [Street View Static API 使用量と請求](https://developers.google.com/maps/documentation/streetview/usage-and-billing)
- [昭和館デジタルアーカイブ 利用条件](https://search.showakan.go.jp/about/)
