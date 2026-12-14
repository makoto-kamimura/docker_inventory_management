# ストクル — Stock＋Cycle（docker_inventory_management）

> **使ったら減らす、足したら増やす。在庫の出入りを、1回の操作で。**

社内の備品・消耗品を、**Web・スマートフォン・音声（Alexa）**のどこからでも1個単位で増減できる在庫管理アプリ。バーコードを読めば在庫が増え、「アレクサ、〇〇を払い出して」で減る。補充した金額と期限も記録され、在庫数と補充金額の推移をグラフで確かめられる。

> **ストクル** は本システムの呼称（旧称：在庫管理システム）。画面上のアプリ名と Alexa スキルの呼び出し名は「ストクル」。リポジトリ名・パッケージ名・Docker サービス名などの識別子は変更していない。

## コンセプト

備品の在庫表は、棚から取った人が記録を忘れると、すぐに実際の数とずれる。ずれた在庫表は信用されず、結局は棚を見に行くことになる。

ストクルは、**記録の手間を「1回の操作」まで減らす**ことで、在庫表を実物に近い状態に保つ。

| 考え方 | 内容 |
|---|---|
| 増減は、1回の操作で | 一覧の `＋` / `−`、バーコードの読み取り、Alexa への一言のどれでも、在庫を増減できる（Alexa では「マウスを3個」のように個数も言える） |
| 手が空いていなくても | 両手がふさがっていても、Alexa に品名を言うだけで払い出せる |
| 補充のときだけ、少し詳しく | 在庫切れから補充するときだけ、単価と期限を記録する（任意）。ふだんの増減は即時に反映する |
| 誰が動かしたかを残す | 増減のたびに、日時と操作したユーザーを履歴に残す |
| 数字で振り返る | 在庫数と補充金額の推移を、日毎・月毎、全体・カテゴリ別のグラフで確かめる |

| 項目 | 内容 |
|---|---|
| ステータス | **主要機能は実装済み**（Web・モバイル・Alexa）。認可ロール・CI は未実装（[開発ロードマップ](#8-開発ロードマップ)） |
| 作成者 | **Makoto Kamimura** — [@makoto-kamimura](https://github.com/makoto-kamimura) |

このREADMEは、プロジェクト紹介と仕様書を兼ね、次の2部と付録で構成する。運用手順などの補足資料は [docs/](docs/) に置く。

| 部 | 内容 | 主な読者 |
|---|---|---|
| [第1部 概要説明](#第1部-概要説明) | 目的、用語、機能と画面の仕様、Alexa スキル、ロードマップ | すべての人 |
| [第2部 技術説明](#第2部-技術説明) | 技術スタック、システム構成、クイックスタート、実装方針、データモデル、API、非機能要件、本番構成 | 開発者 |
| [付録](#付録) | 決定事項、未決事項 | すべての人 |

## 目次

- [コンセプト](#コンセプト)
- [第1部 概要説明](#第1部-概要説明)
  - [特徴](#特徴) / [使い方のイメージ](#使い方のイメージ)
  - [1. 概要](#1-概要) / [2. 用語](#2-用語) / [3. ユーザー種別と権限](#3-ユーザー種別と権限) / [4. 基本フロー](#4-基本フロー) / [5. 画面一覧](#5-画面一覧)
  - [6. 機能要件](#6-機能要件) / [7. Alexa スキル](#7-alexa-スキル) / [8. 開発ロードマップ](#8-開発ロードマップ)
- [第2部 技術説明](#第2部-技術説明)
  - [9. 技術スタックとシステム構成](#9-技術スタックとシステム構成)（[クイックスタート](#96-クイックスタート)・[CI と Issue の対応](#97-ci-と-issue-の対応)を含む）
  - [10. 認証の実装](#10-認証の実装) / [11. 機能ごとの実装方針](#11-機能ごとの実装方針) / [12. データモデル](#12-データモデル) / [13. API](#13-api)
  - [14. 非機能要件](#14-非機能要件) / [15. 本番デプロイ構成](#15-本番デプロイ構成)
- [付録](#付録)
  - [16. 決定事項](#16-決定事項) / [17. 未決事項](#17-未決事項)
- [ドキュメント](#ドキュメント) / [License](#license)

---

# 第1部 概要説明

サービスの目的・機能・画面の仕様をまとめる。技術的な内容は[第2部](#第2部-技術説明)に分ける。

## 特徴

Web とモバイルは同じ機能を持つ（画面構成のみ各プラットフォーム向けに最適化）。

| 特徴 | 内容 |
|---|---|
| 在庫一覧 | 在庫の +1 / −1、フィルタ（すべて / 在庫切れ / 期限 1ヶ月以内）、補充モード（カテゴリごと）/ 棚卸しモード（保管場所ごと）の切り替え |
| 品目の編集 | 名前・バーコード・カテゴリ・グループ・保管場所の変更、削除、増減履歴の表示 |
| 在庫切れからの補充 | 在庫 0 からの +1 時に単価と期限を記録（任意） |
| バーコードスキャン | 起動直後のスキャン画面から読み取る。登録済みなら入庫（+1）/ 払い出し（−1）を選び、未登録なら物品追加へ（バーコードを引き継ぐ）。入庫したら、品目の保管場所を「しまう場所」として案内する。Web はキーボード入力 / USB バーコードリーダー、モバイルはカメラで読み取る |
| 物品追加 | 初期在庫・単価・期限・グループ・保管場所を指定して登録。名前やスキャンしたバーコードから、似た品目に合わせてカテゴリ・グループ・保管場所を自動で選ぶ（AI は使わない） |
| 整理の提案 | 登録済みの品目を見て、カテゴリのそろっていないグループ、グループに入れられる品目、新しくまとめられる品目、カテゴリを移した方がよい品目を提案し、ボタンで当てはめる |
| マスタ管理 | カテゴリ / グループ / 保管場所の追加・名前の変更・削除 |
| 分析 | 在庫数・補充金額の推移（日毎 / 月毎、総合計 / カテゴリ別） |
| Alexa で払い出し | 「アレクサ、ストクルでマウスを2個払い出して」のように、声で払い出す。在庫の確認と、直前の払い出しの取り消しもできる |
| テナント分離 | データはテナント単位で分離され、ユーザーは自分のテナントの品目だけを扱う |

## 使い方のイメージ

```mermaid
flowchart LR
  A["物品を登録する<br/>（カテゴリ・保管場所・バーコード）"] --> B["補充したら<br/>＋1 / バーコードを読む"]
  B --> C["使ったら<br/>−1 / Alexa に品名を言う"]
  C --> D["在庫切れ・期限間近を<br/>一覧で絞り込む"]
  D --> B
  C --> E["在庫数と補充金額の<br/>推移を分析で見る"]
```

## 1. 概要

### 1.1 ポジショニング

社内（小規模なオフィス・家庭）向けの簡易在庫管理。発注・仕入先・ロット管理のような業務システムの機能は持たず、**「いま何個あるか」と「いつ・誰が・いくらで増減したか」**を正確に残すことに絞る。

### 1.2 原則

- 在庫の増減は 1 個単位の操作を基本にし、増減のたびに履歴を残す。
- 補充金額と期限は、在庫切れからの補充と物品追加のときだけ尋ねる（任意入力）。
- Web とモバイルは同じ機能・同じ表示ロジックを持つ（[11.4節](#114-web-とモバイルの共通ロジック)）。
- データはテナント単位で分離する。

## 2. 用語

| 用語 | 意味 |
|---|---|
| 品目（物品・Item） | 在庫を数える単位。名前・バーコード・カテゴリ・グループ・保管場所・在庫数を持つ |
| カテゴリ | 品目の分類（必須）。在庫一覧の補充モードと、分析の「カテゴリ別」集計の単位 |
| グループ | カテゴリとは別に、品目を任意にまとめる単位（任意） |
| 保管場所 | 品目を置いている場所の自由記述（任意）。空白（全角・改行を含む）で区切ると、画面では段ごとに囲んで「›」でつなぐ（`キッチン 吊り戸棚 左` → キッチン › 吊り戸棚 › 左）。在庫一覧の棚卸しモードの単位で、スキャンから入庫したときに「しまう場所」として案内する |
| 履歴 | 在庫の増減 1 回ごとの記録。増減数・日時・操作したユーザー・補充金額・期限を持つ |
| 補充金額 | 在庫 0 からの補充時、または物品追加時に記録する金額（円・任意） |
| 期限 | 補充した物品の使用期限・賞味期限（任意）。一覧では、履歴に記録された最も早い期限を使って「期限 1ヶ月以内」を絞り込む |
| 払い出し | 在庫を 1 個減らす操作（−1） |
| 補充モード | 在庫一覧の並べ方の一つ。カテゴリごとに並べ（中はグループ順）、何が切れていて何を足すかを確かめる（既定） |
| 棚卸しモード | 在庫一覧の並べ方の一つ。保管場所ごとに並べ（中はカテゴリ → グループ順）、棚を回って実物の数と照らし合わせる |
| テナント | データを分離する単位。ユーザー・品目・マスタはいずれか 1 つのテナントに属する（`demo` / `main`） |

## 3. ユーザー種別と権限

| 種別 | 内容 |
|---|---|
| ユーザー | メールアドレスとパスワードでログインする。所属テナントの品目・マスタ・履歴をすべて操作できる |
| Alexa スキル | 環境変数 `API_TOKEN` の Alexa 用トークン（`php artisan inventory:alexa-token` で発行）の持ち主として API を呼ぶ。できるのは品目の参照と増減だけで、操作対象はその人のテナントの品目（[D13](#16-決定事項)） |

- ユーザーはシーダー（または artisan）で作成する。画面からの新規登録・ユーザー管理はない（[docs/runbooks/operation.md §3.5](docs/runbooks/operation.md)）。
- 認可ロール（管理者 / 一般などの権限差）はない（[Q1](#17-未決事項)）。
- デモアカウント（`admin@example.com` / `user@example.com`、パスワード `password`）は `demo` テナントに属し、demo のサンプルデータだけが見える。パスワードは公開前提の値なので、実運用のユーザーには使わない。

## 4. 基本フロー

| # | フロー | 内容 |
|---|---|---|
| 4.1 | ログイン | メールアドレスとパスワードでログインする。`demo` テナントのユーザーには、ヘッダーに「デモ環境（サンプルデータ）」を表示する |
| 4.2 | 物品を追加する | 名前・カテゴリ・初期在庫（必須）と、バーコード・グループ・保管場所・単価・期限（任意）を入力する。初期在庫が 1 以上なら履歴に記録する。カテゴリ・グループ・保管場所は、名前とバーコードから自動で選ぶ（自分で選んだ欄は変えない） |
| 4.3 | 増やす・減らす | 一覧の `＋` / `−` で 1 個ずつ増減する。在庫 0 での `−` はできない |
| 4.4 | 在庫切れから補充する | 在庫 0 の品目を `＋` したとき（バーコード経由を含む）だけ、単価と期限の入力モーダルを出す。どちらも省略できる |
| 4.5 | バーコードを読む | 登録済みなら在庫 +1（在庫 0 なら 4.4 のモーダル）。未登録なら、読んだバーコードを引き継いで物品追加へ進む |
| 4.6 | 絞り込む・並べ替える | 「すべて / 在庫切れ / 期限 1ヶ月以内」で絞り込み、「補充モード / 棚卸しモード」で並べ方を切り替える |
| 4.7 | 分析する | 在庫数（水準）または補充金額（合計）を、日毎 / 月毎・総合計 / カテゴリ別の折れ線で見る |
| 4.8 | Alexa で払い出す | 「アレクサ、ストクルを開いて」→ 品名（と個数）を言うと払い出し、残数を答える。在庫の確認と取り消しもできる（[第7章](#7-alexa-スキル)） |
| 4.9 | 整理する | 在庫一覧の「整理」から整理の提案を開き、提案ごとに「当てはめる」か「見送る」を選ぶ（[11.8節](#118-品目の振り分けの推定と整理の提案)） |

## 5. 画面一覧

### 5.1 Web（Next.js）

| ログイン | 在庫一覧 |
| --- | --- |
| ![Web ログイン画面](docs/screenshots/web-login.png) | ![Web 在庫一覧画面](docs/screenshots/web-list.png) |

| 画面 | 内容 |
|---|---|
| ログイン | メールアドレス・パスワード。ログイン状態は保持する |
| スキャン | ログイン後の初期画面。スキャンボタンからバーコードを入力し、登録済みなら入庫 / 払い出しを選ぶ。入庫したら、しまう場所（品目の保管場所）を大きく出す。保管場所が未設定なら、その場で設定に進める |
| 在庫一覧 | フィルタ・表示切り替え（セクションは初期状態で折りたたみ）・`＋` / `−`・品目の編集（名前・バーコード・カテゴリ・グループ・保管場所・削除）・履歴モーダル。期限のある品目は、最も近い期限を常に表示する（期限切れは赤、30 日以内は黄、それより先は灰色）。「整理」ボタン（提案の件数つき）から整理の提案を開く |
| 物品追加 | 4.2 の入力項目。自動で選んだ欄には、理由（例: 同じメーカーの「〇〇」）を出す |
| マスタ管理 | カテゴリ / グループ / 保管場所のタブ。追加、名前の変更（各行の「編集」）、削除。保管場所は段ごとに分けて表示する |
| 分析 | 在庫数 / 金額の切り替え、日毎 / 月毎、総合計 / カテゴリ別 |

### 5.2 モバイル（Expo）

![Mobile ログイン画面](docs/screenshots/mobile-login.png)

<!-- TODO: 在庫一覧・分析タブのスクリーンショットを追加 -->

Web と同じ画面構成（タブと画面見出しのアイコンも Web と同じ）に、プルリフレッシュとカメラによるバーコードスキャンを加える。ログイン状態は `expo-secure-store` に保存し、アプリを再起動しても保持する。

### 5.3 Alexa スキル

実際にスキルを呼び出したときの応答ログ（改称前の呼び出し名「在庫管理」で取得したもの）：

![Alexa 応答デモ](docs/screenshots/alexa-demo.png)

## 6. 機能要件

| ID | 機能 | 概要 | 対応 |
|---|---|---|---|
| F-01 | 在庫一覧 | カテゴリ・グループ・保管場所を同梱し、名前順で返す。単価の平均（`avg_amount`）と最も早い期限（`nearest_expires_at`）を付ける | Web / モバイル |
| F-02 | 物品追加 | 4.2 の項目で登録。初期在庫 > 0 なら履歴（金額・期限つき）を追加 | Web / モバイル |
| F-03 | 払い出し（−1） | 1 個（Alexa は指定した個数）減らして履歴を追加。在庫が足りなければ 409 | Web / モバイル / Alexa |
| F-04 | 在庫増（+1） | 1 個増やして履歴を追加。在庫 0 からの補充時のみ金額・期限を記録。Alexa は払い出しの取り消しに使う | Web / モバイル / Alexa |
| F-05 | バーコードスキャン | 一致なら入庫（+1。在庫 0 なら金額入力へ）/ 払い出し（−1）を選ぶ、未登録は物品追加へ。入庫のあとはしまう場所を案内する（[11.1節](#111-バーコードスキャンの応答契約)） | Web（キーボード / USB リーダー）/ モバイル（カメラ） |
| F-06 | 品目の編集 | 名前・バーコード・カテゴリ・グループ・保管場所の変更、品目の削除 | Web / モバイル |
| F-07 | 履歴 | 新しい順に、日時・増減数・更新者・金額・期限を表示。Alexa からの増減は、更新者の横に「（Alexa）」と出す | Web / モバイル |
| F-08 | 絞り込み・表示切り替え | すべて / 在庫切れ / 期限 1ヶ月以内、補充モード（カテゴリごと）/ 棚卸しモード（保管場所ごと） | Web / モバイル |
| F-09 | マスタ管理 | カテゴリ / グループ / 保管場所の一覧・追加・名前の変更・削除（[11.3節](#113-マスタの削除ルール)）。名前を変えても、品目とのひも付けは変わらない | Web / モバイル |
| F-10 | 分析 | 在庫数 / 補充金額 × 日毎 / 月毎 × 総合計 / カテゴリ別の時系列 | Web / モバイル |
| F-11 | 認証 | ログインでトークンを発行し、以降の API に付与。ログアウトで失効 | Web / モバイル |
| F-12 | テナント分離 | すべてのデータを所属テナントで絞り込む | API |
| F-13 | Alexa 払い出し | 品名と個数を認識して払い出し、残数を告知する。在庫の確認、直前の払い出しの取り消し | Alexa |
| F-14 | 振り分けの推定 | 物品追加で、名前とバーコードからカテゴリ・グループ・保管場所を選ぶ（[11.8節](#118-品目の振り分けの推定と整理の提案)） | Web / モバイル |
| F-15 | 整理の提案 | 登録済みの品目のカテゴリ・グループの直し方を提案し、当てはめる（[11.8節](#118-品目の振り分けの推定と整理の提案)） | Web / モバイル |

## 7. Alexa スキル

### 7.1 概要

| 項目 | 値 |
|---|---|
| スキル種別 | カスタムスキル |
| 呼び出し名 | `ストクル` |
| 対応言語 | 日本語（ja-JP） |
| バックエンド | **方式 A**：AWS Lambda（Node.js 22.x）/ **方式 B**：自サーバーの Express（`alexa-server` コンテナ） |
| 対応操作 | 払い出し（個数の指定ができる）、在庫の確認、直前の払い出しの取り消し |
| API の権限 | Alexa 用のトークン（品目の参照と増減だけができる。期限つき。[D13](#16-決定事項)） |

| 方式 | バックエンド | 概要 |
|---|---|---|
| A: Lambda | AWS Lambda（Node.js 22.x） | `app/alexa/skill.zip` を Lambda にアップロード |
| B: 自サーバー | `alexa-server` コンテナ（Express） | `docker compose up -d --build alexa-server` で起動 |

ハンドラーは `app/alexa/skill/lib/` の 1 か所にあり、Lambda の入口（`index.js`）と自サーバーの入口（`server.js`）が同じものを使う（[D6](#16-決定事項)）。セットアップ手順は [docs/runbooks/alexa-setup.md](docs/runbooks/alexa-setup.md) を参照。

### 7.2 対話フロー

```
ユーザー : 「アレクサ、ストクルを開いて」
Alexa   : 「ストクルを開きました。何を払い出しますか？」
ユーザー : 「マウスを2個」
Alexa   : 「マウスを2個払い出しました。残り3個です。ほかに払い出すものはありますか？」
ユーザー : 「間違えた、取り消して」
Alexa   : 「マウスの払い出し2個を取り消しました。残り5個です。ほかに払い出すものはありますか？」
ユーザー : 「ボールペンの在庫は？」
Alexa   : 「ボールペン（黒）は10個、ボールペン（赤）は2個です。ほかに何かありますか？」
ユーザー : 「大丈夫」
Alexa   : 「ストクルを閉じます。」
```

一言で呼び出すこともできる（「アレクサ、ストクルでマウスを払い出して」「アレクサ、ストクルでマウスの在庫を教えて」）。

| 場面 | 応答 |
|---|---|
| 品名が完全に一致した | そのまま払い出す（10 個以上のときは「〜を10個払い出しますか？」と確かめる） |
| 一部だけが一致する品目が 1 つ（例：「ウォッシュ」→「マウスウォッシュ」） | 「マウスウォッシュを1個払い出しますか？」と確かめ、「はい」で払い出す。「いいえ」ならやめる |
| 一部だけが一致する品目が 2〜3 個 | 「ボールペン（黒）、ボールペン（赤）のどれですか？」と品名だけを聞き直す（言われた個数はセッションに残し、次に品名だけが言われたときに使う） |
| 当てはまる品目が 4 個以上 / 見つからない | 品名を言い直してもらう（セッションは続ける） |
| 同じ名前の品目が複数ある | 音声では選べないので、Web かアプリで払い出すよう案内する |
| 在庫が足りない | 「マウスは残り2個のため、3個は払い出せません。」 |
| 取り消し | 開いているあいだの、直前の払い出し 1 回分だけを戻す（在庫を戻す履歴を足す） |
| トークンが無効・期限切れ | 「ストクルの設定に問題があり…管理者に連絡してください。」と答えて閉じる |

### 7.3 インテント

| インテント | 役割 | サンプル発話（抜粋） |
|---|---|---|
| `DecrementStockIntent` | 払い出し。スロット `ItemName`（`ITEM_NAME`）と `Quantity`（`AMAZON.NUMBER`。省略時 1） | `{ItemName}` / `{ItemName} を払い出して` / `{ItemName} を {Quantity} 個使った` |
| `CheckStockIntent` | 在庫の確認（スロット `ItemName`） | `{ItemName} の在庫は` / `{ItemName} は何個ある` / `{ItemName} の残り` |
| `UndoIntent` | 直前の払い出しの取り消し | 取り消して / 元に戻して / 間違えた |
| `AMAZON.YesIntent` | 確かめたときの「はい」 | はい / お願いします / それで |
| `AMAZON.NoIntent` | 確かめたときの「いいえ」（払い出しをやめる）。それ以外のときは終了 | 大丈夫 / いいえ / やめて |
| `AMAZON.HelpIntent` | 使い方の案内 | 使い方 / 何ができるの |
| `AMAZON.CancelIntent` / `AMAZON.StopIntent` / `AMAZON.NavigateHomeIntent` | 終了 | （組み込み） |
| `AMAZON.FallbackIntent` | 聞き取れないときに品名を聞き直す | （組み込み） |

- 対話モデルは `app/alexa/interaction-model/ja-JP.json`。スロット型 `ITEM_NAME` の登録値は例として置いているもので、実際の品名は、スキルを開いたとき（または最初の応答のとき）に API から読み、**動的エンティティ**として Alexa に渡す（最大 100 件）。これに当たった発話は、品目 ID で特定する。
- 日本語のサンプル発話では、スロットの前後を半角スペースで区切る（`{ItemName} を {Quantity} 個使った`）。続けて書くと、モデルのビルドが `Parsing error in sample` で失敗する。
- 動的エンティティに当たらなかったときは、品名で探す。完全一致を優先し、なければ部分一致（2 文字以上）で探す。比べるときは全角半角・大文字小文字・空白・ひらがな / カタカナをそろえる（`lib/match.js`）。
- 品名は利用者が入力したものなので、読み上げの SSML に入れる前にエスケープする。

## 8. 開発ロードマップ

| 区分 | 内容 | 状態 |
|---|---|---|
| 実装済み | 在庫一覧・物品追加・増減と履歴、バーコードスキャン、補充金額と期限、カテゴリ / グループ / 保管場所、品目の編集・削除、分析、トークン認証、マルチテナント、Alexa スキル（方式 A / B）、本番構成（Caddy）、EAS Build | 完了 |
| 今後 | 認可ロール、画面からのユーザー管理、ログインで発行するトークンの有効期限、CI、エラーレスポンスの統一 | 未着手（[未決事項](#17-未決事項)） |

---

# 第2部 技術説明

実装に関わる技術的な内容をまとめる。機能の仕様は[第1部](#第1部-概要説明)を参照。

## 9. 技術スタックとシステム構成

### 9.1 技術スタック

| レイヤ | 技術 | 備考 |
|---|---|---|
| API（開発） | PHP 8.4 / Laravel 12 / Eloquent / FrankenPHP（`php-server`） | ソースを bind mount し即時反映（ワーカーではない通常のモードなので、リクエストごとに読み直す） |
| API（本番） | PHP 8.4 FPM（`php:8.4-fpm-alpine`）+ Composer `--no-dev` | `migrate --force` と `config:cache` を entrypoint で実行 |
| Web | Next.js 16（App Router）/ React 19 / Tailwind v4 / TypeScript | Docker（node:22-alpine）で起動。破壊的変更を含むため `app/web/AGENTS.md` に従う |
| モバイル | Expo 58 / React Native 0.88 / TypeScript / expo-camera / lucide-react-native（`react-native-svg`） | ホスト側で起動。`app/mobile/AGENTS.md` に従う。アイコンは Web（`lucide-react`）と同じ Lucide |
| Alexa | Node.js 22 / `ask-sdk-core` / `axios`（方式 B は `ask-sdk-express-adapter` / `express` を使う） | テストは `node --test`（`app/alexa/skill/test/`） |
| DB | MySQL 8.4（LTS） | 開発は phpMyAdmin 同梱 |
| リバースプロキシ（本番） | Caddy 2 | Let's Encrypt による自動 TLS |
| コンテナ | Docker Compose v2 | `version:` キーは書かない |

### 9.2 システム構成

```
┌─────────────────────┐     ┌─────────────────────────┐     ┌──────────────┐
│ Web :3000 (Next.js) │ ──▶ │  Laravel API :8000      │ ──▶ │  MySQL :3306 │
│  app/web (Docker)   │     │  app/backend (Docker)   │     │  (Docker)    │
└─────────────────────┘     │   - REST /api/*         │     └──────────────┘
┌─────────────────────┐ ──▶ │   - Eloquent ORM        │            ▲
│ Mobile (Expo)       │     │   - CORS (config/cors)  │            │
│  app/mobile (host)  │     └─────────────────────────┘            │
│  ＋カメラ/バーコード │                                ┌──────────────────┐
└─────────────────────┘                                │ phpMyAdmin :8080 │
┌─────────────────────┐     ┌─────────────────────────────────────────┐└──────────────────┘
│ Amazon Alexa        │ ──▶ │  バックエンド (方式 A / B から選択)       │
│  (音声インターフェース)│     │  A) Lambda  — app/alexa/skill/index.js  │
└─────────────────────┘     │  B) 自サーバー — app/alexa/skill/server.js│
                             │     Nginx → alexa_server コンテナ :3002  │
                             └──────────────────────┬──────────────────┘
                                                    │ Bearer token (Alexa 用)
                                                    ▼
                                       Laravel API (公開 HTTPS 必須)
```

- API / Web / DB / phpMyAdmin / alexa-server は `platform/docker-compose.yml` の 1 つの compose プロジェクト（`platform`）で起動する。
- モバイルはネイティブ機能（カメラ）とシミュレータに依存するため、Docker に含めずホスト側の Expo CLI で起動する。
- ブラウザ・端末から API へは、ホストの `localhost:8000` に直接アクセスする。`NEXT_PUBLIC_*` / `EXPO_PUBLIC_*` はクライアントのバンドルに埋め込まれる。

### 9.3 リポジトリ構成

```
docker_inventory_management/
├── app/
│   ├── backend/   Laravel 12 / PHP 8.4 (REST API)
│   ├── web/       Next.js 16 / React 19 (Tailwind v4)
│   │   └── src/   app/page.tsx (画面の状態管理) / components/ / lib/ (api.ts, inventory.ts)
│   ├── mobile/    Expo 58 / React Native 0.88 (TypeScript)
│   │   └── src/   components/ / api.ts / inventory.ts / styles.ts
│   └── alexa/     Alexa カスタムスキル (skill/: Lambda と自サーバー共通のハンドラー・Dockerfile、interaction-model/)
├── platform/
│   ├── docker/                  Dockerfile (php:8.4-fpm)
│   ├── docker-compose.yml       app / db / phpmyadmin / alexa-server / web
│   ├── docker-compose.prod.yml  本番構成 (Caddy リバースプロキシ)
│   ├── proxy/                   Caddyfile
│   ├── mysql/                   MySQL データ (gitignore)
│   └── .env.example             Docker 用環境変数の雛形
└── docs/
    ├── README.md                docs の案内
    ├── design/                  設計・計画の資料
    ├── runbooks/                運用手順書 (operation.md / alexa-setup.md)
    ├── incidents/               障害のふりかえり
    ├── tasks/                   不具合・要望のタスク
    ├── screenshots/             README 用スクリーンショット
    └── archive/                 旧 React Native 実装の参考保管
```

### 9.4 Docker Compose の構成（開発）

| サービス | URL / ポート | 役割 |
|---|---|---|
| `web` | <http://localhost:3000> | Next.js。既定は production モード（`next build` → `next start`）。`WEB_MODE=dev` で HMR |
| `app` | <http://localhost:8000> | Laravel API（`/api/*`、ヘルスチェック `/up`） |
| `phpmyadmin` | <http://localhost:8080> | DB 管理 UI |
| `db` | `localhost:3306` | MySQL 8.4（DB `inventory`）。healthcheck 後に `app` / `phpmyadmin` が起動する |
| `alexa-server` | 内部 `:3002` | Alexa 方式 B の Express サーバー（任意で起動。`app/alexa/skill/Dockerfile` からビルド） |

### 9.5 環境変数

`platform/.env`（compose）・`app/backend/.env`（Laravel）・`app/mobile/.env`（Expo）で管理する。

| 変数 | 既定 | 役割 |
|---|---|---|
| `MYSQL_ROOT_PASSWORD` / `MYSQL_DATABASE` / `MYSQL_USER` / `MYSQL_PASSWORD` | 開発用の既定値 | MySQL の初期化（本番では必ず差し替える） |
| `MIGRATE_MODE` | `migrate` | `migrate`＝差分マイグレーションのみ（データ保持）/ `fresh`＝`migrate:fresh --seed` |
| `WEB_MODE` | `production` | `production`＝`next build` → `next start` / `dev`＝`next dev`（HMR） |
| `NEXT_PUBLIC_API_BASE_URL` | `http://localhost:8000` | ブラウザから API を呼ぶ URL。本番は空（同一オリジン） |
| `EXPO_PUBLIC_API_BASE_URL` | `http://localhost:8000` | 端末から API を呼ぶ URL。実機では PC の LAN IP |
| `API_BASE_URL` / `API_TOKEN` | — | Alexa スキルの API 接続先と、Alexa 用トークン（`php artisan inventory:alexa-token <メール>` で発行。[D13](#16-決定事項)） |
| `ALEXA_SKILL_ID` | 空（すべての要求を断る） | Alexa スキルが受け付けるスキルの ID。方式 A（Lambda の環境変数）・方式 B とも必須（[D11](#16-決定事項)） |
| `OIDC_ISSUER` / `OIDC_CLIENT_ID` / `OIDC_CLIENT_SECRET` | 空（SSO は無効） | SSO の認証サーバーとクライアント（[10章](#10-認証の実装)） |
| `PUBLIC_BASE_URL` | — | アプリの公開 URL。認証サーバーに登録するリダイレクト URI は `{PUBLIC_BASE_URL}/api/auth/sso/callback` |
| `OIDC_REQUIRE_MFA` / `OIDC_DISPLAY_NAME` / `OIDC_MOBILE_REDIRECT_PREFIXES` / `OIDC_LINK_DENY_EMAIL_DOMAINS` / `OIDC_ALLOW_PASSWORD_FOR_SSO_ONLY` | `true` / `SSO` / `inventory://,exp://` / `example.com` / `false` | SSO の細かい設定。`wait-for-db.sh` が `.env` にも書き写す（配信と artisan のコマンドが同じ値を見るように） |

### 9.6 クイックスタート

```bash
# 1. 環境変数を準備
cp app/backend/.env.example app/backend/.env
cp platform/.env.example platform/.env       # DB パスワード / WEB_MODE 等を必要に応じて編集

# 2. 全サービス起動 (API + Web + DB + phpMyAdmin)
#    初回は MIGRATE_MODE=fresh で seed 投入
cd platform
MIGRATE_MODE=fresh docker compose up -d

# 3. APP_KEY 生成 (空のまま起動した場合)
docker compose exec app php artisan key:generate

# 4. 動作確認
open http://localhost:3000                   # Web UI (デモアカウントでログイン)
curl http://localhost:8000/up                # API ヘルスチェック (認証不要)
open http://localhost:8080                   # phpMyAdmin
```

`/api/login` 以外の API はトークン（Bearer）認証が必要：

```bash
TOKEN=$(curl -s -X POST http://localhost:8000/api/login \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"email":"admin@example.com","password":"password"}' | jq -r .token)
curl -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' http://localhost:8000/api/items
```

開発中に HMR が欲しい場合は `WEB_MODE=dev` を指定する：

```bash
WEB_MODE=dev docker compose up -d web        # その場で dev に切替
# もしくは platform/.env に WEB_MODE=dev を書いて永続化
```

モバイルは Docker に含めず、開発機から起動する：

```bash
cd app/mobile
cp .env.example .env        # EXPO_PUBLIC_API_BASE_URL を接続先 API に合わせて編集
npm install
npx expo start
```

詳細（モード切替・Docker を介さない直接起動・実機での実行・EAS Build・トラブルシュート）は [docs/runbooks/operation.md](docs/runbooks/operation.md) を参照。

### 9.7 CI と Issue の対応

すべての PR と `main` への push で、GitHub Actions の CI（`.github/workflows/ci.yml`）が動く。**PR は CI が通ってからマージする**（ブランチの保護は使っていないので、マージする人が結果を確かめる）。

| ジョブ | 内容 |
|---|---|
| `backend` | PHP 8.4 で `composer install` → `php artisan test`（SQLite のメモリ上の DB） |
| `web` | Node 22 で `npm ci` → `npm run lint` → `tsc --noEmit` → `npm run build` |
| `alexa` | Node 22 で `npm ci` → `npm test`（`node --test`） |
| `mobile` | Node 22 で `npm ci` → `tsc --noEmit` |
| `automation-guard` | AI エージェントの PR（ブランチ `claude/`）だけ。認証・スキーマ・依存・`platform/`・`.github/`・`docs/automation/` などに触れていたら落とす（`automation-guard.yml`。`pull_request_target` で `main` の定義のまま動かし、PR のコードは取り出さない） |

不具合・要望は GitHub の Issue で受け付ける（`.github/ISSUE_TEMPLATE/` のテンプレートを使う）。運用者が Issue にラベル `ai-fix` を付けるか、所有者が自分で Issue を立てると、Claude Code のルーティンが内容を分析し、仕様と違う動作や仕様にない要望なら修正の下書きの PR を作る（仕様どおりの動作などはコメントで答える）。マージは運用者が行う。手順は [docs/automation/](docs/automation/README.md) にある。脆弱性は Issue に書かず、GitHub の非公開の報告（Security → Report a vulnerability）で送ってほしい（ルーティンは脆弱性と読める Issue には何も書かない）。

## 10. 認証の実装

| クライアント | 方式 | 保存場所 |
|---|---|---|
| Web | Bearer トークン | `localStorage` |
| モバイル | Bearer トークン | `expo-secure-store`（Expo の Web 実行時は `localStorage`） |
| Alexa | Bearer トークン（環境変数 `API_TOKEN`。Alexa 用の、用途を絞ったもの） | Lambda / コンテナの環境変数 |

- `POST /api/login` でランダムなトークンを発行し、平文はこの応答で一度だけ返す。DB（`api_tokens.token`）には SHA-256 ハッシュだけを保存する。
- `AuthenticateToken` ミドルウェア（`auth.token` エイリアス）が `Authorization: Bearer <token>` を検証する。無い / 無効なら `401 {"message":"Unauthenticated."}`。
- Sanctum は使わず、依存を追加しない軽量実装とする（[D1](#16-決定事項)）。
- `POST /api/logout` で現在のトークンを失効させる。ログインで発行するトークンに有効期限はない（[Q2](#17-未決事項)）。
- **Alexa 用のトークン**（[D13](#16-決定事項)）: API のコンテナで `php artisan inventory:alexa-token <メールアドレス> [--days=365]` を実行して発行する。平文は実行時に一度だけ表示する。
  - `api_tokens.abilities` に、できる操作（`items:read`・`items:decrement`・`items:increment`）を持つ。`abilities` が null のトークン（ログインで発行するもの）は、今までどおりすべての API を使える。
  - 用途を絞ったトークンは、ルートに `ability:<操作>` のミドルウェアがあるときだけ通す（`AuthenticateToken` が既定で 403 にし、`EnsureTokenAbility` がその操作を持つかを確かめる）。今 `ability:` が付いているのは `GET /api/items`・`PUT /api/items/{item}/decrement`・`PUT /api/items/{item}/increment` だけ。
  - `api_tokens.expires_at` を過ぎたトークンは 401。既定の期限は 365 日（`--days=0` で無期限）。
  - 同じ人の Alexa 用トークンは、発行のたびに作り直す（前のものは使えなくなる）。`--revoke` で取り消すだけにもできる。
  - `login_method` は `cli`（運用者がサーバーで発行したもの）。パスワードのログインではないので、持ち主が「SSO だけ」にしても使える。
- **SSO でログイン**（任意。`OIDC_ISSUER`・`OIDC_CLIENT_ID`・`OIDC_CLIENT_SECRET` がそろったときだけ有効）: 共通の認証サーバー（OpenID Connect）でログインする。仕様は、認証サーバーのリポジトリの `docs/runbooks/app-integration.md` と同じ（ほかの自作アプリと共通）。
  - パスワードでログインしたあと、「アカウント」タブで自分の SSO のアカウントを連携した人だけが使える。新規登録はしない。メールアドレスの一致では自動でひも付けない。デモ用（`@example.com`）には連携できない。
  - 既定では、認証サーバーにパスキー（2 段階認証）でログインした人だけを通す（ID トークンの `amr` に `mfa`、`OIDC_REQUIRE_MFA`）。
  - ID トークンは、認証サーバーの公開鍵（`/.well-known/openid-configuration` の `jwks_uri`）で署名を確かめ、`iss`・`aud`・`exp`・`nonce` も確かめる（`firebase/php-jwt`、`App\Services\Sso\Oidc`）。
  - PKCE を二重に使う（クライアント ↔ API と、API ↔ 認証サーバー）。`state`・`intent`・結果コードは DB にハッシュだけを保存し、1 回で消す。Web はブラウザの `sessionStorage`、モバイルはメモリに `code_verifier` を持つ。
  - **SSO だけでログインする**（本人が「アカウント」で選ぶ）: オンにすると、パスワードでのログインを 403 で断り、パスワードで発行したトークン（`api_tokens.login_method = pwd`）はほかの端末のものも含めて 401 になる。オンにできるのは、連携済みで SSO でログイン中の人だけ。連携を解除すると外れる。非常用に `OIDC_ALLOW_PASSWORD_FOR_SSO_ONLY=true`。
- テナント分離は `App\Models\Concerns\BelongsToTenant` トレイトで行う。認証中ユーザーの `tenant_id` でグローバルスコープを掛け、作成時は `tenant_id` を自動で埋める。未認証のコンテキスト（artisan / seeder）では絞り込まない。存在チェック・一意制約のバリデーションもテナント内で判定する。

## 11. 機能ごとの実装方針

### 11.1 バーコードスキャンの応答契約

`POST /api/items/scan` は `{barcode}` を受け取り、次のいずれかを返す。

```jsonc
// 既存バーコード・在庫>0 (200) → サーバ側で +1 済
{ "action": "incremented", "item": { "id": 5, "name": "...", "barcode": "...", "stock": 2, "category": {...} } }

// 既存バーコード・在庫0 (200) → 未加算。フロントが金額モーダルを出し、確定後に
//   PUT /api/items/{id}/increment (amount / expires_at 任意) を呼ぶ
{ "action": "needs_amount", "item": { "id": 5, "name": "...", "stock": 0, "category": {...} } }

// 未登録バーコード (404)
{ "action": "not_found", "barcode": "4901234567890" }
```

Web / モバイルのスキャン画面はこの API を使わない。入庫か払い出しかを利用者に選ばせるため、最新の在庫一覧からバーコードが一致する品目を探し、一致すれば選択画面を出して既存の `increment` / `decrement` を呼ぶ（在庫 0 からの入庫は金額モーダルを経由）。入庫できたら、一覧に同梱されている品目の `storage_location` を「しまう場所」として出す（API は増やさない）。一致しなければ物品追加へ進む。

クライアントは HTTP ステータスではなく `action` で分岐する（404 でもエラー扱いにしない。[D2](#16-決定事項)）。バリデーション失敗は通常どおり 422。

### 11.2 補充金額と期限

- 在庫 0 の品目を +1 するときだけ、フロントが金額・期限の入力モーダルを出し、`PUT /api/items/{item}/increment` に `amount`（円・任意）と `expires_at`（任意）を送る。在庫 > 0 の +1 は即時に反映する。
- 物品追加（`POST /api/items`）でも `amount` / `expires_at` を受け付け、初期在庫の履歴に記録する。
- 一覧の `avg_amount` は金額を記録した履歴の平均、`nearest_expires_at` は履歴に記録された期限のうち最も早いもの（`withAvg` / `withMin`）。「期限 1ヶ月以内」フィルタは、これが 30 日以内（期限切れを含む）の品目を出す。

### 11.3 マスタの削除ルール

| マスタ | 削除時の動作 |
|---|---|
| カテゴリ | 品目が 1 件でも属していれば 422 で拒否する（先に品目を移動または削除する） |
| グループ | 削除でき、品目の `group_id` は `NULL` になる（品目は残る） |
| 保管場所 | 削除でき、品目の `storage_location_id` は `NULL` になる（品目は残る） |

### 11.4 Web とモバイルの共通ロジック

表示ロジック（一覧フィルタ・セクション分け・物品追加の入力変換・グラフ目盛りなど）は `app/web/src/lib/inventory.ts` と `app/mobile/src/inventory.ts` に、品目の振り分けの推定と整理の提案は `organize.ts`（同じ 2 か所）に集約し、**両ファイルは同一内容を保つ**（[D3](#16-決定事項)）。API クライアント（`api.ts`）も、トークンの保持方法（Web：`localStorage` / モバイル：`expo-secure-store`）以外は共通。仕様を変えるときは両方に反映する。

### 11.5 分析の集計

`GET /api/analytics/timeseries?period=&group=&metric=` が `{labels, series:[{name, values}]}` を返す。

| パラメータ | 値（既定） | 意味 |
|---|---|---|
| `period` | `daily`（既定）/ `monthly` | 集計の単位 |
| `group` | `total`（既定）/ `category` | 総合計かカテゴリ別か |
| `metric` | `stock`（既定）/ `amount` | 在庫数（各時点の水準）か、補充金額（各期間の `amount` の合計）か |

不正な値は既定値として扱う。

### 11.6 マイグレーションの切り替え

`app/backend/wait-for-db.sh` が DB の起動を待ってからマイグレーションを実行する。`MIGRATE_MODE=migrate`（既定）は差分のみ、`fresh` は全テーブルを作り直してシードを投入する。本番は entrypoint で `migrate --force` 固定。

### 11.7 CORS

`app/backend/config/cors.php` で API パスのみ、開発用のオリジン（`localhost:3000`・`localhost:8081`・`localhost:19006` など）だけを許可する。本番は Caddy による同一オリジン構成のため、通常 CORS は発生しない。

### 11.8 品目の振り分けの推定と整理の提案

AI も外部のサービスも使わず、登録済みの品目とマスタの名前だけから推定する（`organize.ts`。Web とモバイルで同一内容）。API は増やさず、当てはめは既存の品目の変更 API（カテゴリ・グループ）とグループの作成 API で行う。

| 手がかり | 判定 |
|---|---|
| メーカー | JAN コードの先頭が同じ品目（EAN-13 は 7 桁、EAN-8 は 6 桁）。2 で始まる店舗のコードは使わない |
| 名前の似かた | 全角半角・大文字小文字・カタカナ / ひらがなをそろえ、空白と記号を除いてから、2 文字ずつの組の重なり（Dice 係数）で測る。0.5 以上で「似ている」 |
| マスタの名前 | 品目の名前が、カテゴリ名・グループ名（2 文字以上）を含む |

**物品追加の推定**：手がかりごとの重み（メーカー 1、似かた × 2、マスタの名前 2）を候補ごとに足し、いちばん重い候補を選ぶ（2 番目と同点なら選ばない）。グループは名前の手がかりがあるときだけ選ぶ（メーカーだけでは、同じ用途の物とは限らないため）。名前かバーコードが変わるたびに選び直し、利用者が自分で選んだ欄は変えない。推定がなくなった欄は、自動で選ぶ前の値に戻す。

**整理の提案**：1 つの品目は 1 つの提案にだけ入れ、次の順に作る。

| # | 提案 | 条件 |
|---|---|---|
| 1 | グループのカテゴリをそろえる | グループの品目のカテゴリが分かれていて、多い方が決まる |
| 2 | グループに入れる | グループのない品目の名前がグループ名を含む、またはグループ名と似ていて、そのグループの品目とも強く似ている（0.6 以上）。カテゴリがグループの多い方と違えば、あわせて移す |
| 3 | 新しいグループにまとめる | グループのない品目どうしの名前が強く似ている。共通する部分（2 文字以上）をグループ名にする |
| 4 | カテゴリを移す | 1〜3 を当てはめたあとの状態で、名前の似た品目の多くとカテゴリが違う（メーカーだけでは決めない）。グループの多い方と同じカテゴリの品目は動かさない |

## 12. データモデル

すべての業務テーブルは `tenant_id`（FK → `tenants`、cascade）を持ち、テナントで分離する。

| テーブル | 主なカラム |
|---|---|
| `tenants` | `id`, `name`（unique）。`demo` / `main` をマイグレーションで作成（[D4](#16-決定事項)） |
| `users` | Laravel 標準 + `tenant_id` + `sso_only`（SSO だけでログインする） |
| `api_tokens` | `id`, `user_id`（FK → users, cascade）, `name`（nullable。Alexa 用は `alexa`）, `token`（SHA-256 ハッシュ, unique）, `last_used_at`, `login_method`（`pwd` / `sso` / `cli`）, `abilities`（JSON, nullable。null はすべての API）, `expires_at`（nullable） |
| `user_identities` | SSO の連携。`user_id`, `provider`（sso）, `subject`（認証サーバーの `sub`）, `email`（表示用）, `last_login_at`。`(provider, subject)` と `(user_id, provider)` が unique |
| `oauth_flows` | SSO の途中の状態。`mode`, `intent_hash` / `state_hash` / `result_hash`（どれもハッシュ）, `client_challenge`, `return_to`, `expires_at`。使ったら消す |
| `categories` | `id`, `tenant_id`, `name`（`tenant_id` と複合 unique） |
| `item_groups` | `id`, `tenant_id`, `name`（`tenant_id` と複合 unique） |
| `storage_locations` | `id`, `tenant_id`, `category_id`（nullable。旧仕様の名残で制約なし）, `description`（自由記述） |
| `items` | `id`, `tenant_id`, `name`, `category_id`（FK, cascade）, `group_id`（FK, nullOnDelete）, `storage_location_id`（FK, nullOnDelete）, `created_by`（FK → users, nullOnDelete）, `barcode`（nullable、`tenant_id` と複合 unique）, `stock`（int, 既定 0） |
| `item_histories` | `id`, `tenant_id`, `item_id`（FK, cascade）, `user_id`（FK → users, nullOnDelete — 更新者）, `change`（増減数）, `amount`（nullable, 円）, `expires_at`（date, nullable）, `changed_at`, `source`（nullable。Alexa からの増減は `alexa`） |

- リレーション：`Item belongsTo Category / ItemGroup / StorageLocation`、`Item hasMany ItemHistory`、`ItemHistory belongsTo User`、`Category hasMany Item`、`User hasMany ApiToken`、`User belongsTo Tenant`。
- 在庫を増減する操作（作成時の初期在庫 / `increment` / `decrement` / `scan`）の履歴には、認証中ユーザーの `user_id` を記録する。`GET /api/items/{item}/histories` は `user:id,name` を同梱する（未記録の行は `user: null`）。
- Laravel 標準の `cache` / `jobs` / `sessions` テーブルもある（`SESSION_DRIVER` / `QUEUE_CONNECTION` / `CACHE_STORE` はいずれも `database`）。

## 13. API

ルートは `app/backend/routes/api.php`（`bootstrap/app.php` の `withRouting(api: ...)` で `/api` プレフィックス）。**`POST /api/login` と SSO の公開の経路（`/api/auth/providers`・`/api/auth/sso/*`）以外はすべてトークン認証が必須**で、対象はログインユーザーのテナントのデータに限られる。Alexa 用のトークンで使えるのは、説明に「Alexa 用トークンで使える」とある経路だけ（ほかは 403。[10章](#10-認証の実装)）。

| Method | Path | 説明 | 主なステータス |
|---|---|---|---|
| POST | `/api/login` | `{email, password}` で認証。`{token, user}`（`user.tenant` を含む）を返す（公開） | 200 / 422 |
| GET | `/api/me` | 現在のユーザー（テナント名を含む） | 200 / 401 |
| POST | `/api/logout` | 現在のトークンを失効 | 204 / 401 |
| GET / POST | `/api/categories` | カテゴリの一覧 / 作成（`name` 必須、テナント内 unique） | 200・201 / 422 |
| PUT | `/api/categories/{category}` | カテゴリの名前の変更（`name` 必須、テナント内 unique。今の名前のままは可） | 200 / 404 / 422 |
| DELETE | `/api/categories/{category}` | カテゴリの削除（品目があれば拒否） | 204 / 422 |
| GET / POST | `/api/item-groups` | グループの一覧 / 作成（`name` 必須、テナント内 unique） | 200・201 / 422 |
| PUT | `/api/item-groups/{itemGroup}` | グループの名前の変更（`name` 必須、テナント内 unique。今の名前のままは可。`items_count` 付き） | 200 / 404 / 422 |
| DELETE | `/api/item-groups/{itemGroup}` | グループの削除 | 204 |
| GET / POST | `/api/storage-locations` | 保管場所の一覧 / 作成（`description` 必須） | 200・201 / 422 |
| PUT | `/api/storage-locations/{storageLocation}` | 保管場所の説明（画面では名前）の変更（`description` 必須） | 200 / 404 / 422 |
| DELETE | `/api/storage-locations/{storageLocation}` | 保管場所の削除 | 204 |
| GET | `/api/items` | 品目一覧（category・group・storageLocation 同梱、名前順、`avg_amount`・`nearest_expires_at` 付き）。Alexa 用トークンで使える（`items:read`） | 200 |
| POST | `/api/items` | 品目作成（`name` / `category_id` / `stock` 必須、`barcode` / `group_id` / `storage_location_id` / `amount` / `expires_at` 任意） | 201 / 422 |
| POST | `/api/items/scan` | バーコードで検索し +1（[11.1節](#111-バーコードスキャンの応答契約)） | 200 / 404 / 422 |
| PUT | `/api/items/{item}/increment` | 在庫 +`quantity`（任意、1〜99、既定 1）+ 履歴（`amount` / `expires_at` 任意）。Alexa 用トークンで使える（`items:increment`） | 200 / 404 / 422 |
| PUT | `/api/items/{item}/decrement` | 在庫 −`quantity`（任意、1〜99、既定 1）+ 履歴。在庫が足りなければ拒否（確認と減算を 1 つの UPDATE で行う）。Alexa 用トークンで使える（`items:decrement`） | 200 / 404 / 409 / 422 |
| PUT | `/api/items/{item}/name` | 名前の変更 | 200 / 404 / 422 |
| PUT | `/api/items/{item}/barcode` | バーコードの設定 / 解除（nullable、テナント内 unique） | 200 / 404 / 422 |
| PUT | `/api/items/{item}/category` | カテゴリの変更 | 200 / 404 / 422 |
| PUT | `/api/items/{item}/group` | グループの変更（nullable） | 200 / 404 / 422 |
| PUT | `/api/items/{item}/storage-location` | 保管場所の変更（nullable） | 200 / 404 / 422 |
| DELETE | `/api/items/{item}` | 品目の削除（履歴も削除） | 204 / 404 |
| GET | `/api/items/{item}/histories` | 履歴（新しい順、`user:id,name` 同梱、`source` 付き） | 200 / 404 |
| GET | `/api/analytics/timeseries` | 時系列の集計（[11.5節](#115-分析の集計)） | 200 |
| GET | `/up` | Laravel 標準のヘルスチェック（認証不要） | 200 |
| GET | `/api/auth/providers` | SSO が使えるか（`{sso, sso_name}`。公開） | 200 |
| GET | `/api/auth/sso/start` | SSO の開始（`mode`・`client`・`code_challenge`・モバイルは `redirect_uri`・連携は `intent`）。認証サーバーへ 303（公開） | 303 / 400 / 404 |
| GET | `/api/auth/sso/callback` | 認証サーバーからの戻り。`?code=` か `?error=`（not_linked / mfa_required / cancelled / expired / failed）でクライアントへ 303（公開） | 303 / 400 |
| POST | `/api/auth/sso/exchange` | 結果コードと `code_verifier` の交換。ログインならトークン、連携なら（Bearer の本人を確かめて）登録 | 200 / 400 / 401 / 403 / 409 |
| GET | `/api/me/identities` | 自分の連携と「SSO だけ」の状態 | 200 |
| POST | `/api/me/identities/sso/intent` | 連携の開始に使う使い捨ての intent | 200 / 400 |
| DELETE | `/api/me/identities/sso` | 連携の解除（「SSO だけ」も外す） | 200 |
| PUT | `/api/me/sso-only` | 「SSO だけでログインする」の切り替え | 200 / 400 |

## 14. 非機能要件

| 項目 | 内容 |
|---|---|
| 構成 | 開発（`docker-compose.yml`）と本番（`docker-compose.prod.yml`）の 2 系統 |
| 可用性 | 単一ホスト上の Docker Compose。冗長化はしない（将来はマネージド DB への切り替えを想定。[docs/runbooks/operation.md §8.8](docs/runbooks/operation.md)） |
| データの永続化 | 開発は `platform/mysql/` の bind mount、本番は名前付きボリューム（`db_data` / `laravel_storage` / `caddy_data` / `caddy_config`） |
| 起動順 | `db` の healthcheck（`mysqladmin ping`）を待って `app` / `phpmyadmin` を起動 |
| テスト | API は PHPUnit の Feature テスト（テナントの分離・SSO・Alexa 用トークン）。Alexa スキルは `node --test`。CI は未導入（[Q3](#17-未決事項)）。モバイルは `npx tsc --noEmit` で型チェック |
| モバイルのカメラ | `expo-camera` の `CameraView`。iOS の `NSCameraUsageDescription` は `app.json` のプラグイン設定で注入。シミュレータでは読み取れないため実機で確認する |

### 14.1 セキュリティ

- `platform/docker-compose.yml` と `platform/.env.example` の DB パスワードは**開発専用の既定値**。本番では必ず差し替える。
- API は `/api/login` 以外すべてトークン認証が必須で、データはテナント単位で分離する。ただし認可ロール・画面からのユーザー管理・ログインで発行するトークンの有効期限は未実装（[Q1](#17-未決事項)・[Q2](#17-未決事項)）。
- Alexa 用のトークンは、サーバーや Lambda の環境変数に長く置くため、品目の参照と増減だけに絞り、期限を付ける（[D13](#16-決定事項)）。
- デモアカウントのパスワードは公開前提の値。実運用のユーザーには使わない。
- 本番は Caddy で TLS を終端し、アプリ層は compose の内部ネットワークに閉じる。phpMyAdmin はサブドメイン + Basic 認証でのみ公開する。
- Alexa 方式 B は `ask-sdk-express-adapter` がリクエストの署名とタイムスタンプを検証する。スキル ID は方式 A・B とも `ALEXA_SKILL_ID` で確かめ（`withSkillId`）、未設定ならすべての要求を断る（[D11](#16-決定事項)）。方式 A は、あわせて Lambda のトリガーでもスキル ID を絞る。方式 B のコンテナは、lockfile どおりに依存を入れたイメージを、root ではないユーザーで動かす。
- テナントの分離は、モデルのグローバルスコープ（`BelongsToTenant`）がログイン中のユーザーの `tenant_id` で絞る形で行う。そのため認証（`AuthenticateToken`）は、ルートのモデルの解決（`SubstituteBindings`）より先に動かす（[D10](#16-決定事項)）。

## 15. 本番デプロイ構成

`platform/docker-compose.prod.yml` で、Caddy を唯一のインターネット公開窓口にし、アプリ層はすべて compose の内部ネットワークに置く。

```
                       ┌────────────────────────────────────────────┐
                       │  internet                                  │
                       └────────┬───────────────────────────────────┘
                                │  80 / 443 (HTTP/3 含む)
                       ┌────────▼───────────────────────────────────┐
                       │  proxy  (caddy_proxy_prod)                 │
                       │   - Caddyfile (env で SITE_HOSTNAME 切替)  │
                       │   - Let's Encrypt 自動 TLS (caddy_data)    │
                       │   - /api/* + /up + favicon/robots → app    │
                       │   - それ以外 → web                          │
                       │   - 別ホスト名 (PMA_HOSTNAME) は phpmyadmin │
                       └────┬──────────────┬─────────────┬──────────┘
                            │ FastCGI:9000 │ HTTP:3000   │ HTTP:80
                       ┌────▼────────┐ ┌──▼────────┐ ┌──▼──────────┐
                       │ app         │ │ web       │ │ phpmyadmin  │
                       │ PHP-FPM     │ │ next start│ │ (内部のみ)  │
                       └────┬────────┘ └───────────┘ └────┬────────┘
                            │ pdo_mysql                     │
                       ┌────▼───────────────────────────────▼────┐
                       │  db  (mysql:8.4, db_data volume)         │
                       │   - ホストポート非公開、内部ネットワークのみ │
                       └──────────────────────────────────────────┘
```

| サービス | 公開 | イメージ | 役割 |
|---|---|---|---|
| `proxy`（Caddy） | **80 / 443** | `platform/proxy/Dockerfile` | TLS 終端・ルーティング・サブドメイン分岐・Basic 認証 |
| `app`（PHP-FPM） | 内部 9000 | `platform/docker/Dockerfile.prod` | API。entrypoint で `migrate --force` / `config:cache` |
| `web`（Next.js） | 内部 3000 | `app/web/Dockerfile.prod`（multi-stage、非 root） | `next build` 済みを `next start` |
| `db`（MySQL） | 内部 3306 | `mysql:8.4` | マネージド DB に置き換える場合は削除し `DB_HOST` を外部に向ける |
| `phpmyadmin` | 内部 80 | `phpmyadmin:latest` | Caddy のサブドメイン + Basic 認証経由でのみアクセス可 |

| 項目 | dev | prod |
|---|---|---|
| compose ファイル | `docker-compose.yml` | `docker-compose.prod.yml` |
| API の実行 | FrankenPHP（`php-server`） | PHP-FPM |
| ソースの反映 | bind mount で即時 | イメージに焼き込み（要 rebuild） |
| 公開ポート | 8000 / 3000 / 8080 / 3306 | 80 / 443 のみ |
| マイグレーション | `MIGRATE_MODE=migrate` / `fresh` | `migrate --force` 固定 |
| API の URL（Web） | `http://localhost:8000` | 空（同一オリジン） |

- `SITE_HOSTNAME=:80` で HTTP のみ（ドメイン未取得・内部テスト用）、ドメインを指定すると Caddy が自動で TLS と 80→443 リダイレクトを行う。
- 手順（初回デプロイ・更新・外部 Nginx 配下に置く場合など）は [docs/runbooks/operation.md §8](docs/runbooks/operation.md) を参照。

---

# 付録

## 16. 決定事項

| # | 決定内容 |
|---|---|
| D1 | 認証は Sanctum を使わず、`api_tokens` テーブルと `AuthenticateToken` ミドルウェアによる Bearer トークンの軽量実装とする。トークンは SHA-256 ハッシュで保存する（[第10章](#10-認証の実装)） |
| D2 | バーコードスキャンの結果は HTTP ステータスではなく `action`（`incremented` / `needs_amount` / `not_found`）で分岐する（[11.1節](#111-バーコードスキャンの応答契約)） |
| D3 | Web とモバイルの表示ロジックは `inventory.ts` に集約し、両ファイルを同一内容に保つ（[11.4節](#114-web-とモバイルの共通ロジック)） |
| D4 | テナント（`demo` / `main`）は構造上必須のマスタデータなので、シーダーではなくマイグレーションで作る。デモアカウントは `demo`、それ以外は `main` に属する |
| D5 | モバイルは Docker に含めず、開発時はホストの Expo CLI、配布は EAS Build とする |
| D6 | Alexa スキルのバックエンドは、Lambda（方式 A）と自サーバーの Express（方式 B）から選べるようにし、ハンドラーのロジックは共通にする。ハンドラーは `app/alexa/skill/lib/` に 1 つだけ置き、入口（`index.js` / `server.js`）だけを分ける |
| D7 | 呼称は「ストクル」とし、画面のアプリ名と Alexa の呼び出し名に使う。リポジトリ名・パッケージ名・Docker サービス名などの識別子は変更しない |
| D8 | 補充金額と期限は、在庫 0 からの補充と物品追加のときだけ尋ねる。在庫 > 0 の +1 は即時に反映する（[11.2節](#112-補充金額と期限)） |
| D9 | 保管場所はカテゴリではなく品目に紐づける（`items.storage_location_id`）。`storage_locations.category_id` は互換のため nullable で残す |
| D10 | `AuthenticateToken` は Laravel の印のインターフェース `AuthenticatesRequests` を実装し、ミドルウェアの優先度の一覧でルートのモデルの解決（`SubstituteBindings`）より先に動かす。テナントのグローバルスコープは、ログイン中のユーザーがいることを前提にしているため。`tests/Feature/TenantIsolationTest.php` で守る |
| D11 | Alexa スキルは、環境変数 `ALEXA_SKILL_ID` のスキルからの要求だけを受け付ける（`withSkillId`。方式 A・B とも）。署名の検証は「Amazon から来た」ことしか示さないため。未設定なら、方式 B は起動時に警告を出してすべての要求を 503 で断り、方式 A はすべての要求をエラーにする |
| D12 | 開発・デモの API は、FrankenPHP の `php-server`（ワーカーではない通常のモード）で配信する。`php artisan serve` は開発用の 1 プロセスのサーバーで、遅いリクエストがあると、ほかのリクエストが待たされるため。ポートは今までどおり 8000。本番用の構成（`Dockerfile.prod`）は PHP-FPM のまま |
| D13 | Alexa は、ログインで発行するトークンではなく、Alexa 用のトークン（`php artisan inventory:alexa-token`）を使う。できる操作をトークンの `abilities` に持たせ（品目の参照・払い出し・取り消しのための増加）、ルートに `ability:` の指定がない API には既定で通さない。期限を付け（既定 365 日）、発行のたびに前のものを無効にする。履歴には `source = alexa` を残し、画面で「（Alexa）」と示す |
| D14 | Alexa での払い出しは、間違った品目や個数で減らさないことを優先する。完全一致でない品名と 10 個以上の払い出しは「はい / いいえ」で確かめ、候補が複数あれば聞き直す。取り消しは、開いているあいだの直前の 1 回だけを、在庫を戻す履歴を足して行う（履歴は消さない） |
| D15 | DB は MySQL 8.4（LTS）を使う。8.0 はサポートが終わったため。8.0 で作ったデータのボリュームは、8.4 で起動するとそのまま移行される（8.0 へは戻せないので、先にバックアップを取る）。8.0 のときに作ったユーザーは `mysql_native_password` なので、`--mysql-native-password=ON` でこのプラグインを有効にしておく。8.4 で新しく作るユーザーは `caching_sha2_password` になり、PHP（mysqlnd）と phpMyAdmin はどちらでも接続できる |
| D16 | モバイルのアイコンは、Web と同じ Lucide（`lucide-react-native`）を使う。絵文字は端末ごとに見た目が違い、Web とそろわないため |
| D17 | 在庫一覧の並べ方は、使う場面で名付ける。カテゴリごとは「補充モード」（何を足すかを決める）、保管場所ごとは「棚卸しモード」（棚を回って数を確かめる）。「補充」はストクルのたとえ（在庫の循環）の言葉で、分析の「カテゴリ別」集計は並べ方ではないので変えない |
| D18 | 在庫一覧のセクションの中は、補充モードならグループ順、棚卸しモードならカテゴリ → グループ順に並べ、同じグループの中は品目名順にする。同じ棚・同じカテゴリの中で、まとめて数える品目（グループ）が隣り合うようにするため。グループのない品目はグループのあとに置く。並べ替えは Web とモバイルの共通の `inventory.ts` で行い、API は名前順のまま返す |
| D19 | スキャンから入庫したら、品目の保管場所を「しまう場所」として案内する。買ってきた物を手に持ったまま、どこへ置くかが分かるようにするため。保管場所が未設定なら、その場で設定に進める。一覧の＋ボタンからの入庫では出さない（一覧は棚の前で使う想定なので、案内は要らない）。払い出しでも出さない |
| D20 | 保管場所は 1 つの自由記述のまま、空白で区切った段を画面で分けて表示する（品目の行・棚卸しモードの見出し・マスタ管理・入庫のあとの案内）。部屋 → 棚 → 段のように大きい方から書く想定で、段を「›」でつなぐ。選択肢や確認の文など、文字だけで出すところは「›」でつないだ 1 行にする。保存する値と API は変えず、区切りは Web とモバイルの共通の `inventory.ts`（`locationSegments`・`formatLocation`）で行う |
| D21 | 品目の振り分け（物品追加の自動選択と整理の提案）は、AI を使わず、メーカー（JAN コードの先頭）・名前の似かた・マスタの名前から推定する（[11.8節](#118-品目の振り分けの推定と整理の提案)）。品目の名前を外部のサービスに送らず、費用もかからないため。整理の提案は自動では当てはめず、利用者が提案ごとに選ぶ。AI での推定は、この方法で足りないときに検討する |
| D22 | Alexa で品名を聞き直すときは、`Dialog.ElicitSlot` を使わず、セッションを開いたまま聞く。対話モデルにダイアログモデルがないと、Alexa がこの指示を受け付けずにセッションを閉じるため。先に言われた個数はセッションの属性に残す |

## 17. 未決事項

| # | 論点 | 選択肢の例 |
|---|---|---|
| Q1 | 認可ロールと画面からのユーザー管理 | 管理者 / 一般のロールを設け、管理者だけがマスタ削除・ユーザー追加をできるようにする／現状どおり全員同権限 |
| Q2 | ログインで発行するトークンの有効期限・ローテーション（Alexa 用は [D13](#16-決定事項) で期限つき） | 有効期限と再発行を設ける／現状どおり無期限 |
| Q3 | 自動テストと CI | PHPUnit の Feature テストと GitHub Actions を導入する／手動確認のみ（現状） |
| Q4 | エラーレスポンスの形式の統一 | `{message}` に統一する（在庫不足の 409 は現在 `{error}`）／現状のまま |
| Q5 | マイグレーション番号の整理 | fresh を許容できる時点でファイル名を連番に揃える（旧 `000002` / `000003` の削除で飛び番がある）／そのまま |

---

## ドキュメント

| ファイル | 内容 |
|---|---|
| [docs/README.md](docs/README.md) | docs フォルダの案内 |
| [docs/runbooks/operation.md](docs/runbooks/operation.md) | 起動・運用手順、本番デプロイ、トラブルシュート |
| [docs/runbooks/alexa-setup.md](docs/runbooks/alexa-setup.md) | Alexa スキルのセットアップ手順（Alexa 用トークンの発行、Lambda / 自サーバー） |

## License

[MIT](LICENSE)
