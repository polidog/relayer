# Relayer

[English](README.md) · [日本語](README.ja.md)

[polidog/rosanna](https://github.com/polidog/rosanna) と
[polidog/rosanna-defer](https://github.com/polidog/rosanna-defer) の上に構築された、バッ
テリー同梱型のオピニオネイテッドなフレームワークです。以下を一式で提供します:

- Next.js App Router 風のファイルベースルーター (`src/Pages/page.psx`,
  `layout.psx`, 動的セグメント, エラーページ)
- ファイルベースの JSON API ルート (`src/Pages/.../route.php`) —
  HTTP メソッド別のハンドラマップ、各ハンドラは `Response` を返す
  (`Response::json()` / `text()` / `noContent()` / `redirect()`)。
  `OPTIONS` / `HEAD` は Next.js Route Handlers と同じく自動合成
- Go 製のネイティブルートハンドラ (`src/Pages/.../route.go` に
  `func GET(w, r)` などを書く) — `relayer native:build` でコンパイルし、
  Go 標準ライブラリの CGI としてリクエストごとに起動。Next.js の
  "native language support" プロトタイプの Route Handlers 相当で、
  CPU 負荷の高いエンドポイント向け — その Proxy 相当として
  `src/Pages/middleware.go` の `func Proxy(w, r)` をルートミドルウェアに
  でき、`Relayer-Next` ヘッダで続行を指示
- ページ／レイアウト単位の外部スクリプト (`$ctx->js()` /
  `PageComponent::addJs()` / `LayoutComponent::addJs()`) — バンドルの後、
  宣言順に `<body>` 末尾へ出力
- React アイランド (`Island::mount()`) — リッチ UI 用の脱出ハッチ。
  サーバ描画シェル＋クライアント React、props は PHP から、バンドルは自前
- 任意のルートミドルウェア (`src/Pages/middleware.php`) が全ディスパッチを
  ラップ。同梱ミドルウェアとして `Cors`・`OriginGuard`（CDN を迂回した
  リクエストの拒否）・`TrustedProxy`（プロキシ配下の実クライアント IP）を提供。
  後者 2 つは `.env`（`ORIGIN_SECRET`・`TRUSTED_PROXIES`）からすべての前に走る
  ルーター guard として自動配線
- CSRF 保護付きサーバアクション（`$ctx->action()` /
  `PageComponent::action()`、フォーム送信をページ内ハンドラへディスパッチ）
- [Symfony DependencyInjection](https://symfony.com/doc/current/components/dependency_injection.html)
  によるサービス配線（autowire、YAML/PHP の自動ロード）
- [symfony/dotenv](https://github.com/symfony/dotenv) による `.env` 読み込み
  （`.env` / `.env.local` / `.env.{APP_ENV}` の cascade 対応）
- HTTP キャッシュ用 `#[Cache]` アトリビュート + `If-None-Match` による
  304 応答、差し替え可能な `EtagStore`（デフォルトはファイル、Redis 等にも
  簡単に切り替え可能）
- セッションベースの認証: `#[Auth]` アトリビュート / `$ctx->requireAuth()`、
  ロール検査、パスワードハッシュ、差し替え可能な `UserProvider` /
  `SessionStorage`
- Bearer **トークン**認証: サーバー側で Firebase / Cognito の ID
  トークンを検証（JWKS をキャッシュ・ローテーション追従）。
  ステートレス API でも検証→セッションでも、同じ `#[Auth]` ガード
- [Zod](https://zod.dev/) 風のスキーマバリデーション（`Validator::object()`
  など、`safeParse` / `parse`、フォーム入力の coercion とフィールド別エラー）
- dev 限定のリクエストプロファイラ（`/_profiler` ビュー、本番では no-op）

`Relayer::boot()` の 1 行だけがエントリポイント。アプリ側のコードを
最小に保てます。

## 必要環境

- PHP >= 8.5
- [polidog/rosanna](https://github.com/polidog/rosanna) ^1.0
- [polidog/rosanna-defer](https://github.com/polidog/rosanna-defer) ^1.0
- [symfony/dependency-injection](https://github.com/symfony/dependency-injection) ^7.1
- [symfony/config](https://github.com/symfony/config) ^7.1
- [symfony/yaml](https://github.com/symfony/yaml) ^7.1
- [symfony/dotenv](https://github.com/symfony/dotenv) ^7.1

## インストール

```bash
composer require polidog/relayer
```

## 新規プロジェクトの雛形生成

`relayer init` は**カレントディレクトリ**にプロジェクト構成を展開します。
framework を require した後、プロジェクトルートで実行します:

```bash
composer require polidog/relayer
vendor/bin/relayer init
composer install
php -S 127.0.0.1:8000 -t public
```

`dump-autoload` ではなく `composer install` を使うのは、`App\` の autoload と
`init` が追加した publish スクリプトの両方を効かせるためです（後者が
`public/rosanna-defer.js` を生成し、既定ドキュメントがすべてのページでこれを
参照します）。

冪等かつ非破壊です:

- 既存ファイルは決して上書きしません（skip として報告）。何度でも安全に再実行できます
- 既存の `composer.json` は**加算的に**パッチします。`App\` の PSR-4 autoload、
  rosanna-defer のアセット publish スクリプト、`extra.relayer.structure_version` の
  マーカーを追加するだけで、他は一切変更しません
- `.env.local`（`APP_ENV=dev`）を書くのは新規プロジェクトだけです。`.env` も
  マーカーもなく、`src/Pages`・`src/AppConfigurator.php`・`public/index.php`・
  `public/worker.php` のどれもないものを新規とみなします。既存のアプリの環境は
  変えず、開発モードを自分で足す方法を表示します

`structure_version` マーカーはプロジェクトがどの雛形バージョンで生成されたかを
記録します。これにより後述の `relayer upgrade` で構造を前進させられます。

`init` は **`RELAYER.md`** も生成します — エージェント/LLM 向けの簡潔で
権威ある実装規約（ファイル規約、`route.php` / `middleware.php` / `Island`
の契約、最小主義、「やらない」一覧）。加えて、エージェントツール /
Claude Code が自動で読むファイル名である **`AGENTS.md`** と
**`CLAUDE.md`**（どちらも 2 行・`RELAYER.md` を指すだけ）も生成します。
いずれも `polidog/relayer` に同梱され **フレームワークと co-version され
陳腐化しません**。すべて skip-if-exists なので、利用者自身の
`AGENTS.md` / `CLAUDE.md` を上書きしません。さらに **`.claude/`** 配下に
Claude Code 向けツールも生成します — ルーティング / `Response` / CSRF
契約をトリガー時に与える `relayer-routing` **skill** と、変更を
`RELAYER.md` に照らしてレビューする `relayer-reviewer` **subagent** の
2 つです。どちらも `RELAYER.md` を唯一の正とし、同じ理由で
co-version + skip-if-exists です。実ルートは
`vendor/bin/relayer routes` で確認できます。

### プロジェクト構造のアップグレード

`polidog/relayer` を上げると、新しいフレームワークバージョンが生成雛形に
ファイルを追加することがあります。`relayer upgrade` は既存プロジェクトを
インストール済みフレームワークの構造まで前進させます。

```bash
composer update polidog/relayer
vendor/bin/relayer upgrade
composer install
```

`extra.relayer.structure_version` マーカーを読み、マーカー値から現行
バージョンまでの差分を適用し、最後にマーカーを前進させます（`init` が
決して行わない唯一の変更）。追加ファイルは **skip-if-exists** なので、
編集済みファイルは保持され skip（`=`）として報告されます。

バージョンによっては、以前に配布したファイルの*内容*が変わることも
あります（例: `Dockerfile` に本番ターゲットが加わる）。これは別枠で
報告され、「そのファイルが未編集であること」がゲートになります:
`upgrade` が置き換えるのは、いずれかのフレームワークバージョンが書いた
バイト列と完全に一致している場合だけ（`~`）。少しでも編集していれば
一切手を触れずそのまま残し、テンプレートが更新された旨とともに keep
（`!`）として一覧します。新しいテンプレートが欲しい場合は、自分の変更を
退避してファイルを削除し `relayer init` を実行してください。つまり
このコマンドは、あなたの変更を上書きすることなく古いテンプレートだけを
更新できます。

対象は構造差分とマーカーのみで、composer の scripts や
autoload には触れません（それらは加算的で安全なので `relayer init` を
再実行してください）。冪等で、現行バージョンに達していれば「何もする
ことがない」と報告します。マーカーが無いプロジェクトは `relayer init`
で生成されていないので、まず `init` で現行構造を刻印してください。

## プロジェクト構成

```
your-app/
  .env                 # 存在すれば自動で読み込まれる
  composer.json
  config/
    services.yaml      # 存在すれば自動ロード (services.php / .yml も可)
  public/
    index.php
  src/
    Pages/             # AppRouter のファイルベースルートを置く場所
      layout.psx
      page.psx
      about/
        page.psx
    AppConfigurator.php # Polidog\Relayer\AppConfigurator を継承
```

## クイックスタート

`public/index.php`:

```php
<?php
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Polidog\Relayer\Relayer;

Relayer::boot(__DIR__ . '/..')->run();
```

これだけで完結します。`boot()` の中では以下が行われます:

1. プロジェクトルートに `.env` があれば `$_ENV` / `$_SERVER` に読み込む
2. Symfony `ContainerBuilder` を生成し、`config/services.{yaml,yml,php}` が
   あれば自動ロード、その後 `AppConfigurator` で追加登録
3. コンテナをコンパイルし、PSR-11 アダプタに包んで `AppRouter` に渡す
4. `APP_ENV=dev` の場合は `autoCompilePsx` を有効化

戻り値の `AppRouter` はそのまま `run()` するだけで動きますが、必要なら
カスタマイズも可能です:

```php
$router = Relayer::boot(__DIR__ . '/..');
$router->setJsPath('/assets/app.js');
$router->addCssPath('/assets/style.css');
$router->run();
```

既定ドキュメントはすべてのページで `rosanna-defer.js` を読み込みます。defer の
プレースホルダーを描いたページでだけ読み込むには、明示的に有効にします:

```php
use Polidog\Relayer\Router\Document\HtmlDocument;

$router = Relayer::boot(__DIR__ . '/..');
$router->setDocument(HtmlDocument::create()->loadClientScriptOnlyWithDefer());
$router->run();
```

このときプレースホルダーのないページには `window.Rosanna` がありません。そのような
ページのログアウトフォームは `clearDeferCache()` を呼べないので、ユーザー固有の
`localCache` の断片がログアウト後も残り、共有端末で次のユーザーに表示されることが
あります。プレースホルダーのないページで `window.Rosanna` を使わない場合にだけ
有効にしてください。

## 環境変数

プロジェクトルートに `.env` を置きます:

```
APP_ENV=dev
DATABASE_DSN=mysql:host=127.0.0.1;dbname=app;charset=utf8mb4
DATABASE_USER=app
DATABASE_PASSWORD=secret

# i18n（すべて任意 — 多言語化を参照）
APP_LOCALE=en
APP_LOCALES=en,ja
LOCALE_COOKIE=locale
LOCALE_PATH_PREFIX=true
```

`DATABASE_*` は任意です。DB 層は `DATABASE_DSN` が設定されているときだけ
配線されます（[データベース](#データベース)を参照）。`APP_LOCALE` /
`APP_LOCALES` / `LOCALE_COOKIE` / `LOCALE_PATH_PREFIX` も任意で、何も
設定しなければ単一ロケール（英語）のままコスト無しで動作します
（[多言語化](#多言語化-i18n)を参照）。

[`symfony/dotenv`](https://symfony.com/doc/current/configuration.html#configuring-environment-variables-in-env-files)
で読まれ、Symfony 標準の cascade に従います:

1. `.env`                  — コミット用デフォルト
2. `.env.local`            — ローカル上書き（gitignore）
3. `.env.{APP_ENV}`        — 環境別デフォルト（コミット）
4. `.env.{APP_ENV}.local`  — 環境別ローカル上書き（gitignore）

存在しないファイルは黙ってスキップされます。`$_ENV` / `$_SERVER` / `getenv()`
に既に値があれば（実環境の変数）、`.local` を含むこれらすべてのファイルより
優先されます。ファイルの間では、`.local` 系がコミットされたカウンタパートを
上書きします。

`APP_ENV=dev`（または `development`）で PSX ファイルの auto-compile が
有効になります。それ以外の値は本番扱いで、実環境にもこれらのファイルにも
`APP_ENV` が無い場合も本番扱いです。新規プロジェクトでは `relayer init` が gitignore 対象の
`.env.local` に `APP_ENV=dev` を書くので、指定し忘れたデプロイは本番として動きます。
clone した直後は `echo APP_ENV=dev >> .env.local` を実行してください。本番では
デプロイ時に `vendor/bin/rosanna-defer compile src/Pages` で事前コンパイルします。

## ルーティングとページ

ルーターは `src/Pages/` を走査し、ファイル配置を URL にマッピングします（Next.js
App Router の規約に倣っています）。

| ファイル              | 役割                                                                |
| --------------------- | ------------------------------------------------------------------- |
| `page.psx`            | ルートのレンダリング本体。ディレクトリにつき 1 つ。                 |
| `layout.psx`          | 配下のページを包む。ルートから葉まで階層的にスタックされる。        |
| `error.psx`           | 404 / 405 / `$ctx->abort()` / 認証の `401`・`403` / 未捕捉例外のエラーページ（ルート直下のみ）。 |
| `route.php`           | JSON API ルート（HTML なし）。メソッド別ハンドラマップ。1 ディレクトリ 1 つ。 |
| `[param]/`            | 動的セグメント。`$this->getParam('param')` で取得できる。           |
| `(group)/`            | ルートグループ。URL セグメントを増やさずにファイルを整理。独自の `layout.psx` を持てる。 |
| `_private/`           | そのフォルダと配下すべてをルーティング対象から外す。               |

`.psx` は JSX 風ソース。実行時はそれをコンパイルした `*.psx.php` を読みます。
dev では自動コンパイル（`APP_ENV=dev`）、本番では
`vendor/bin/rosanna-defer compile src/Pages` でデプロイ時に生成します。素の `.php`
ページもそのまま動き、その場合はコンパイル不要です。

**ルートのコンパイル（本番）。** 既定ではルーターはリクエストごとに
`src/Pages/` を走査します。デプロイ時に `vendor/bin/relayer routes:compile`
を実行すると、可読でポータブルなスナップショットを
`var/cache/routes/routes.php` に書き出し、本番はツリーを歩く代わりに
その OPcache 済みファイル 1 つを読みます。ファイルの有無だけがゲートで、
無ければライブ走査に戻る — dev は常に最新のツリーを反映し stale に
なりません。走査時の曖昧さ（page と `route.php` の衝突、ルートグループ
による URL 衝突）は初回リクエストではなくデプロイ時のコンパイルで
失敗します。

**DI コンテナのコンパイル（本番）。** 既定では `Relayer::boot()` は
Symfony DI コンテナを*毎リクエスト*ビルドして `compile()` します — 通常
これが回避可能なリクエストコストの最大要因です。`vendor/bin/relayer
container:compile` がそれを素の PHP クラス
`var/cache/container/CompiledContainer.php` にダンプし、本番は再ビルド
せずそれを `require` します。ルートのコンパイルと同じく有無だけが
ゲートで dev は対象外（無ければライブビルド、dev は常に最新設定を反映）。
不正なサービス定義は初回リクエストではなくデプロイ時のダンプで失敗
します。

**デプロイ手順。** 3 つのアーティファクトを生成し、OPcache 済み・
走査ゼロのイメージを配布します:

```bash
composer install --no-dev --classmap-authoritative
vendor/bin/relayer compile                # 3 つを順に実行、最初の失敗で停止
```

`relayer compile` は以下 3 つの個別コマンドの省略形です。個別に実行する
こともできます（例: `container:compile` だけ外す — 後述「ランタイム
secret」参照）:

```bash
vendor/bin/rosanna-defer compile src/Pages                  # .psx  -> コンパイル済み PHP（src/Components があれば追加）
vendor/bin/relayer routes:compile                     # ルートマップ -> PHP
vendor/bin/relayer container:compile                  # DI コンテナ -> PHP
```

あとは `.env.local` か実環境の変数で `APP_ENV=prod` を指定し、OPcache の
`validate_timestamps=0`（雛形の `php.ini` に本番ブロックを同梱）で起動します。
`APP_ENV=dev` の入った `.env.local` をサーバに持ち込むと `/_profiler` が公開される
ので、注意してください。各ステップは
有無ゲートなので、アーティファクトが無くてもライブ経路に縮退する
だけで壊れません。

`relayer compile` には `vendor/bin/relayer native:build`（Go 製ルート
ハンドラ、[ネイティブルートハンドラ (Go)](#ネイティブルートハンドラ-go)
参照）を意図的に **含めていません**。Go ツールチェーンが必要で、PHP だけの
イメージにそれを載せる理由がないためです。`route.go` を持つプロジェクト
では独立したステップとして実行してください。

**読み取り専用ファイルシステム。** 雛形の `Dockerfile` は `prod`
ターゲットで上の 3 ステップをすべて実行するので、イメージは実行時に
何も生成せず、書き込み不可のファイルシステムで動かせます。
`compose.yaml` にはその構成をコメントアウト済みの `app-prod`
サービスとして同梱しています: `read_only: true` に加え、まだ書き込みが
発生するパスにだけ小さな `tmpfs` を割り当てます — ETag ストア
(`var/cache/etags`)、PHP のセッションとアップロード一時ファイル
（どちらも prod イメージが `var/cache/` 配下へ移設）、そして Caddy
自身の `/data` と `/config`（FrankenPHP イメージは `XDG_DATA_HOME` /
`XDG_CONFIG_HOME` をそこに向けたうえで `VOLUME` を宣言しないため、
read-only だとこれが無いと起動すらできません）。`var/cache/`
全体にマウントしては**いけません**: コンパイル済みのルート・コンテナ・
`.psx` はイメージ内のそこにあり、空の tmpfs を被せると隠れてしまい、
アーティファクトが消すはずだったリクエストごとの走査と再ビルドに
無言で戻ります。

**ランタイム secret と `container:compile`。** `container:compile` は
デプロイ時に `AppConfigurator::configure()` を 1 回だけ走らせ、その
時点の値をダンプ済みクラスに**焼き込みます**。本番ブート時はダンプを
`require` するだけで `AppConfigurator` は再実行されません。したがって
`$_ENV['API_TOKEN']` のように env を**直読み**して `setParameter()` に
渡しているコードは、`API_TOKEN` がビルド時に未設定なら空文字でベイク
されたまま本番でも空文字を返します — Fly secrets / Cloud Run env /
サイドカー injector のように **ランタイムにしか secret が来ない**
構成では、コンテナがその secret に到達できず "なぜか空文字" の静かな
障害になります。

回避策は Symfony DI の `%env(VAR)%` プレースホルダを使うこと。
`PhpDumper` は `%env()%` を `getEnv('VAR')` 呼び出しとしてダンプする
ので、**ダンプを読み込んだ時点で**現在の env を見にいきます:

```php
// アンチパターン — ビルド時に空ならベイクされて空のまま
$container->setParameter('app.api_token', $_ENV['API_TOKEN'] ?? '');

// 推奨 — ダンプは getEnv('API_TOKEN') を発行し、ブート時に解決
$container->setParameter('app.api_token', '%env(API_TOKEN)%');
```

型変換 / フォールバックが必要なら `%env(int:DB_PORT)%`,
`%env(bool:FEATURE_FLAG)%`, `%env(default::API_TOKEN)%` などのプリ
フィックスが使えます。`config/services.yaml` で `%env(...)%` を使う
場合も同じ仕組みです（既に `Polidog\Relayer\Auth\Token\TokenVerifier`
の例で使っています）。

`routes:compile` はこの問題と無関係です（`src/Pages/` を走査するだけで
env を読まない）。`container:compile` だけが env を巻き込みます — どう
してもランタイム secret を扱えない場合は **`container:compile` を外し、
`routes:compile` のみ採用**して per-request の `compile()` コストを
受け入れる、という選択も妥当な現実解です。

### クラス型ページ

```php
<?php
// src/Pages/users/[id]/page.psx
declare(strict_types=1);

namespace App\Pages\Users;

use App\Service\UserRepository;
use Polidog\Rosanna\Runtime\Element;
use Polidog\Relayer\Router\Component\PageComponent;

final class UserDetailPage extends PageComponent
{
    public function __construct(private readonly UserRepository $users) {}

    public function render(): Element
    {
        $user = $this->users->find($this->getParam('id'));
        return <h1>{$user->name}</h1>;
    }
}
```

コンストラクタ引数は DI コンテナから自動解決されます。詳細は
[ページへのサービス注入](#ページへのサービス注入) を参照。

### 関数型ページ

クラスを書かずに closure を `return` するだけでもページを定義できます。
ファクトリ closure はクラス型ページのコンストラクタと同じ autowire が効くので、
型付き引数を宣言すれば DI コンテナから注入されます。

```php
<?php
// src/Pages/about/page.psx
return fn() => <main><h1>About</h1></main>;
```

サービスは型で解決されます。`PageContext` はリクエストごとのハンドル、
それ以外の型付き引数はすべて DI コンテナから注入されます:

```php
<?php
// src/Pages/users/page.psx
declare(strict_types=1);

use App\Service\UserRepository;
use Polidog\Relayer\Router\Component\PageContext;
use Polidog\Rosanna\Runtime\Element;

return function (PageContext $ctx, UserRepository $users): Closure {
    $ctx->metadata(['title' => 'Users']);

    return function () use ($users): Element {
        $list = $users->all();
        return <ul>{\array_map(fn($u) => <li>{$u->name}</li>, $list)}</ul>;
    };
};
```

ファクトリ closure はリクエストごとに 1 回呼ばれます。内側の render closure は
レスポンスが `304` でないときだけ走るので、重い処理は内側に寄せてください
（[関数型ページ: `$ctx->cache()`](#関数型ページ-ctxcache) 参照）。

### レイアウト

`layout.psx` は配下のすべてのページを包みます。階層的にスタックされます:

```
src/Pages/
  layout.psx          # 外殻
  dashboard/
    layout.psx        # ダッシュボード枠
    page.psx          # /dashboard
    users/
      page.psx        # /dashboard/users — 2 つのレイアウトを通る
```

### エラーページ

ルート直下に `error.psx` を置くと、ルートレイアウト内にエラーレスポンスが
レンダリングされます。未マッチルート（404）、ページへの未対応メソッド（405）、
すべての `$ctx->abort()` ステータス、`#[Auth]` / `$ctx->requireAuth()` の
`401` / `403`、CSRF トークンや署名の検証で拒否したフォームアクションの `403`、
未捕捉例外（500）が対象です。
エラーの描画中にルートレイアウト自身が認証ガードで失敗したり abort した場合は
レイアウトなしで `error.psx` を描画し、`error.psx` も同様に失敗した場合はデフォルト
表示になります。どの場合もステータスは変わりません。ステータスとメッセージが
渡されるので、1 つの `error.psx` でステータスを見て 404 / 403 / 500 を出し分け
られます（「見つかりません」のような文言を決め打ちしないでください）。無ければ
最小限のデフォルト表示になります。

ページと同じ関数型でも、`ErrorPageComponent` を継承するクラスでも書けます。

```php
// src/Pages/error.psx — 関数型
return fn (array $props): Element => <section>
    <h1>{(string) $props['status']}</h1>
    <p>{$props['message']}</p>
</section>;
```

```php
// src/Pages/error.psx — クラス型
final class ErrorPage extends ErrorPageComponent
{
    public function render(): Element
    {
        return <h1>{(string) $this->getStatusCode()}: {$this->getMessage()}</h1>;
    }
}
```

関数の引数は型で埋まります。`array` には props
`['status' => int, 'message' => string]`、`int` にはステータス、`string` には
メッセージ、`Request` にはリクエスト、それ以外のクラスにはコンテナのサービスが
入ります。戻り値は `Element` か、ページのファクトリと同じく描画用のクロージャです。

どちらでもない `error.psx`（クロージャを返さず `Renderable` のクラスも宣言しない、
あるいはクロージャの引数を埋められない）は設定の誤りとして扱います。dev では
例外にするので、デバッグページに何が悪いかが出ます。それ以外では `warning` で
ログに残し（プロファイラにも記録します）、同じステータスのデフォルト表示で応答します。

### 未捕捉例外

ページ、レイアウト、遅延コンポーネント、`route.php` / `route.go` のディスパッチ、
`middleware.php` から投げられ、どこにも処理されなかった例外は `500` になります。制御用の例外
（`abort()`、`notFound()`、`redirect()`、`requireAuth()`）には影響しません。

| | `APP_ENV=dev` | それ以外 |
| - | ---- | ---- |
| ページ | スタックトレース付きの組み込みページ（`error.psx` は使いません） | 汎用メッセージの `error.psx`、無ければデフォルト表示 |
| `route.php` / `route.go` | `{"error": "...", "exception": {class, message, file, line, trace}}` | `{"error": "Internal Server Error"}` |

- dev 以外では、例外のメッセージやトレースはクライアントに届きません。
  `route.php` のハンドラが `Response` 以外を返した場合も同じ応答になります。
- 例外は PSR-3 ロガーに `error` で記録されます（ロガーが無いか失敗した場合は
  PHP の `error_log`）。dev ではプロファイラのタイムラインにも載ります。
- レスポンスは完成するまでバッファされるので、失敗前の出力は破棄され、失敗し
  たレスポンスの `Cache-Control` や `ETag` などのヘッダも取り除かれます。500
  は `Cache-Control: no-store` で返します。失敗したコードが開いたままのバッフ
  ァも閉じ、`run()` は正常に戻るので、worker はそのまま処理を続けます。設定済
  みの CORS ヘッダと Cookie は残ります。
- コードがすでにレスポンスを送り出していた場合（バッファを閉じて `flush()` し
  た場合）はステータスを変えられません。クライアントには途中で切れたレスポン
  スが届き、失敗はログにだけ残ります（dev ではトレースを追記します）。
- `error.psx` や、それを包むルートレイアウトも例外を投げた場合は、両方の例外
  をログに残してデフォルト表示で応答します。再試行はしないので、失敗する
  `error.psx` が再帰することはありません。
- `middleware.php` はディスパッチを包んでいるので、`$next()` の例外を自分で捕
  捉できます。その場合フレームワークは例外を記録しません。未捕捉例外のあとは
  `$next()` より後ろのコードが実行されないので、エラー応答にも必要なヘッダは
  （`Cors` のように）`$next()` の前に設定してください。

### 制御フロー: `redirect()` / `notFound()` / `abort()`

ページファクトリやアクションハンドラは、HTTP の結果を **意図** で表明します。
`http_response_code()` / `header()` を直接触る必要はありません。いずれも例外
を投げてその場でアンワインドし（呼び出し以降のコードは実行されません）、
ルータが適切なレスポンスに変換します:

| 呼び出し | 結果 |
| -------- | ---- |
| `$ctx->redirect($to, $status = 303)` | `Location` レスポンス。既定は 303 See Other（POST 後の Post/Redirect/Get に正しい）。 |
| `$ctx->notFound()` | `404` → `error.psx` / フォールバック。`abort(404)` の別名。 |
| `$ctx->abort($status)` | 任意の `4xx`/`5xx` → そのステータスで `error.psx` / フォールバック。エラー以外のコードは `InvalidArgumentException`。 |

```php
return function (PageContext $ctx) use ($posts): Closure {
    $post = $posts->find($ctx->params['id']) ?? $ctx->notFound();
    if ($post->isDraft && null === $ctx->user()) {
        $ctx->abort(403);
    }

    return fn (): Element => <article>{$post->title}</article>;
};
```

`route.php` ハンドラからはこれらも JSON のまま返ります。`notFound()` /
`abort()` はそのステータスの JSON エラーになり（HTML エラーページにはなりま
せん）、`redirect()` は従来どおり content-type 非依存の `Location` レスポンス
を返します。`http_response_code()` はフレームワーク内部のままで、ステータス
を手で設定する唯一の場所は `PageContext` を持たない `middleware.php`（ルート
ディスパッチより前に走る）です。

### API ルート

`route.php` は、ページをレンダリングする代わりに JSON を返すエンドポイント
です。HTTP メソッドをキーにしたマップを返し、各ハンドラは関数型ページの
ファクトリと全く同じ方式でオートワイヤされ（`PageContext` / `Request` /
`Identity` / コンテナのサービスを型で注入）、`Response` を返します。
レイアウトや HTML パイプラインは一切通りません。これは Next.js の Route
Handlers（メソッド別ハンドラ＋`Response` オブジェクト）を PHP に合わせた
ものです。`route.php` は毎リクエスト `require` され宣言フリー契約のため
トップレベルの `function GET()` は採れず、マップ形式を維持します。一方
オートワイヤはページの引数解決と一貫するため踏襲します。

```php
<?php
// src/Pages/api/users/route.php
declare(strict_types=1);

use App\Service\UserRepository;
use Polidog\Relayer\Http\Request;
use Polidog\Relayer\Http\Response;

return [
    'GET'  => fn (UserRepository $users): Response => Response::json(['users' => $users->all()]),
    'POST' => function (Request $req, UserRepository $users): Response {
        $users->create($req->allPost());
        return Response::json(['ok' => true], 201);
    },
];
```

- ページと同じ `src/Pages/` 配下に置き、動的セグメント `[param]` も同じ規約
  （`$ctx->params['id']` で取得）。params はパーセントデコードを 1 回行った
  値です（`a%20b` → `a b`、`a%2Fb` → `a/b` で 1 セグメントのまま）。信頼できない
  文字列として扱ってください。1 ディレクトリはページ **か** ルートの
  どちらか一方（両方あるとスキャナがエラーにします）。
- ハンドラは **必ず `Response` を返します**。`Response::json($data,
  $status, $headers)`（JSON 化＋`Content-Type: application/json`、スラッシュ
  ／ユニコードは非エスケープ）、`Response::text()`、`Response::noContent()`
  （既定は本文なしの `204`。`Content-Type` は付けない）、`Response::redirect($location, $status)`、
  生ボディ用の `Response::make()` で生成します。ステータスとヘッダは常に
  明示 — 生データを返す経路はなく、それ以外を返すと即サーバエラーです。
- Cookie は `->withCookie($name, $value, $options)` で設定し、
  `->withoutCookie($name, ['path' => …])` で削除します。`setcookie()` で
  **追記** して出すので、PHP が先に積んだセッション Cookie（例:
  `Authenticator::login()` のセッション ID 再生成）も消えません:

  ```php
  return Response::redirect('/admin')
      ->withCookie('staff', '1', ['expires' => new DateTimeImmutable('+1 year')]);
  ```

  既定は `path` `/`、`httponly` true、`samesite` `Lax`、`secure` false、
  `expires` 0（ブラウザセッション Cookie）で、`$options` でどれも（`domain`
  も。スキームやポートを含まないホスト名）上書きできます。名前が
  `__Secure-` / `__Host-` で始まる Cookie は `secure` の既定が true です。
  ブラウザが受け付けない名前／パス／ドメイン、`secure` 無しの
  `SameSite=None`、プレフィックスの規則違反（`secure` 無しの
  `__Secure-` / `__Host-`、`domain` 付きや `path` が `/` 以外の `__Host-`）
  は、レスポンスを組み立てた時点で `InvalidArgumentException` になります。Cookie に
  `withHeader('Set-Cookie', …)` は使わないでください — 1 つしか持てず、
  この検証も通りません（ただし他の `Set-Cookie` を置き換えることはもう
  ありません）。
- `OPTIONS` / `HEAD` は Next.js に合わせて自動合成します。未定義の
  `OPTIONS` は `204` ＋ `Allow`、未定義の `HEAD` は `GET` ハンドラを実行し
  本文を落とします。どちらも明示的に定義すればそちらが優先。ハンドラの無い
  （かつ合成対象でもない）メソッドは `405` ＋ `Allow`（JSON 本文）。
- `route.php` はマップを `return` するだけにしてください（クラス／関数定義
  を置かない）。リクエストごとに再評価されます。
- 認証はページと同じ `$ctx->requireAuth()` / `Identity` の仕組みですが、
  失敗時はページの HTML ログイン `302` ではなく JSON の `401`（未認証）
  または `403`（ロール不足）になります。`$ctx->notFound()` /
  `$ctx->abort()` も同様にそのステータスの JSON エラーになり（HTML エラー
  ページにはなりません）、`$ctx->redirect()` は従来どおり content-type
  非依存の `Location` を返します（エラーゲートではなくハンドラの意図的な
  動作のため）。
- 未捕捉例外と、ハンドラが `Response` 以外を返した場合は JSON の `500` に
  なります。[未捕捉例外](#未捕捉例外) を参照してください。

### ネイティブルートハンドラ (Go)

`route.go` は Go で書く API ルートです。URL のマッピングは `route.php` と
同じで、ハンドラだけがネイティブバイナリにコンパイルされます。Next.js の
"native language support" プロトタイプ（Go で書く Route Handlers。アプリの
横で CPU 負荷の高い処理を担う）に合わせたもので、標準ライブラリの
`http.HandlerFunc` シグネチャで `func GET` / `POST` / `PUT` / `PATCH` /
`DELETE` / `HEAD` / `OPTIONS` を宣言するだけです — `main()` もフレームワーク
の import も書きません。

```go
// src/Pages/api/hello/route.go
package main

import (
    "encoding/json"
    "net/http"
)

func GET(w http.ResponseWriter, r *http.Request) {
    w.Header().Set("Content-Type", "application/json")
    json.NewEncoder(w).Encode(map[string]string{"message": "Hello from Go!"})
}
```

```bash
vendor/bin/relayer native:build     # route.go を変更するたびに 1 回
curl -i http://localhost:8080/api/hello
```

**ビルド。** `vendor/bin/relayer native:build` は `src/Pages` 配下の全
`route.go`（とルート直下の `middleware.go`、[Go で書く](#go-で書くmiddlewarego)
参照）をコンパイルします。各ファイルについてエントリポイント
（Go の `net/http/cgi` で 1 リクエストを処理し、メソッドで分岐する
`main()`）を生成し、両方を標準ライブラリのみの `go.mod` と一緒に
`var/cache/native/build/<slug>/` へ置き（`route.go` の隣に自前の `go.mod` /
`go.sum` があればそちらを使うので、サードパーティのモジュールも使えます）、
`go build -o var/cache/native/bin/<slug>` を実行します。`<slug>` は URL
パターンの `/` を `__` に置き換えたもの（`/api/users/[id]` →
`api__users__[id]`）で、同じ slug になる 2 つのルート（`/a/b` と `/a__b`）
はビルドエラーです。コピーされるのは `route.go` と `go.mod` / `go.sum`
だけなので、隣の `helper.go` はコンパイルされません。ルートは 1 ファイルに
収めるか、共有コードをモジュールとして import してください。`PATH` 上の `go`（または `GO_BIN=/path/to/go`）が
必要で、そのため `relayer compile` とは別コマンドです。ハンドラを 1 つも
宣言していない、あるいは `package main` でない `route.go` はファイル名
入りのメッセージでビルドを止め、コンパイルエラーは `go build` の出力を
そのまま表示します。出力はルートごとに 1 行:

```
built  /api/hello  -> var/cache/native/bin/api__hello
```

リクエスト中に再ビルドすることは決してありません。未ビルドのルートは
`native:build` の実行を促す本文の JSON `500` を返し、dev（`APP_ENV=dev`）
ではバイナリが `route.go` より古いときも同じ応答に
`(route.go is newer than the binary)` を添えます — ビルドし忘れた編集が
バグに化けないためです。本番はデプロイが作ったものをそのまま使います。
`var/cache/native/` は雛形の `.gitignore`（`/var/`）に含まれます。

雛形の `Dockerfile` には Go がなく `native:build` も実行せず、
`.dockerignore` が `/var/` を除外しています。そのまま作った本番イメージでは
すべての `route.go` が未ビルドの `500` になります。Go を入れたビルドステージで
`native:build` を実行し、`var/cache/native/bin` を最終イメージへコピーして
ください。

**リクエストの流れ。** 常駐する Go サーバはありません。PHP が
**リクエストごとに** バイナリを CGI の子プロセスとして起動し
（`proc_open`）、リクエストを CGI メタ変数として渡し、本文を stdin に
流し、stdout から CGI 応答（`Status:` / ヘッダ / 空行 / 本文）を読み
取ります。静的な Go バイナリの起動は 1 ミリ秒前後なので、1 呼び出しの
オーバーヘッドは数ミリ秒です — その後に本当の仕事をするエンドポイント
には十分で、200 µs で返る PHP のホットなルートの置き換えではありません。
ハンドラから見えるものは:

- `r.Method`、`r.URL`（`REQUEST_URI` 由来のパス＋クエリ）、`r.Header`
  （全リクエストヘッダ、`HTTP_*` 経由）、`r.Host`、`r.RemoteAddr`、
  `r.Body` — いずれも標準の変数（`REQUEST_METHOD`、`PATH_INFO`、
  `QUERY_STRING`、`CONTENT_TYPE`、`CONTENT_LENGTH`、`REMOTE_ADDR`、
  `HTTPS` など）から `net/http/cgi` が組み立てます。クライアントの
  `Proxy:` ヘッダは転送しません（httpoxy 対策）。
- 動的セグメントは **`RELAYER_ROUTE_PARAMS`** に JSON オブジェクトで
  （`/api/users/[id]` なら `{"id":"42"}`）、パターン自体は
  **`RELAYER_ROUTE_PATTERN`**（`/api/users/[id]`）で:

  ```go
  var params map[string]string
  json.Unmarshal([]byte(os.Getenv("RELAYER_ROUTE_PARAMS")), &params)
  id := params["id"]
  ```
- その下に PHP プロセスの **実際の環境変数** があります。`.env` ファイルの
  値は **含まれません**（Symfony Dotenv が埋めるのは `$_ENV` / `$_SERVER`
  だけです）。Go で必要な設定は、シェル・コンテナ・プロセスマネージャで
  実際の環境変数として渡してください。フレームワークの変数はクライアントが
  注入しうるどんな値よりも常に優先されます。
- `multipart/form-data` の本文は、PHP が解析した内容から組み立て直して
  渡します（元の本文は PHP が消費するため）。`r.ParseMultipartForm` /
  `r.FormFile` がそのまま使えます。フィールドがファイルより先に並び、
  PHP の `upload_max_filesize` / `post_max_size` が先に適用され、PHP が
  拒否したアップロードはパートの欠落ではなく JSON `500` になります。
- `r.RemoteAddr` はクライアント IP とポート `0` です（CGI はポートを
  渡しません）。

**メソッド。** 生成されるエントリポイントは `route.php` の規則を適用
します: 未宣言の `OPTIONS` は `204` ＋ `Allow`、`GET` があって `HEAD` が
未宣言なら `GET` を実行して本文を落とし、それ以外の未宣言メソッドは
`405` ＋ `Allow`（JSON 本文）。`HEAD` / `OPTIONS` を自分で宣言すれば
常にそちらが優先。`relayer routes` は宣言済みメソッドを `native` 行に
表示します（`route.go` のテキスト走査なので、ビルド前でも出ます）。

**失敗は JSON。** 非 0 終了（Go の `panic` を含む）、CGI 応答でない
出力、タイムアウト超過はいずれも JSON `500`
（`{"error": "Native route /api/hello failed: …"}`）で、HTML エラーページ
にはなりません — `route.php` と同じく、ネイティブルートはエンドポイント
だからです。プロセスが stderr に書いた内容は、PSR-3 ロガーが設定されて
いれば `error` で記録されます（*成功した*実行の stderr は `warning` — Go
の `log` パッケージの出力先です）。タイムアウトの既定は 30 秒で、`.env`
の `NATIVE_ROUTE_TIMEOUT=10`（秒）で変更できます。`disable_functions` で
`proc_open` を無効にした PHP ではネイティブルートは動かず、dispatch 時に
その旨のエラーになります。

**効かないもの。** `route.go` にはオートワイヤも `PageContext` も
`Request` オブジェクトも `#[Auth]` / `requireAuth()` もありません —
Go 側に見えるのは CGI 変数だけです。保護はルートミドルウェア —
`src/Pages/middleware.php`、またはその Go 版
[`middleware.go`](#go-で書くmiddlewarego) — で行ってください。
ミドルウェアはページや `route.php` と全く同じようにネイティブルートも
包みます（`$next` を呼ばないミドルウェアなら Go プロセスは起動すら
しません）。`_private` フォルダは他と同様に `route.go`
も除外し、1 ディレクトリにハンドラは 1 つ: `route.go` と `route.php`
（またはページファイル）の同居は、`page.psx` と `page.php` の同居と
同じくスキャンエラーです。現時点の対応言語は Go のみですが、ルートの
種別は意図的に言語非依存にしてあり、`route.rs` をルーターに手を入れずに
足せる形になっています。

### ページ単位のスクリプト（`$ctx->js()` / `addJs()`）

ページ（やその上のレイアウト）は、すべてを 1 本のグローバルバンドルに
乗せる代わりに、自前の外部スクリプトを宣言できます。関数スタイル:

```php
return function (PageContext $ctx): Closure {
    $ctx->js('/assets/chart.js', defer: true);

    return fn (): Element => <canvas id="chart"></canvas>;
};
```

クラススタイルのページ・レイアウトは `$this->addJs(...)` で同じことが
できます:

```php
final class Dashboard extends LayoutComponent
{
    public function render(): Element
    {
        $this->addJs('/assets/dashboard.js', module: true);
        return <div>{$this->getChildren()}</div>;
    }
}
```

- 出力位置は **`<body>` 末尾、メインのクライアントスクリプトの後**、宣言順。
  レイアウトのスクリプトがページより先、外側（ルート）レイアウトが
  内側より先。
- **src 指定のみ。** フラグは `defer` / `async` / `module`
  (`type="module"`)。インライン JS は `$document->addHeadHtml()` を使う
  ── アイランドのローダ（後述）が乗っているのと同じフック。
- **重複排除なし** ── レイアウトとページが同じ src を宣言すれば 2 つの
  タグになる。調整せず宣言するだけ（`metadata()` と同じ方針）。

### React アイランド（リッチ UI 用の脱出ハッチ）

サーバ描画の defer/partial モデルでは表現しきれない、本当にリッチな
クライアント UI が必要な箇所だけ、実 React コンポーネントを *アイランド*
としてマウントします。ページの主導権はサーバが握ったまま、1 ノードだけを
PHP からの初期 props 付きで React に渡します。

```php
<?php
// src/Pages/dashboard/page.psx
declare(strict_types=1);

use Polidog\Relayer\React\Island;
use Polidog\Relayer\Router\Component\PageContext;

return fn (PageContext $ctx) => (
    <section>
        <h1>Dashboard</h1>
        {Island::mount('Chart', ['points' => $ctx->params])}
    </section>
);
```

`Island::mount()` は
`<div data-react-island="Chart" data-react-props='…'></div>` を描画します。
フレームワークの小さな React 非依存ローダをドキュメントに 1 度追加し、
続けて自前バンドルを読み込みます。

```php
$document->addHeadHtml(Island::loaderScript());
$document->addHeadHtml('<script type="module" src="/islands.js"></script>');
```

`islands.js` はあなたの所有物 — 自前のツールチェーン (vite / esbuild) で
React を同梱してビルドします。契約は 1 回の呼び出しだけ:

```js
import { createRoot } from 'react-dom/client';
import Chart from './islands/Chart';

window.relayerIslands.register('Chart', (el, props) => {
    createRoot(el).render(<Chart {...props} />);
});
```

- フレームワークが提供するのは PHP プリミティブとローダ **だけ** で、
  Node 非依存のままです。React・JSX・バンドルはあなたの担当。ローダは
  アイランド（Rosanna の defer で後から差し込まれたものも
  `MutationObserver` で）を発見し、props を解析し、登録済みのマウント関数を
  呼びます。register と DOM の順序はどちらが先でも構いません。
- props は **一方向**（PHP → 初期 props）。以降サーバから必要なものは
  JSON API ルート（`route.php`）を `fetch` してください — 別途
  アイランド↔サーバのチャネルはありません。
- 名前は素の識別子のみ。JSON 化できない props は明確なエラーになります。
- 意図的な残課題は 1 つ: **SSR はなし**（クライアント描画のみ。マウント
  ノードはハイドレートまで空なので、ローディング表示はコンポーネント内で
  描画）。`loaderScript()` は インライン `<script>` で、厳格な
  `script-src` CSP 下では `loaderScript($nonce)` を渡せば
  `<script nonce="…">` で出力されます（`window.relayerIslands.register`
  の契約は不変）。

### ミドルウェア

任意のルート直下 `src/Pages/middleware.php` が、すべての page/route
ディスパッチをラップします。`fn(Request $request, Closure $next)`
クロージャを 1 つ `return` し、`$next($request)` を呼べばマッチした
ルートへ進み、**呼ばなければ**短絡します（CORS プリフライト・レート制限・
メンテナンスモード等）:

```php
<?php
// src/Pages/middleware.php
declare(strict_types=1);

use Polidog\Relayer\Http\Request;

return function (Request $request, Closure $next): void {
    if (null === $request->header('x-api-key')) {
        \http_response_code(401);
        echo '{"error":"missing api key"}';
        return; // ルートは実行されない
    }
    $next($request);
};
```

- クロージャ 1 本。チェーンランナーは持ちません（設計）。複数走らせたい
  ときは手で合成: `fn ($r, $next) => $a($r, fn ($r) => $b($r, $next))`。
- リクエストごとに `require`（`route.php` 同様、宣言を置かない契約）。
  クロージャ以外を返すと明確なエラー。フレームワークの defer/profiler
  エンドポイントは意図的にこの外で動きます —— それらも覆う必要があるもの
  （オリジン保護）は、同じクロージャを受け取ってすべての前に走る
  `AppRouter::setGuard()` に置きます（後述）。
- `$request->path` は 1 つのルートにつき 1 つの表記になります。`/%61dmin` も
  `/admin/` も `/admin` として届きます。パーセントエンコードは残るので、
  非 ASCII のパスは `$request->decodedPath()` で比較します:
  `str_starts_with($request->decodedPath(), '/管理')`。ドットセグメント
  （`..`、`%2e%2e`、`..%2Fx`）、制御文字（`%00`、`%0A`）、不正な UTF-8、
  不正なエスケープを含むパスはどのルートにもマッチしません（404）。

**CORS** は同梱ミドルウェアとして提供 — 提供実装は 1 個で、別系統では
ありません:

```php
<?php
// src/Pages/middleware.php
use Polidog\Relayer\Http\Cors;

return Cors::middleware([
    'origins' => ['https://app.example.com'], // または ['*']
    // methods / headers / credentials / maxAge は任意
]);
```

`OPTIONS` プリフライトには自身が `204` で応答し、実リクエストには
`Access-Control-Allow-Origin` を付与します。`credentials: true` と
`origins: ['*']` の併用時はリクエスト Origin を反映します（仕様上 `*` と
credentials は併用不可のため）。

#### Go で書く（`middleware.go`）

ルートミドルウェアは PHP の代わりに Go でも書けます — Next.js の
native language プロトタイプの "Proxy in Go" に当たる部分です。
`src/Pages/middleware.go` は `package main` に `func Proxy(w
http.ResponseWriter, r *http.Request)` を 1 つ書くだけ（Next.js の
`proxy()` に揃えた名前。`main()` もフレームワークの import も不要）。
[`route.go`](#ネイティブルートハンドラ-go) と同じ `vendor/bin/relayer
native:build` で `var/cache/native/bin/middleware` にビルドされ、
`middleware.php` と同様にルートマッチの **前に** リクエストごとに
起動します。

CGI には「次のハンドラへ続行する」という概念がないので、Go 側は
レスポンスヘッダで振る舞いを指示します:

```go
// src/Pages/middleware.go
package main

import "net/http"

func Proxy(w http.ResponseWriter, r *http.Request) {
    // 短絡: Relayer-Next が無ければ、これがそのまま最終応答
    if r.Header.Get("X-Api-Key") == "" && len(r.URL.Path) >= 4 && r.URL.Path[:4] == "/api" {
        w.Header().Set("Content-Type", "application/json")
        w.WriteHeader(401)
        w.Write([]byte(`{"error":"missing api key"}`))
        return
    }

    // 続行: Relayer-Next があれば、マッチしたページ / ルートが実行される
    w.Header().Set("Relayer-Next", "1")
    w.Header().Set("Relayer-Request-Header-X-User", "42") // ルートから見えるリクエストヘッダ
    w.Header().Set("X-Proxied-By", "go")                  // 最終応答にマージされるレスポンスヘッダ
}
```

- **`Relayer-Next: 1`** がある → 続行。本文は無視します。渡す `Request`
  には 2 種類の書き換え指示が効きます: `Relayer-Rewrite-Path: /other`
  でそのパスでルーティング（1 つだけ。`route.go` では新しいパスが
  `os.Getenv("PATH_INFO")` に入り、`r.URL.Path` はクライアントが要求した
  パスのままです）、`Relayer-Request-Header-<Name>:
  value` でリクエストヘッダ `<Name>` を追加／上書き（複数可。ルート側の
  `$request->header('x-user')` で読めます。プロキシ自身の `r.Header` は
  変わりません）。それ以外のレスポンスヘッダ（`Set-Cookie` / `X-*` など）
  は **最終応答にマージ** され、ページ / ルートが自分のヘッダを書く前に
  出力されます（`NextResponse.next({ headers })` と同じ形）。`Status:`・
  `Content-Type`・`Content-Length` は無視される本文を説明するものなので
  適用されません。
- **`Relayer-Next` が無い** → 短絡。`Status:`（既定 200）/ ヘッダ / 本文
  をそのまま送り、他には何も動きません — ページも `route.php` も
  `route.go` も。
- `Relayer-*` ヘッダはどちらの場合もクライアントには届きません。
- プロキシに渡る CGI 環境は `route.go` と同じですが、ルート変数は
  渡しません（マッチ前に走るため）。代わりにリクエストヘッダ
  **`Relayer-Matched-Pattern`** に、そのパスがマッチするであろうパターン
  （`/api/users/[id]`）、404 なら空が入ります。
  `r.Header.Get("Relayer-Matched-Pattern")` で読みます。クライアントが同じ名前の
  ヘッダを送っても置き換えられ、プロキシの後ろのルートにはこのヘッダは
  渡りません。同じ値は環境変数 `RELAYER_MATCHED_PATTERN` にも入りますが、
  こちらは非推奨です。環境変数はプロセス単位なので、複数のリクエストを
  処理するハンドラはリクエストごとの値をそこから受け取れません。
  `matcher` 相当の設定はなく、`r.URL.Path` を見て自分で分岐します。
- ミドルウェアはアプリに 1 つ: `middleware.php` **と** `middleware.go`
  が両方あると、毎リクエスト両方のパスを含む `RuntimeException` に
  なります。`relayer routes` の末尾に `middleware  src/Pages/middleware.go
  (native)`（または `(php)`）の行が出るので、どちらが生きているか確認
  できます。
- 失敗はページへのリクエストでも JSON `500` です — 未ビルド
  （`native:build` の案内付き。dev では `middleware.go` がバイナリより
  新しいときも）、`panic`、CGI でない出力、`NATIVE_ROUTE_TIMEOUT` 超過の
  いずれも。ページ描画パイプラインに入る前に落ちているので、エラー
  ページは描けないためです。stderr は PSR-3 ロガーに `error` で記録
  されます。
- プロセスモデルは `route.go` と同じで、リクエストごとに Go プロセスが
  1 つ起動します。つまり **すべての** ページとルートに数ミリ秒が乗ります。
  フレームワークの `/_defer/*` と `/_profiler` は `middleware.php` と
  同じくこの外で動きます — それらも覆う必要があるチェックは
  `AppRouter::setGuard()`（後述）に置いてください。`example/` には
  `middleware.go` を **置いていません**（置くと example の全リクエストが
  Go 必須になるため）。上のスニペットがそのまま完全な例です。

#### オリジン保護と trusted proxy（CDN の裏で動かす）

Cloudflare やリバースプロキシの裏で動くアプリが毎回手書きしている 2 つ ——
**CDN を迂回したリクエストを弾く** ことと **実クライアント IP を取り戻す**
こと —— を同梱ミドルウェアで提供します。どちらも `Cors` と同じ
`fn(Request, $next)` クロージャです。

**配線はフレームワークが環境変数から行います。** `DATABASE_DSN` を置けば
Db 層が組まれるのと同じで、`Relayer::boot()` が次の変数を読み、結果をルーターの
**guard** —— deferred コンポーネントのエンドポイント（`/_defer/{name}`）・dev
プロファイラ・`middleware.php` の **すべての前に**走るフック —— として設定
します。何も設定しなければ何も入りません:

```bash
ORIGIN_SECRET=<長いランダム値>        # OriginGuard を有効化
ORIGIN_SECRET_PREVIOUS=<旧値>         # ローテーション中はこれも受け付ける
ORIGIN_GUARD_HEADER=X-Origin-Secret   # 既定値
ORIGIN_GUARD_EXCEPT=/healthz,/_health/*   # 完全一致、または `/prefix/*`
ORIGIN_GUARD_MODE=enforce             # または report

TRUSTED_PROXIES=fdaa::/16             # TrustedProxy を有効化（CIDR のカンマ区切り）
TRUSTED_PROXY_PRESET=fly              # fly | cloudflare | xff（既定）
CLOUDFLARE_IP_RANGES=173.245.48.0/20,…  # 前段の後ろに Cloudflare レイヤーを足す（chain 参照）
```

オリジン保護を `middleware.php` に置いてはいけません。そこが包むのはルート
ディスパッチだけで、defer / profiler のエンドポイントはその前に動くため、
`/_defer/{name}` を直接叩けば迂回できてしまいます。自分で合成したい場合は
`AppRouter::setGuard()` が同じ `fn(Request, $next)` クロージャを受け取り、
環境変数から組まれたものを置き換えます:

```php
<?php
// public/index.php
use Polidog\Relayer\Http\OriginGuard;
use Polidog\Relayer\Relayer;
use Psr\Log\LoggerInterface;

Relayer::boot(__DIR__ . '/..')
    ->setGuard(OriginGuard::middleware([
        'header'         => 'X-Origin-Secret',                 // 既定値
        'secretsFromEnv' => ['ORIGIN_SECRET', 'ORIGIN_SECRET_PREVIOUS'],
        'except'         => ['/healthz'],                      // 完全一致、または `/prefix/*`
        'mode'           => 'enforce',                         // または 'report'
        'logger'         => Relayer::container()->get(LoggerInterface::class), // 任意
    ]))
    ->run();
```

**`OriginGuard`** は、CDN が転送時に付与するシークレットヘッダーを検証し、
無い・一致しないリクエストに `403` を返します:

- **デフォルトは無効** —— 空でないシークレットが 1 つも無ければ素通しなので、
  ローカルの `php -S` や CI が突然 403 だらけになることはありません。
- `secretsFromEnv` にはシークレットが入っている環境変数名を書きます。
  フレームワーク自身の設定と同じ順（`$_ENV` → `$_SERVER` → `getenv()`、
  trim 済み）で読むので、`.env.local` でも `fly secrets` の実環境変数でも
  `variables_order` に関係なく効き、`fly secrets import` で末尾に改行が
  入っても全リクエストが 403 になることはありません。空のものは無視します。
  値を手元に持っているなら `secrets` に直接渡すこともできます。
- どちらも複数書けます。ローテーション中は新旧両方の変数名を書いておけば
  どちらも通ります。各候補は `hash_equals` で比較します。
- `except` は、ヘッダー無しで来るのが正しいパス（プラットフォームの
  ヘルスチェック）をチェック対象から外します。
- `mode: 'report'` は拒否せず「拒否されるはずだった」ことをログに出して
  通します —— `enforce` に切り替える前の様子見に使ってください。
- ログ（両モード共通の PSR-3 `warning` 1 本。context の `outcome` が
  `rejected` / `reported`。渡した DI ロガー、無ければ SAPI のエラーログ）
  に出るのはメソッド / パス / クライアント IP だけで、設定したシークレットも
  クライアントが送ってきた値も決して出しません。IP は `clientIp()` なので、
  `TrustedProxy` がガードの外側で動く（`boot()` の配線順）と、迂回の試みが
  実際の発信元で記録されます。
- シークレットは環境変数で渡してください（`fly secrets set`、gitignore 済みの
  `.env.local`）。コミットする設定ファイルに直書きしないこと。

**`TrustedProxy`** は転送ヘッダーからクライアント IP を解決しますが、直前の
ホップ（`REMOTE_ADDR`）が信頼するプロキシのときだけです。結果は
`$request->clientIp()` で取れます。`$request->ip()` は **変わらず**
`REMOTE_ADDR` を返し続け、`clientIp()` は何も解決されなければ `ip()` に
フォールバックするので、ページ側は無条件に呼べます。

```php
use Polidog\Relayer\Http\TrustedProxy;

// 前段が Cloudflare: CF-Connecting-IP。Cloudflare の IP レンジから来たときだけ信頼。
// レンジは同梱しません（変わるため）—— https://www.cloudflare.com/ips-v4 と
// /ips-v6 を取得して渡してください。
TrustedProxy::middleware(['preset' => 'cloudflare', 'proxies' => $cloudflareRanges]);

// Fly.io: Fly-Client-IP。Fly のプライベートネットワーク（6PN）から来たときだけ信頼。
TrustedProxy::middleware(['preset' => 'fly', 'proxies' => ['fdaa::/16']]);

// 自前のプロキシ: X-Forwarded-For を右から辿り、自分のプロキシを読み飛ばす。
TrustedProxy::middleware(['preset' => 'xff', 'proxies' => ['10.0.0.0/8']]);

// 任意の単一 IP ヘッダー（`preset` と `header` は同時指定不可）。
TrustedProxy::middleware(['header' => 'X-Real-IP', 'proxies' => ['192.0.2.1']]);
```

- `proxies` は **必須** です。要素は単一アドレスか CIDR（IPv4 / IPv6。
  `[::]` で listen するサーバーが IPv4 ピアを `::ffff:a.b.c.d` で報告する
  IPv4-mapped アドレスは IPv4 レンジにマッチします）。不正なレンジは決して
  マッチしません —— タイポが「全員を信頼」に化けることはありません。
- 信頼しないホップから来たヘッダーや、IP として不正な値は無視します。
- ホップ検証を省略できるのは明示的な `'trustAnyHop' => true` だけで、
  プロセスへの経路がそのプロキシ 1 本しかないと証明できる場合に限ります。
  直接到達できるサーバーで設定してはいけません —— 誰でも
  `Fly-Client-IP: 127.0.0.1` を送るだけで IP 許可リストを通過できます。

**多段プロキシ（`chain`）。** Cloudflare → Fly 構成では、ホップは Fly、
`Fly-Client-IP` は *Cloudflare の*接続元 IP
（[Fly のリクエストヘッダー仕様](https://fly.io/docs/networking/request-headers/)）
で、利用者は `CF-Connecting-IP` に入っています。プリセット 1 つだけでは
Cloudflare の IP が `clientIp()` に入り、利用者単位のレート制限が Cloudflare
のエッジ IP 単位に潰れてしまいます。レイヤーを外側ほど後に並べると、各レイヤー
は「ここまでに解決したアドレスがそのレイヤーのプロキシである」ときだけ適用
され、最後に検証できたアドレスがクライアントになります:

```php
TrustedProxy::middleware(['chain' => [
    ['preset' => 'fly',        'proxies' => ['fdaa::/16']],
    ['preset' => 'cloudflare', 'proxies' => $cloudflareRanges],
]]);
```

`xxx.fly.dev` へ直接来たリクエストは呼び出し元自身のアドレスに解決され
（Fly レイヤーは適用、Cloudflare レイヤーは不適用）、Cloudflare 以外から
来た偽の `CF-Connecting-IP` は無視されます。

**レシピ: Cloudflare + Fly.io。**

1. Cloudflare → Rules → Transform Rules → *Modify Request Header* で、
   ゾーンに対して `X-Origin-Secret` に長いランダム値を設定する。
2. シークレットと信頼チェーンをアプリに渡す —— PHP は書かない:

```bash
fly secrets set \
  ORIGIN_SECRET=<その値> \
  ORIGIN_GUARD_EXCEPT=/healthz \
  TRUSTED_PROXIES=fdaa::/16 \
  TRUSTED_PROXY_PRESET=fly \
  CLOUDFLARE_IP_RANGES="$(curl -s https://www.cloudflare.com/ips-v4 https://www.cloudflare.com/ips-v6 | paste -sd,)"
```

   ローテーションは新しい `ORIGIN_SECRET` に加えて `ORIGIN_SECRET_PREVIOUS=<旧値>`
   を設定し、後で後者を外す。`Relayer::boot()` は `fly → cloudflare` の
   TrustedProxy チェーンを OriginGuard の外側に置いてルーターの guard に組み込む
   ので、`/_defer/*` とプロファイラも覆われ、直叩きの拒否ログには Fly Proxy の
   アドレスではなく実際の発信元 IP が残ります。

3. 確認: `curl -I https://<app>.fly.dev/` が `403`、独自ドメイン（Cloudflare
   経由）が `200`、`/healthz` はどちらからでも `200` になること。

`Cors` は従来どおり `src/Pages/middleware.php` に置きます。`example/`
アプリは `.env.local` にこれらを設定するまでは無効のまま動きます。

### ルート確認

`vendor/bin/relayer routes` は、ルーターと同じスキャナで `src/Pages`
配下に検出される全ルート（page と `route.php` をメソッド付きで）を表示
します:

```
METHODS    PATH            TYPE    FILE
GET,POST   /               page    src/Pages/page.psx
GET        /api/hello      native  src/Pages/api/hello/route.go
GET,POST   /api/users      api     src/Pages/api/users/route.php
GET,POST   /users/[id]     page    src/Pages/users/[id]/page.psx

middleware  src/Pages/middleware.php  (php)
```

page は `GET,POST` を表示します（POST はサーバアクション
がページに到達する経路）。`HEAD` と `OPTIONS` は `route.php` と同じく表示
しません: ページは `HEAD` には本文なしの `GET` と同じ応答を、`OPTIONS` には
ページのコードを実行せず `204` ＋ `Allow: GET, HEAD, OPTIONS, POST` を返します。
それ以外のメソッドは `405` ＋ `Allow: GET, HEAD, POST` で、`error.psx` で描画
されます。どちらの判定もルートミドルウェアの後なので、CORS プリフライトは
これまでどおり `Cors::middleware()` が応答します。API ルートは宣言済み
メソッドを、ネイティブルート（`route.go`）はテキスト走査で見つけた `func GET` などを列挙します
（ビルド不要）。読み込みに失敗した `route.php` やハンドラ未宣言の
`route.go` は隠さず `?` ＋警告行で表示します。末尾の行はルートミドル
ウェアがあるときにそれを示します — `middleware.php` なら `(php)`、
`middleware.go` なら `(native)`。

## サーバアクション (フォーム / CSRF 保護付き)

フォーム送信を、ページに紐づくサーバ側ハンドラへディスパッチする仕組みです
（Next.js の Server Actions に相当）。トークンは CSRF 保護され、ハンドラは
`render()` の **前** に実行されます。クラス型・関数型の両方で使えます。

### クラス型: `PageComponent::action()`

`PageComponent::action([$this, 'handler'])` は署名付きのアクショントークンを
返します。これを `<form>` の `action` 属性に渡すと、フレームワークがその form を
現在の URL への `POST` にし、`_rosanna_action` と `_rosanna_csrf` の hidden
フィールドを自動で足します。フォーム送信時に対応するメソッドが `render()` の
前に呼ばれます:

```php
use Polidog\Relayer\Router\RedirectException;

public function render(): Element
{
    return (
        <form action={$this->action([$this, 'save'])}>
            <input name="title" />
            <button>save</button>
        </form>
    );
}

public function save(array $form): void
{
    // ... $form['title'] を処理
    throw new RedirectException('/dashboard'); // 303 Post/Redirect/Get
}
```

CSRF トークンが無効な場合は `403` が返ります。`$ctx->abort(403)` と同じ経路
（`error.psx`、無ければ組み込みの表示）で応答し、ページ自体は描画しません。
トークンを `_rosanna_action` の hidden input に自分で書かないでください。
`_rosanna_csrf` が入るのは `action` にトークンを持つ form だけなので、その形の
form は必ず `403` になります。

クラス型のページには `PageContext` が無いので、リダイレクトは
`RedirectException`（`$ctx->redirect()` が投げる例外）を投げて行います。ルータが
これを `Location` の応答に変えます（既定は 303 See Other）。

アクションにできるのはページクラス自身が宣言したメソッドだけです。継承した
フレームワークのメソッド（や `[$this, 'method']` 以外）を `action()` に渡すと
例外になり、ディスパッチャはサーバが署名したトークンが指すメソッドしか実行
しません（[引数のバインド](#引数のバインド) 参照）。手作りのトークンで別の
public / protected メソッドを指しても無視されます。

### 関数型: `PageContext::action()`

関数スタイルのページでは `PageContext::action()` でサーバアクションを宣言します。
ファクトリクロージャはリクエスト毎（フォーム送信時の POST も含む）に再実行され
るため、ディスパッチ前にアクションテーブルが再構築され、トークンは `(pageId,
name)` のみを保持すれば十分です:

```php
<?php
// src/Pages/users/page.psx
declare(strict_types=1);

use App\Service\UserRepository;
use Polidog\Relayer\Router\Component\PageContext;
use Polidog\Rosanna\Runtime\Element;

return function (PageContext $ctx, UserRepository $users): Closure {
    $save = $ctx->action('save', function (array $form) use ($users, $ctx): void {
        $users->create($form['name']);
        $ctx->redirect('/users'); // 303 Post/Redirect/Get。ここでアンワインド
    });

    return function () use ($save, $users): Element {
        return (
            <main>
                <ul>{\array_map(fn($u) => <li>{$u->name}</li>, $users->all())}</ul>
                <form action={$save}>
                    <input name="name" />
                    <button>save</button>
                </form>
            </main>
        );
    };
};
```

ハンドラの第1引数には POST ボディが渡されます (`_rosanna_action` /
`_rosanna_csrf` は除外済み)。アクション名はページごとに一意で、同じ名前を
2 回登録すると例外になります。

ファクトリの外、たとえば `Renderable` の子の `render()` からも
`PageContext::current()->action()` で登録できます。ページの子でもレイアウトの
子でもかまいません。アクションを送信した POST では、ディスパッチの前に描画関数と
それを囲むレイアウト、木の中の `Renderable` の子 (配列、入れ子の要素、defer の
フォールバックの中も含む) を一度描画して登録を済ませ、ディスパッチの後に応答用に
もう一度描画します。GET や、ファクトリで登録したアクションへの POST では描画は
1 回です。ファクトリで宣言したメタデータとスクリプトは応答にも残り、描画中に
宣言したものは 2 回目の描画で宣言し直されます (2 重にはなりません)。

応答の描画では描画関数をもう一度呼ぶので、子はその描画の props で作られた新しい
オブジェクトです (アクションが足したリストの項目は応答に出ます)。アクションが子の
`$this` に持たせた状態は引き継がれます。1 回目の描画の子でアクションが **変えた**
プロパティを、新しい木の同じ位置にある同じクラスの子へ、描画の前に写します。
readonly のプロパティは props とみなして写さず、アクションが変えなかったプロパティは
新しい子の値のままです。なので、フォームの子が自分の入力エラーを持てます。

```php
final class ContactForm implements Renderable
{
    private array $errors = [];

    public function __construct(private readonly string $title) {}

    public function render(): Element
    {
        $send = PageContext::current()->action('send', function (array $form): void {
            $result = Validator::object([/* ... */])->safeParse($form);
            if (!$result->success) {
                $this->errors = $result->errors; // 応答に出る
            }
        });

        return <form action={$send}>{/* $this->title, $this->errors ... */}</form>;
    }
}
```

「同じ位置」は木の中の位置で、React が型と位置で状態を保つのと同じです。アクションで
フォームより前に来る子が変わると (たとえば前に新しいリストの項目を子として描く)、
状態はそのとき同じ位置にある同じクラスの子に渡ります。プロパティには代入してください
(`$this->errors = ...`、`$this->errors[] = ...`)。プロパティが持つオブジェクトの中を
書き換えても検出されません。ページ自体が使う状態や、そうした並びの変化をまたいで
残したい状態は、ファクトリに置いて参照で取り込みます
([送信失敗時の再レンダリング](#送信失敗時の再レンダリング) を参照)。

### 引数のバインド

第3引数 `$args` でハンドラに値をバインドできます。フォームボディの **後ろ**
に渡されます:

```php
// リスト → 位置引数:        handler($form, 42)
$delete = $ctx->action('delete', function (array $form, int $id) use ($repo): void {
    $repo->delete($id);
}, [$user->id]);

// 連想配列 → 名前付き引数:  handler(formData: $form, id: 42)
$ctx->action('delete', fn (array $formData, int $id) => $repo->delete($id), ['id' => $user->id]);
```

アクショントークン（対象ページ / クラス + アクション名 / メソッド + `$args`）は
`$_SESSION` に保持するセッションごとのランダムな鍵（CSRF トークンの隣）で
**HMAC 署名** され、ディスパッチ前に検証されます。クライアント側で対象や
`$args` を書き換えたトークン、別セッション向けに発行されたトークンは `403` で
拒否され、ハンドラは実行されません。POST されたフィールドは第1引数（フォーム
データ）にしか入らないので、バインド引数と同名のフィールドを送っても上書き
できません。`$args` は署名されますが **暗号化はされません** — ページの
ソースから読めるので秘密情報はバインドしないでください。また認可はハンドラ内
で必ず行ってください（正規トークンが証明するのは「サーバがその値をバインド
した」ことであり、「現在のユーザーがその資源を操作してよい」ことではありません）。

### 送信失敗時の再レンダリング

関数型ページのファクトリクロージャはリクエスト毎に再実行され、アクション
ハンドラはレンダラ生成の **後** に走ります。検証エラーなどで同じページを
出し直したいときは、状態を参照渡し (`&$errors`) でキャプチャし、ディス
パッチ後の値をレンダラ側で読みます（[バリデーション](#バリデーション)の
`safeParse` と組み合わせる典型パターン。完全な例は
`example/src/Pages/signup/page.psx`）:

```php
return function (PageContext $ctx) use ($schema): Closure {
    $errors = [];
    $save = $ctx->action('save', function (array $form) use ($schema, &$errors, $ctx): void {
        $result = $schema->safeParse($form);
        if (!$result->success) { $errors = $result->errors; return; }
        // ... 成功時: $ctx->redirect('/users') (303 Post/Redirect/Get)
    });

    // $errors はアクション実行後に書き換わる → 参照で取り込んで描画する
    return function () use ($save, &$errors): Element { /* $errors を表示 */ };
};
```

## サービス登録

サービス登録の方法は 2 通り。両方を併用できます。YAML/PHP ファイルが先に
ロードされ、その後 `AppConfigurator` が走るので、後者で上書きできます。

### Option A — `config/services.yaml` (自動ロード)

`composer.json` と同じ階層に `config/services.yaml` を置けば自動でロード
されます。Symfony 流のイディオマティックな書き方:

```yaml
# config/services.yaml
services:
  _defaults:
    autowire: true
    autoconfigure: true
    public: true

  App\Service\PdoUserRepository: ~

  App\Service\UserRepository:
    alias: App\Service\PdoUserRepository
```

`config/services.php`（`ContainerConfigurator` クロージャを return する形）
や `config/services.yml` も認識されます。

#### 環境別の設定

`<env>` は `dev`（`APP_ENV=dev` または `APP_ENV=development`）か `prod`
（それ以外）に解決されます。

**`when@<env>` ブロック** — `services.yaml` 内に書くファイル内 env 分岐
（Symfony 標準の書き方）:

```yaml
# config/services.yaml
services:
  App\Service\Mailer: ~

when@dev:
  services:
    App\Service\LoggingMailer: ~   # dev でのみ Mailer を置き換え
```

**`services.{env}.yaml` / `.yml` サイドファイル** — 基本ファイルの後に
ロードされる環境専用ファイル。環境別設定が多い場合に便利:

```yaml
# config/services.dev.yaml  （または services.dev.yml）
services:
  App\Service\LoggingMailer: ~
```

`services.php` / `services.{env}.php` も同様に使えます。優先順位（低→高）:
フレームワーク既定値 → `services.{yaml,yml,php}`（`when@<env>` 含む）→
`services.{env}.{yaml,yml,php}` → `AppConfigurator`。

### Option B — `AppConfigurator` (PHP)

`AppConfigurator` を継承し、`ContainerBuilder` 上でサービス登録します。
フレームワーク側で autowire + public がデフォルトで適用されるので、最小
構成なら `register()` 一発で済みます:

```php
<?php
// src/PagesConfigurator.php
declare(strict_types=1);

namespace App;

use App\Service\UserRepository;
use App\Service\PdoUserRepository;
use Polidog\Relayer\AppConfigurator as BaseConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class AppConfigurator extends BaseConfigurator
{
    public function configure(ContainerBuilder $container): void
    {
        $container->register(PdoUserRepository::class);
        $container->setAlias(UserRepository::class, PdoUserRepository::class)
            ->setPublic(true);
    }
}
```

`boot()` に渡します:

```php
Relayer::boot(__DIR__ . '/..', new App\AppConfigurator(__DIR__ . '/..'))->run();
```

### PSX コンポーネントからのサービス取得

PSX コンポーネントファイル（`.psx`）はプレーンなクロージャのため、コンストラクタ
インジェクションが使えません。コンポーネント内では `Relayer::container()` で
DI コンテナからサービスを直接取得できます:

```php
<?php
// src/Components/TodoList.psx
declare(strict_types=1);

namespace App\Components;

use Polidog\Relayer\Db\Database;
use Polidog\Relayer\Relayer;
use Polidog\Rosanna\Runtime\Element;

return function (array $props): Element {
    $db = Relayer::container()->get(Database::class);
    $todos = $db->fetchAll('SELECT id, title, done FROM todos ORDER BY id');

    return (
        <ul>
            {array_map(fn($t) => <li>{$t['title']}</li>, $todos)}
        </ul>
    );
};
```

`Relayer::container()` は `boot()` が構築した PSR-11 コンテナを返します。
`boot()` より前に呼ぶと `\LogicException` を投げます。ページハンドラや
ルートクラスなど通常のサービスは `AppConfigurator` でコンストラクタ
インジェクションするのが正道です。このメソッドはクロージャゆえに
インジェクションが難しい PSX コンポーネント専用の逃げ道です。

deferred コンポーネントが例外を投げると、`/_defer/{name}` の応答はこれまでどおり
本文のない `500` ですが、失敗はコンテナの `LoggerInterface`（と dev のプロファイラ）
にも記録されます。PHP のエラーログだけではありません。

コンポーネントの引数はコンテナから解決するので、`RosannaDefer::setArgumentResolver()`
は効きません。コンテナなしで `PsxComponentRegistrar::configure()` を呼ぶコードは、
`argumentResolver:` で独自のリゾルバーを渡せます。

### autowire のデフォルト挙動

フレームワークは登録済みの `Definition` を一通り見て:

- 引数を明示していなければ `autowired = true` を立てる
- PSR-11 `get($id)` から取れるよう `public = true` を立てる

を行います。private にしたい等の意図がある場合は `Definition` 側で明示
すれば、利用者の設定が勝ちます。

## ページへのサービス注入

クラス型ページは自動的にコンストラクタ注入されます。コンテナへの登録は
**不要** です（未登録クラスはリフレクションベースの autowire でフォール
バック処理され、各引数は Symfony コンテナから解決されます）:

```php
<?php
// src/Pages/users/page.psx
declare(strict_types=1);

namespace App\Pages\Users;

use App\Service\UserRepository;
use Polidog\Rosanna\Runtime\Element;
use Polidog\Relayer\Router\Component\PageComponent;

final class UsersPage extends PageComponent
{
    public function __construct(private readonly UserRepository $users)
    {
    }

    public function render(): Element
    {
        $users = $this->users->all();
        // ...
    }
}
```

サービスタグやデコレータ、ファクトリ経由の生成など、独自の挙動が必要な
場合のみ `AppConfigurator` で登録してください。

登録したページ・レイアウト・エラーページも、リクエストごとに作り直されます。
コンテナは `src/Pages` の下の `page`・`layout`・`error` ファイルで宣言された
クラス（`Renderable` を実装するだけのクラスも含む）と、`PageComponent` か
`ErrorPageComponent` を継承するクラス、`LayoutInterface` を実装するクラスを
共有しないサービスにします（`setShared(true)` を指定しても同じです）。
`relayer container:compile` でコンパイルしたコンテナでも同じです。コンポーネント
など、それ以外の `Renderable` のサービスは共有されたままです。そのため、ページが
コンストラクタで作ったオブジェクト（フォームや DTO など）が、常駐する worker で
次の訪問者に状態を持ち越すことはありません。注入されたサービスは、これまでどおり
コンテナが共有するものです。ルーターは作り直したオブジェクトをそのまま描画する
ので、ページやレイアウトは複製できなくてもかまいません。

`set()` でコンテナに渡したオブジェクトは作り直せないため、ルーターはその浅い
複製を描画します。複製が持つオブジェクトはリクエスト間で共有され、複製できない
クラス（`private __clone()` を持つもの）はリクエストが `RuntimeException` で
失敗します。ページをこの方法で登録しないでください。

## HTTP リクエストへのアクセス

`Polidog\Relayer\Http\Request` をページ (関数型ファクトリでもクラス
コンストラクタでも) の引数に宣言すると、現在のリクエストの imutable な
スナップショットが注入されます。`$_GET` / `$_POST` / `$_SERVER` を
ページから直接触る必要はありません。

```php
<?php
// src/Pages/signup/page.psx
declare(strict_types=1);

use Polidog\Relayer\Http\Request;
use Polidog\Relayer\Router\Component\PageContext;
use Polidog\Rosanna\Runtime\Element;

return function (PageContext $ctx, Request $req): Closure {
    $errors = [];

    if ($req->isPost()) {
        $email = $req->post('email') ?? '';
        if (!\filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'メールアドレスの形式が正しくありません';
        }
        if ([] === $errors) {
            $ctx->redirect('/thanks'); // 303 Post/Redirect/Get。ここでアンワインド
        }
    }

    return function () use ($errors, $req): Element {
        // ... フォームを描画、$req->post('email') を <input> に流し込み
    };
};
```

`Request` API (すべて immutable):

| メソッド                     | 戻り値                                            |
| ---------------------------- | ------------------------------------------------- |
| `$req->method`               | 大文字化済み HTTP メソッド                        |
| `$req->path`                 | クエリ文字列を除いたパス（パーセントエンコードされた正規の表記） |
| `$req->decodedPath()`        | `$req->path` をデコードした値。比較用（例: `/日本語`） |
| `$req->uri()`                | クエリ文字列込みの生のリクエスト URI              |
| `$req->isGet()` / `isPost()` | `bool`                                            |
| `$req->isMethod('PUT')`      | `bool`                                            |
| `$req->post($key)`           | `?string` (存在しない / 文字列でないと null)      |
| `$req->query($key)`          | `?string`                                         |
| `$req->header($name)`        | `?string` (大文字小文字を無視)                    |
| `$req->allPost()`            | `array<string, mixed>` (生のボディ全体)           |
| `$req->allQuery()`           | `array<string, mixed>`                            |
| `$req->allHeaders()`         | `array<string, string>` (キーは小文字化)          |
| `$req->body()`               | 生のリクエストボディ (`php://input` を遅延読み)   |
| `$req->json()`               | `?array` — ボディを JSON として解釈、不正なら null |
| `$req->file($name)`          | `?UploadedFile` (`name[]` のフィールドは null)    |
| `$req->files()`              | `array<string, UploadedFile\|list<UploadedFile>>` |
| `$req->ip()`                 | `?string` — サーバが報告した `REMOTE_ADDR`        |
| `$req->clientIp()`           | `?string` — `TrustedProxy` が解決した IP、無ければ `ip()` |
| `$req->host()` / `scheme()`  | `?string` / `'http'\|'https'`                     |
| `$req->url()`                | `?string` — このリクエストの絶対 URL              |

テストでは `new Request(method: 'POST', path: '/signup', post: [...])` を
直接構築すれば良く、スーパーグローバルを書き換える必要はありません。

**スーパーグローバルは一切触る必要がありません。** `$_GET` / `$_POST` /
`$_SERVER` / `$_FILES` / `php://input` はすべて注入された `Request` から
取れます。`<X defer />` フラグメントの中でも同じで、deferred コンポーネントは
ページと同様にコンテナから autowire されるため、`Request` や
`Authenticator` などのサービスを型で受け取れます:

```php
// src/Components/UserHeader.psx — session_start() も $_SESSION も不要
return function (array $props, Authenticator $auth): Element {
    $name = $auth->user()?->displayName;
    …
};
```

JSON API とアップロードの例:

```php
// src/Pages/api/todos/route.php
return [
    'POST' => function (Request $req, TodoRepository $todos): Response {
        $payload = $req->json();
        if (null === $payload) {
            return Response::json(['error' => 'invalid JSON body'], 400);
        }

        return Response::json($todos->create($payload), 201);
    },
];

// アップロード — $_FILES は正規化済み (`name[]` も含む)
$avatar = $req->file('avatar');
if (null !== $avatar && $avatar->isValid()) {
    $avatar->moveTo(__DIR__ . '/../var/uploads/' . \bin2hex(\random_bytes(8)));
}
```

`UploadedFile` は `clientName` / `clientMimeType` / `size` / `tmpName` /
`error` と、`isValid()` / `contents()` / `moveTo()` を持ちます
(`moveTo()` は本物のアップロード以外を拒否します)。`ip()` は
`REMOTE_ADDR` のみを返します — `X-Forwarded-For` はクライアントが
自由に送れるためです。信頼できるプロキシ配下では `TrustedProxy`
（ミドルウェア節参照）を配線し、`clientIp()` を読んでください（何も解決
されなければ `ip()` にフォールバックします）。

## 認証

セッションベースの認証が標準で組み込まれています。アプリ側はユーザー
検索（`UserProvider`）だけを実装し、パスワードハッシュ・セッション保存
された principal・リクエスト時のガード処理はフレームワークが配線します。

### 1. `UserProvider` の実装

ユーザーが入力した識別子（典型的にはメールアドレス）から `Credentials`
を返します。`Credentials` はセッションに保存される `Identity` と、
検証に使うパスワードハッシュのペアです。識別子が見つからなければ
`null` を返してください。

```php
<?php
declare(strict_types=1);

namespace App\Auth;

use Polidog\Relayer\Auth\Credentials;
use Polidog\Relayer\Auth\Identity;
use Polidog\Relayer\Auth\UserProvider;

final class PdoUserProvider implements UserProvider
{
    public function __construct(private readonly \PDO $pdo) {}

    public function findByIdentifier(string $identifier): ?Credentials
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, name, password_hash, roles FROM users WHERE email = ?'
        );
        $stmt->execute([\strtolower(\trim($identifier))]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (false === $row) {
            return null;
        }

        return new Credentials(
            identity: new Identity(
                id: (int) $row['id'],
                displayName: (string) $row['name'],
                roles: \json_decode((string) $row['roles'], true) ?: [],
            ),
            passwordHash: (string) $row['password_hash'],
        );
    }
}
```

### 2. プロバイダのバインド

`Authenticator`、`PasswordHasher`（デフォルトは `NativePasswordHasher` /
`PASSWORD_DEFAULT`）、`SessionStorage`（`NativeSession`）はフレームワーク
が自動登録します。アプリ側で必要なのは `UserProvider` のバインドだけです:

```yaml
# config/services.yaml
services:
  _defaults:
    autowire: true
    autoconfigure: true
    public: true

  App\Auth\PdoUserProvider: ~

  Polidog\Relayer\Auth\UserProvider:
    alias: App\Auth\PdoUserProvider
```

`UserProvider` をバインドしないアプリではコストはかかりません —
`Authenticator` はインターフェースがバインドされたときだけ登録される
ので、認証を使わないプロジェクトはこれまで通りに動きます。

### 3. ログイン

ログインページに `Authenticator` を注入し、`attempt()` を呼びます。
成功時はセッション ID が再生成され（session fixation 対策）、`Identity`
のスナップショットがセッションに保存されます。

```php
<?php
// src/Pages/login/page.psx
declare(strict_types=1);

use Polidog\Relayer\Auth\Authenticator;
use Polidog\Relayer\Router\Component\PageContext;
use Polidog\Rosanna\Runtime\Element;

return function (PageContext $ctx, Authenticator $auth): Closure {
    $error = null;

    $login = $ctx->action('login', function (array $form) use ($auth, &$error, $ctx): void {
        $identity = $auth->attempt(
            (string) ($form['email']    ?? ''),
            (string) ($form['password'] ?? ''),
        );

        if (null === $identity) {
            $error = 'メールアドレスかパスワードが違います。';

            return;
        }

        $ctx->redirect('/dashboard'); // 303 Post/Redirect/Get。ここでアンワインド
    });

    return function () use ($login, &$error): Element {
        // ... フォームを描画、$error は単一の汎用メッセージで表示
    };
};
```

`Authenticator` API:

| メソッド                          | 戻り値        | 備考                                                     |
| --------------------------------- | ------------- | -------------------------------------------------------- |
| `attempt($id, $password)`         | `?Identity`   | `UserProvider` + hasher で検証。成功時はログイン処理も。 |
| `login(Identity $identity)`       | `void`        | 解決済みの principal を即セッションに（SSO・signup）。   |
| `logout()`                        | `void`        | principal を破棄し、セッション ID を再生成。             |
| `user()`                          | `?Identity`   | 現在ログイン中の principal、または `null`。              |
| `check()`                         | `bool`        | `user() !== null` のショートカット。                     |
| `hasRole($role)` / `hasAnyRole`   | `bool`        | ロール検査。                                             |

`attempt()` は識別子が見つからなくてもダミーハッシュを使って
`password_verify` を実行するので、応答時間からアカウントの存在を
推測することはできません。失敗は常に `null` を返すので、呼び出し側は
どのフィールドが弾かれたかを開示せず、単一の汎用エラーを表示してください。

### 4. ページの保護

#### クラス型: `#[Auth]`

`PageComponent` の派生クラスに `Polidog\Relayer\Auth\Auth` アトリビュート
を付けます。ガードは `InjectorContainer` でページがインスタンス化される
**前** に走るので、未認証リクエストはページ本体もその依存サービスも
構築しません。

```php
<?php
namespace App\Pages;

use Polidog\Relayer\Auth\Auth;
use Polidog\Relayer\Router\Component\PageComponent;

#[Auth] // 認証済みなら誰でも
final class DashboardPage extends PageComponent { /* ... */ }

#[Auth(roles: ['admin'])] // ロールゲート。一般ユーザーは 403
final class AdminPage extends PageComponent { /* ... */ }

#[Auth(redirectTo: '')] // 空文字 → リダイレクトせず 401（JSON / API 向け）
final class ApiEndpoint extends PageComponent { /* ... */ }
```

| パラメータ      | 既定値      | 効果                                                   |
| --------------- | ----------- | ------------------------------------------------------ |
| `roles`         | `[]`        | いずれか 1 つのロールが必要（空 = 認証済みなら誰でも） |
| `redirectTo`    | `'/login'`  | 未認証リクエストの転送先。空文字 → `401` を返す        |

未認証リクエストは `302 Location: /login?next=<元のパスとクエリ>` でリダイレクト
されます（URL エンコード済み・同一オリジンのみ）。`GET /boards/1?x=1&y=2` は
`/login?next=%2Fboards%2F1%3Fx%3D1%26y%3D2` になります。`/{locale}` プレフィックス
付きのリクエストでは両方に残り、`GET /ja/boards` は
`/ja/login?next=%2Fja%2Fboards` になります。認証済みでもロールが足りない場合は
`403 Forbidden`。 `401` / `403` はどちらも
[`error.psx`](#エラーページ)（無ければデフォルト表示）を描画します。

`#[Auth]` は `#[Cache]` より先に評価されるので、未認証リクエストが
キャッシュ可能な `304` を作って共有キャッシュ経由で漏れることはありません。
`#[Auth]` と `#[Cache]` の併用は問題ありませんが、ユーザー単位で
ガートしているページは `Cache-Control: private` を選ぶのが無難です。

親クラスの `#[Auth]` は、継承したページにも適用されます。共通の基底ページに
付ければ、まとめて保護できます。ページ自身にも `#[Auth]` があれば、親のものを
置き換えます。ロールは合算されません。

`#[Auth]` を付けたページには認証器が必要です。`UserProvider` も
`TokenVerifier` もバインドされていない場合、そのページへのリクエストは
`$ctx->requireAuth()` と同じく `500` になり、原因がログに残ります。
検査なしで表示されることはありません。

#### 関数型: `$ctx->requireAuth()` / `Identity` 注入

関数型ファクトリでは `PageContext` の宣言的ガードを使います:

```php
<?php
// src/Pages/dashboard/page.psx
declare(strict_types=1);

use Polidog\Relayer\Router\Component\PageContext;
use Polidog\Rosanna\Runtime\Element;

return function (PageContext $ctx): Closure {
    $user = $ctx->requireAuth(); // 失敗時 AuthorizationException

    return fn(): Element => <h1>こんにちは、{$user->displayName}</h1>;
};
```

`requireAuth($roles = [], $redirectTo = '/login')` は `Identity` を返す
ので、そのまま埋め込めます。例外は AppRouter が捕捉し、`#[Auth]` と
同じ `302` / `401` / `403` レスポンスを返します。

ログイン状態によって描画を切り替えるページなら、ファクトリに `?Identity`
を宣言してください。フレームワークが現在の principal を注入します
（未ログインなら `null`）:

```php
return function (PageContext $ctx, ?Identity $user): Closure {
    $ctx->metadata(['title' => $user?->displayName ?? 'ようこそ']);

    return fn(): Element => null !== $user
        ? <p>こんにちは、{$user->displayName}</p>
        : <a href="/login">ログイン</a>;
};
```

null 許容でない `Identity` を宣言すると「認証必須」とみなされ、未認証
時には `requireAuth()` と同じくリダイレクトされます（クラス型での
`#[Auth]` 相当）。

### 5. 差し替え可能なパーツ

既定値は実用的ですが、すべて差し替え可能です。`services.yaml`（または
`AppConfigurator`）で別の実装をバインドすれば上書きできます:

| インターフェース                            | 既定値                    | 差し替えどき…                                |
| ------------------------------------------- | ------------------------- | -------------------------------------------- |
| `Polidog\Relayer\Auth\UserProvider`         | *(未バインド・アプリ供給)*| 常に — これがアプリの user lookup            |
| `Polidog\Relayer\Auth\PasswordHasher`       | `NativePasswordHasher`    | 特定アルゴリズム / pepper を使いたいとき     |
| `Polidog\Relayer\Auth\SessionStorage`       | `NativeSession`           | Redis / DB 等で session を持ちたいとき       |

`NativePasswordHasher` は `PASSWORD_DEFAULT` を使うので、その時点の
PHP が最強と判断するアルゴリズムを自動採用します（現状は bcrypt）。
libargon2 が使える環境で argon2id を強制したい場合は:

```php
$container->register(NativePasswordHasher::class)
    ->setArguments([\PASSWORD_ARGON2ID]);
```

`NativeSession` はセッションを遅延起動するので、DI で解決しただけでは
`Set-Cookie` は送りません。セッションを新しく作るのは書き込みだけです。
セッション Cookie のないリクエストでは、読み取りは空として扱い何も開始
しないため、`$auth->user()` を確認するだけのページでは、匿名の訪問者に
`Set-Cookie` が付かず CDN でキャッシュできます。既存の CSRF トークン機構と
`$_SESSION` を共有するため、`session_start` の重複も起きません。

セッション Cookie には `HttpOnly` と `SameSite=Lax` を付け、
`$_SERVER['HTTPS']` が TLS 接続を示すときは `Secure` も付けます。TLS を
終端するプロキシの背後では `session.cookie_secure=1` を設定するか、PHP に
`HTTPS=on` を渡してください（`X-Forwarded-Proto` は見ません）。補うのは PHP
の既定値のままの属性だけなので、アプリの設定が優先されます。セッション開始
前の `session_set_cookie_params()` で指定した値（`SameSite=Strict`、
`lifetime`、`path`、`domain`）と、`php.ini` / `-d` の値（明示した
`session.cookie_httponly=0` を含む）はそのまま使います。`php.ini` で無効に
するときは `0` と書いてください（PHP は `Off` を空として読むため、標準の
`php.ini` と区別できません）。実行時の `httponly => false` は既定値と区別
できないので、Cookie の既定値をすべて無効にしたい場合は `run()` の前に次を
呼びます。

```php
Polidog\Relayer\Http\SessionStarter::leaveCookieParamsToApp();
```

### 注意点

- 認証ガードは `InjectorContainer`（クラス型ページ）と factory 引数
  リゾルバ（`Identity` 注入・`requireAuth`）で走ります。`#[Auth]` を
  使えるのはクラス型ページだけです。ページの factory、描画クロージャ、
  `route.php` のハンドラ、PSX コンポーネント、レイアウトに付けると、無視されずにエラーに
  なります（`500`、原因はログに残ります）。関数では `$ctx->requireAuth()`
  を使い、まとめて保護するときはページの基底クラスに付けてください。レイアウトは
  別経路で解決されるため自動ガードの対象外。レイアウト側で認証状態を
  読みたい場合は、コンストラクタに `?Authenticator` を注入して
  `render()` から `$auth?->user()` を呼んでください。
- **deferred コンポーネントは自分で認可してください。** `/_defer/{name}` は
  公開の GET です。表示元のページに付けた `#[Auth]` や `requireAuth()` も、
  `middleware.php` も効きません。`$props` はクエリ文字列から来るので、誰でも
  書き換えられます。ユーザーは prop ではなく `Authenticator` から取り、prop で
  指定されたレコードは本人のものか確認してください:

  ```php
  return deferred(
      function (array $props, Authenticator $auth, OrderRepository $orders): Element {
          $user = $auth->user();
          if (null === $user) {
              return <p>ログインしてください。</p>;
          }

          // $props['userId'] は使わない。訪問者が書き換えられる。
          return <OrderList orders={$orders->forUser($user->id)} />;
      },
      defer: new Defer(name: 'orders', cacheControl: 'private, no-store'),
  );
  ```
- ログインリダイレクトの `?next=<path>` は同一オリジン専用ですが、URL から
  来る値なので誰でも細工できます。ログインページでは
  `AuthGuard::safeNext($request->query('next'), '/dashboard')` で検証して
  ください。クエリ付きのパスは通り、`//evil.com`、`/\evil.com`、絶対 URL、
  制御文字を含む値は既定値に置き換わります。
- ロケールプレフィックスを付けるのは、同一オリジンでプレフィックスがまだ
  付いていない `redirectTo` だけです。絶対 URL の `redirectTo` はそのまま使われ、
  `next`（クエリ込み）も付きます。`/ja/login` は `/login` と同じページに
  ルーティングされるので、Relayer のルーター外にあるログインページ（Web サーバーが
  直接返すものなど）は絶対 URL で指定してください。そうしないと `/ja/login` は 404
  になります。
- セッションはログインとログアウト **両方** で再生成します。攻撃者が
  ログイン前のセッション ID を奪取しても、ユーザーが認証した時点で
  そのセッション ID は無効になります。

### 6. トークン認証（Firebase / Cognito）

クライアント SDK が署名済み ID トークンを発行する構成（Firebase JS
SDK、AWS Amplify、Cognito Hosted UI）では、パスワードハンドシェイク
の代わりにそのトークンを検証します。OAuth のリダイレクト/コード交換
フローはフレームワーク側に **持ちません**。クライアントがトークンを
保持し `Authorization: Bearer <jwt>` で送信、Relayer は IdP 公開の
JWKS で署名を、登録済みクレーム（`iss`・`aud`・`exp`/`nbf`/`iat`、
Cognito は `token_use`）を検証します。

#### `TokenVerifier` をバインドする

`TokenVerifier` は `UserProvider` のトークン版です。`Firebase` /
`Cognito` ファクトリで生成します。Symfony のサービス factory 構文で
設定だけに収まり、グルーコードは不要です:

```yaml
# config/services.yaml
services:
  _defaults: { autowire: true, autoconfigure: true, public: true }

  # Firebase
  Polidog\Relayer\Auth\Token\TokenVerifier:
    factory: ['Polidog\Relayer\Auth\Token\Firebase', 'verifier']
    arguments:
      $http: '@Polidog\Relayer\Http\Client\HttpClient'
      $projectId: '%env(FIREBASE_PROJECT_ID)%'
      $cacheDir: '%app.project_root%/var/cache/jwks'

  # …または Cognito
  # Polidog\Relayer\Auth\Token\TokenVerifier:
  #   factory: ['Polidog\Relayer\Auth\Token\Cognito', 'verifier']
  #   arguments:
  #     $http: '@Polidog\Relayer\Http\Client\HttpClient'
  #     $region: '%env(COGNITO_REGION)%'
  #     $userPoolId: '%env(COGNITO_USER_POOL_ID)%'
  #     $appClientId: '%env(COGNITO_APP_CLIENT_ID)%'
  #     $cacheDir: '%app.project_root%/var/cache/jwks'
```

| 環境変数                | 用途     | 例                      |
| ----------------------- | -------- | ----------------------- |
| `FIREBASE_PROJECT_ID`   | Firebase | `my-app`                |
| `COGNITO_REGION`        | Cognito  | `ap-northeast-1`        |
| `COGNITO_USER_POOL_ID`  | Cognito  | `ap-northeast-1_AbCdEf` |
| `COGNITO_APP_CLIENT_ID` | Cognito  | `7f3k…`（app client id）|

JWKS はフレームワークの `HttpClient` 経由で取得し（dev プロファイラ
にも乗ります）、URL ごとにディスクへキャッシュ、応答の
`Cache-Control: max-age` を尊重します。鍵ローテーションは自動です。
キャッシュに無い `kid` のトークンが来ると 1 回だけリフレッシュします
（レート制限付きなので偽 `kid` の連打を JWKS フェッチ洪水に増幅でき
ません）。JWKS エンドポイント到達不能は運用障害として表に出し、全
ユーザーを黙ってログアウト扱いには **しません**。

#### モード A — ステートレス API（リクエスト毎の Bearer）

`TokenVerifier` だけをバインド（`UserProvider` なし）すると、
`AuthenticatorInterface` はステートレスな `TokenAuthenticator` に解決
され、**同じ** `#[Auth]` / `requireAuth()` がそのまま機能します。毎
リクエストで Bearer ヘッダから principal を再導出し、何も永続化しま
せん:

```php
#[Auth(redirectTo: '')]            // トークン無効/不在は 401（リダイレクトなし）
final class ApiEndpoint extends PageComponent { /* ... */ }

#[Auth(roles: ['admin'])]          // ロールはトークンのクレームから
final class AdminApi extends PageComponent { /* ... */ }
```

#### モード B — セッションログイン（1 回検証して Cookie セッション）

ログインルートでトークンを検証し、得た `Identity` を
`Authenticator::login()` に渡します。セッション `Authenticator` は
`UserProvider` を必要としなくなったので、ローカルにパスワードを
持たない Firebase/Cognito アプリでも、初回以降は通常の Cookie
セッションとセッションベースの `#[Auth]` をそのまま使えます:

```php
<?php
// src/Pages/auth/token/route.php — POST { } を Authorization: Bearer <jwt> 付きで
declare(strict_types=1);

use Polidog\Relayer\Auth\Authenticator;
use Polidog\Relayer\Auth\Token\BearerToken;
use Polidog\Relayer\Auth\Token\TokenVerifier;
use Polidog\Relayer\Auth\Token\AuthorizationHeader;
use Polidog\Relayer\Http\Response;

return [
    'POST' => static function (
        TokenVerifier $verifier,
        Authenticator $auth,
        AuthorizationHeader $header,
    ): Response {
        $identity = $verifier->verify(
            BearerToken::parse($header->value()) ?? '',
        );
        if (null === $identity) {
            return Response::json(['error' => 'invalid token'], 401);
        }

        $auth->login($identity);             // セッション ID を再生成

        return Response::json(['user' => $identity->toArray()]);
    },
];
```

#### 優先順位（ルールは 1 つ・ハイブリッド層なし）

| バインド済みサービス          | `AuthenticatorInterface` は…  | 備考                                                          |
| ----------------------------- | ----------------------------- | ------------------------------------------------------------- |
| `UserProvider`                | セッション `Authenticator`    | パスワードアプリ（従来動作）。                                 |
| `TokenVerifier` のみ          | `TokenAuthenticator`          | トークン優先 API。`#[Auth]` が Bearer を強制。                |
| 両方                          | セッション `Authenticator`    | セッション優先。`TokenAuthenticator` は特定 API ルートで型指定により注入可。 |

#### 注意

- **Bearer のみ。** トークンは `Authorization: Bearer …` から読みます。
  Apache/CGI では `.htaccess`/vhost の再注入ルールが無いと
  `Authorization` ヘッダが落ちることがあります。Relayer は
  `REDIRECT_HTTP_AUTHORIZATION` フォールバックも読みますが、その
  rewrite ルール自体は当該ホストに必要です。
- **クレームマッピングは差し替え可能。** 両ファクトリは任意の
  `identityMapper` クロージャ（`fn(\stdClass $claims): ?Identity`）を
  受け取り、カスタムクレーム/ロール源を写像できます。デフォルトは
  `sub` を id とし、表示名は `name → email → sub`（Cognito は
  `cognito:username` も）、ロールは `cognito:groups`（Cognito）または
  カスタム `roles` 配列（Firebase）から読みます。
- `TokenAuthenticator` の `attempt()` / `login()` / `logout()` は
  `LogicException` を投げます。ステートレスな Bearer 認証にはパス
  ワードハンドシェイクもセッションも無く、黙って no-op にするより
  明示的に失敗させます。

## `#[Cache]` による HTTP キャッシュ制御

`Polidog\Relayer\Http\Cache` をページクラスに付与すると、
`Cache-Control` / `Vary` / `ETag` ヘッダーが自動送出されます。
AppRouter がページをコンテナから解決するタイミングでアトリビュートが
評価され、レスポンスボディの前にヘッダーが出ます。

```php
<?php
// src/Pages/page.psx
declare(strict_types=1);

namespace App\Pages;

use Polidog\Relayer\Router\Component\PageComponent;
use Polidog\Relayer\Http\Cache;
use Polidog\Rosanna\Runtime\Element;

#[Cache(
    maxAge: 3600,
    sMaxAge: 86400,
    public: true,
    vary: ['Accept-Language'],
    etag: 'home-v1',
)]
final class HomePage extends PageComponent
{
    public function render(): Element { /* ... */ }
}
```

サポートしているパラメータ:

| Parameter         | 効果                                                |
| ----------------- | --------------------------------------------------- |
| `maxAge`          | `Cache-Control: max-age=<n>`                        |
| `sMaxAge`         | `Cache-Control: s-maxage=<n>` (CDN 用)              |
| `public`          | `Cache-Control: public`                             |
| `private`         | `Cache-Control: private`                            |
| `noStore`         | `Cache-Control: no-store`                           |
| `noCache`         | `Cache-Control: no-cache`                           |
| `mustRevalidate`  | `Cache-Control: must-revalidate`                    |
| `immutable`       | `Cache-Control: immutable`                          |
| `vary`            | `Vary: <カンマ区切り>`                              |
| `etag`            | `ETag: "<value>"` (生値は自動でクオート)            |
| `etagWeak`        | ETag を弱バリデータ `W/"…"` で送出                  |
| `lastModified`    | `Last-Modified: <RFC 7231 GMT>` (`strtotime()` 可)  |
| `etagKey`         | `EtagStore` から動的に引く論理キー。`etag` 優先。   |

### 条件付き GET / `304 Not Modified`

`etag` か `lastModified` が指定されていれば、安全メソッド（`GET`, `HEAD`）
に対してリクエストの `If-None-Match` / `If-Modified-Since` を評価し、
クライアントが最新版を持っていれば短絡します:

1. 検証用ヘッダー（`ETag`, `Last-Modified`, `Cache-Control`, `Vary`）が送出される
2. ステータスが `304 Not Modified` に設定される
3. ボディは出力されずリクエストが終わる

ETag 比較は RFC 7232 §2.3.2 の弱比較に準拠。`W/"v1"` と `"v1"` は一致と
みなされ、`*` はあらゆるタグにマッチします。

セッション Cookie か `Authorization` ヘッダーのあるリクエストには 304 を返さず、
必ず描画します。方針を評価する時点までにセッションを開始したリクエスト
（`middleware.php` が remember-me の Cookie からログインさせた場合など）も同じ
です。`$next()` の前に `session_write_close()` で閉じていても変わりません。
検証子は誰のリクエストかを含まないので、匿名で表示したブラウザが
ログイン後も匿名のコピーを使い続けるのを防ぐためです。

`Authorization` ヘッダーのあるリクエストへのレスポンスも、共有キャッシュに保存
できる状態では返しません。クラス型でも関数型のページでも、`private` /
`noStore` 以外の方針は `Cache-Control: private, no-store` で送ります。
middleware が `$request->withHeader()` で付けたヘッダーや、Apache/CGI が渡す
`REDIRECT_HTTP_AUTHORIZATION` も対象です。後者は本来のヘッダーがないとき
`Request` が `authorization` として読みます。セッション Cookie だけでは対象に
なりません。セッションに触れないページは宣言どおりの方針のままです（後述の
セッションの注意を参照）。

### サンプル

```php
#[Cache(
    maxAge: 3600,
    public: true,
    vary: ['Accept-Language'],
    etag: 'home-v1',
    etagWeak: true,
    lastModified: '2025-01-15 10:00:00 UTC',
)]
final class HomePage extends PageComponent { /* ... */ }
```

### 関数型ページ: `$ctx->cache()`

PHP アトリビュートはクラスにしか付けられないので、関数型 `page.psx` は
`PageContext` 経由でキャッシュ方針を宣言します:

```php
<?php
// src/Pages/feed/page.psx
declare(strict_types=1);

use Polidog\Relayer\Http\Cache;
use Polidog\Relayer\Router\Component\PageContext;
use Polidog\Rosanna\Runtime\Element;

return function (PageContext $ctx): Closure {
    // 軽い初期化のみ: キャッシュ宣言・パラメータ参照。ここで DB を叩かない。
    $ctx->cache(new Cache(maxAge: 60, public: true, etagKey: 'feed'));

    return function () use ($ctx): Element {
        // 重い処理はこちら — 304 で短絡されたときは実行されません。
        // ... DB クエリやページ構築
    };
};
```

外側の factory は毎リクエスト走る（軽量想定）、内側の render closure は
304 で短絡されなかったときだけ走ります。重い処理を内側に置けば、クラス
型と同じ「DB を叩かない 304 ヒット」が成立します。

`#[Cache]` で使えるパラメータはすべて `Cache` コンストラクタでも指定できます。

### `EtagStore` による動的 ETag

`etag: 'home-v1'` のような静的値はデプロイで内容が変わるコンテンツ向け。
データ駆動なページは `etagKey:` を宣言して、`EtagStore` から実行時に
値を引きます:

```php
#[Cache(maxAge: 60, public: true, etagKey: 'user-list')]
final class UsersPage extends PageComponent { /* ... */ }
```

フレームワークは、ページをインスタンス化する **前** に `EtagStore` を
参照します。クライアントの `If-None-Match` がストアの値と一致すれば
そのまま `304` を返すので、ページのコンストラクタもリポジトリも DB も
一切走りません。

データ更新側（リポジトリやコマンドハンドラ）は更新時にストアを書き換えます:

```php
final class UserRepository
{
    public function __construct(private readonly EtagStore $etags) {}

    public function save(User $user): void
    {
        // ... 永続化
        $this->etags->set('user-list', \sha1((string) \microtime(true)));
    }
}
```

#### デフォルト実装: `FileEtagStore`

ゼロコンフィグで使えるよう、フレームワークは `FileEtagStore` を
`$projectRoot/var/cache/etags/` 配下に自動登録します（1 キー 1 ファイル、
ファイル名は `sha1(key)`、書き込みは tmp → rename でアトミック）。

#### 別バックエンド (Redis 等)

`Polidog\Relayer\Http\EtagStore` を実装したクラスを `EtagStore`
の alias として登録すれば差し替え可能。phpredis を使う例:

```php
final class RedisEtagStore implements EtagStore
{
    public function __construct(
        private readonly \Redis $redis,
        private readonly string $prefix = 'etag:',
    ) {}

    public function get(string $key): ?string
    {
        $value = $this->redis->get($this->prefix . $key);
        return \is_string($value) && $value !== '' ? $value : null;
    }

    public function set(string $key, string $etag): void
    {
        $this->redis->set($this->prefix . $key, $etag);
    }

    public function forget(string $key): void
    {
        $this->redis->del($this->prefix . $key);
    }
}
```

`services.yaml` で配線:

```yaml
services:
  _defaults:
    autowire: true
    public: true

  Redis:
    factory: ['App\Factory\RedisFactory', 'connect']

  App\Infrastructure\RedisEtagStore: ~

  Polidog\Relayer\Http\EtagStore:
    alias: App\Infrastructure\RedisEtagStore
```

`AppConfigurator::configure()` で書く場合:

```php
$container->register(RedisEtagStore::class);
$container->setAlias(EtagStore::class, RedisEtagStore::class)->setPublic(true);
```

### 注意事項

- `#[Cache]` は `PageComponent` サブクラスでのみ評価されます。レイアウト
  や一般サービスに付けても無視されます（意図しないヘッダー送出を避ける
  ため）。
- `headers_sent()` が `true` の段階ではヘッダー書き込みはスキップされます。
- 宣言したキャッシュ方針は `session_start()` に上書きされません。方針を適用
  した時点でフレームワークが `session_cache_limiter('')` を設定します。方針の
  ないページがセッションを使う場合は、PHP の `no-store` のままです。
- セッションを使ったレスポンスは、共有キャッシュに保存できる状態では返しま
  せん。そのリクエストのどこかでセッションを開いていれば（どこから呼んだ
  `session_start()` でも、新規開始でも訪問者の Cookie からの再開でも、ページの
  前に `session_write_close()` で閉じていても）、`private` / `noStore` 以外の
  方針は `Cache-Control: private, no-store` に置き換えます。レイアウトで
  `$auth->user()` を読む `#[Cache(public: true)]` のページは、ログイン中の
  訪問者にはキャッシュされない形で返り、匿名の訪問者には宣言どおりの方針で
  返ります。ログイン中もブラウザにキャッシュさせたいページは `private: true`
  を宣言してください。この処理は `header_register_callback()` を使います。
  コールバックは 1 リクエストに 1 つだけなので、アプリが後から登録すると
  置き換えられます（先に登録したものはこの処理が置き換えます）。
- 304 短絡時の `exit;` は PSR-11 アダプタから出ます。**ページのコンスト
  ラクタも依存サービスも実行されない** 段階で短絡するので、DB アクセス
  を完全に回避できます。
- リクエスト・ユーザー単位で動的にキャッシュ方針を変えたい場合は、
  アトリビュートではなく `render()` 内で `header()` を直接書いてください。

## データベース

PDO の薄いラッパーです。生 SQL を渡し、素の配列が返ります。クエリビルダ
も SQL ファイルローダもありません。名前付き (`:id`) または位置 (`?`)
プレースホルダ付きの SQL を直接渡してください。手で配線すると面倒な 4 点
——Profiler 可視化・明示的なタイムアウト・単一の例外型・リクエスト内の
読み取りメモ化——をまとめて提供することが目的です。

### 有効化

DB 層は **`DATABASE_DSN` が設定されているときだけ** 登録されます。DB を
使わないアプリは何のコストも負わず、設定も不要です。

```
DATABASE_DSN=mysql:host=127.0.0.1;dbname=app;charset=utf8mb4
DATABASE_USER=app
DATABASE_PASSWORD=secret
DATABASE_TIMEOUT=5            # 接続タイムアウト・秒 (PDO::ATTR_TIMEOUT)
DATABASE_READ_TIMEOUT=10      # MySQL 読み取りタイムアウト・秒（任意）
```

`DATABASE_DSN` は標準の PDO DSN なので SQLite
(`sqlite:/path/app.db`)、PostgreSQL (`pgsql:host=...`) なども使えます。
`DATABASE_READ_TIMEOUT` は `mysql:` DSN のときだけ適用されます。

### 使い方

ページ／コンポーネントのコンストラクタで `Database` を受け取ります:

```php
use Polidog\Relayer\Db\Database;

final class UserPage extends PageComponent
{
    public function __construct(private readonly Database $db) {}

    public function render(): string
    {
        $user = $this->db->fetchOne(
            'SELECT id, name FROM users WHERE id = :id',
            ['id' => 42],
        );
        // ...
    }
}
```

| メソッド                         | 戻り値                              |
| ------------------------------- | ----------------------------------- |
| `fetchAll($sql, $params)`       | `list<array<string,mixed>>`         |
| `fetchOne($sql, $params)`       | `array<string,mixed>` または `null` |
| `fetchValue($sql, $params)`     | 先頭行の先頭カラム、なければ `null` |
| `perform($sql, $params)`        | 影響行数 (`int`)                    |
| `lastInsertId($name = null)`    | 直近の insert id (`string`)         |
| `transactional($callback)`      | コールバックの戻り値                |

```php
$db->transactional(function (Database $tx): void {
    $tx->perform('INSERT INTO orders (user_id) VALUES (?)', [$userId]);
    $tx->perform('UPDATE users SET order_count = order_count + 1 WHERE id = ?', [$userId]);
});
```

コールバックはトランザクション内で実行され、正常終了で commit、例外発生
で rollback して再送出します。トレース・キャッシュを効かせるため、渡って
くる `$tx` 引数を使ってください。

### 自動で得られるもの

- **エラー** — すべてのドライバ例外は単一の
  `Polidog\Relayer\Db\DatabaseException` として送出されます。元の
  `PDOException` は previous として保持されます。
- **タイムアウト** — DB が詰まった場合、ワーカーをハングさせず設定した
  タイムアウト内に `DatabaseException` として表面化します。
- **リクエスト内キャッシュ** — 同一の読み取り（同じ SQL + パラメータの
  `fetchAll` / `fetchOne` / `fetchValue`）はリクエストの間プロセス内
  キャッシュにヒットします。同じ参照を必要とする複数コンポーネントで
  構成されるページでも往復は 1 回で済みます。`perform` /
  `transactional` でキャッシュは全フラッシュ。リクエストスコープ限定で、
  TTL もクロスリクエスト共有もありません。
- **Profiler**（dev）— 実際のクエリはリクエストプロファイルに
  `db.query` / `db.mutate` / `db.transaction` の計時スパンとして SQL・
  バインド値付きで記録され、キャッシュヒットは `db.cache_hit` マーカー
  として残ります。本番では Profiler は no-op なのでオーバーヘッドは
  ありません。

## 外部 API フェッチ（HTTP クライアント）

外部 Web API を叩くための、ext-curl の薄いラッパーです。`Database` 層と
**同じデコレータ構成**——契約 → 具象 → dev トレース → リクエスト内
キャッシュ——で、メソッドと URL を渡すと `HttpResponse` が返ります。
ミドルウェアスタックも PSR-18 の間接層もありません。

### 有効化

`HttpClient` は **常に登録されます**。DB と違い必須設定がないため、
`EtagStore` と同様どのページ／コンポーネントからでも依存として受け取れ、
追加設定は不要です。タイムアウトは任意の環境変数で指定します:

```
HTTP_CLIENT_TIMEOUT=10           # 転送全体のタイムアウト・秒 (CURLOPT_TIMEOUT)
HTTP_CLIENT_CONNECT_TIMEOUT=3    # 接続のみのタイムアウト・秒 (CURLOPT_CONNECTTIMEOUT)
```

未設定なら cURL の既定（無制限）のままです。

### 使い方

ページ／コンポーネントのコンストラクタで `HttpClient` を受け取ります:

```php
use Polidog\Relayer\Http\Client\HttpClient;

final class WeatherPage extends PageComponent
{
    public function __construct(private readonly HttpClient $http) {}

    public function render(): string
    {
        $res = $this->http->get('https://api.example.com/weather?city=tokyo', [
            'Accept' => 'application/json',
        ]);

        if (!$res->ok()) {
            // 4xx/5xx は例外ではなく通常の HttpResponse。status を見て分岐
            return '取得できませんでした (' . $res->status . ')';
        }

        $data = $res->json();
        // ...
    }
}
```

| メソッド                                          | 戻り値         |
| ------------------------------------------------ | -------------- |
| `get($url, $headers = [])`                       | `HttpResponse` |
| `request($method, $url, $headers = [], $body = null)` | `HttpResponse` |

`HttpResponse` は `status` / `headers` / `body`（公開プロパティ）に加えて、
`ok()`（2xx 判定）、`json()`（JSON を PHP 値へデコード。オブジェクトは
連想配列。非 JSON なら `HttpClientException`）、`header($name)`（大文字
小文字を無視した単一
ヘッダ取得）を持ちます。

```php
$res = $this->http->request(
    'POST',
    'https://api.example.com/orders',
    ['Content-Type' => 'application/json'],
    json_encode(['item' => 'book']),
);
```

### 自動で得られるもの

- **エラー** — トランスポート障害（DNS・接続・TLS・タイムアウト・本文
  途絶）はすべて単一の `Polidog\Relayer\Http\Client\HttpClientException`
  として送出されます。**4xx/5xx は例外ではなく**、`status` で判定する
  通常の `HttpResponse` です（0 件の SELECT が `DatabaseException` に
  ならないのと同じ考え方）。
- **タイムアウト** — エンドポイントが詰まった場合、ワーカーをハングさせず
  設定したタイムアウト内に `HttpClientException` として表面化します。
- **HTTP のみ** — `http` / `https` 以外のスキーム（`file://`・`ftp://` など）の
  URL は `HttpClientException` になります。内部アドレスへの接続は**防ぎません**。
  ユーザー入力の URL を取得する場合は、事前にホストを許可リストと照合して
  ください。
- **リクエスト内キャッシュ** — 安全メソッド（`GET` / `HEAD`）の同一
  リクエスト（同じ method + URL + ヘッダ）はリクエストの間プロセス内
  キャッシュにヒットします。非安全メソッド（`POST` / `PUT` / `PATCH` /
  `DELETE` …）はキャッシュされず、その前にキャッシュを**全フラッシュ**
  します（`CachingDatabase` の `perform()` と同じ単純で安全な選択）。
  リクエストスコープ限定で、TTL もクロスリクエスト共有もありません。
  リダイレクトは追跡しません（3xx をそのまま返します）。
- **Profiler**（dev）— 実際の往復はリクエストプロファイルに
  `http.request` の計時スパンとして method・URL・status・バイト数付きで
  記録され、キャッシュヒットは `http.cache_hit` マーカーとして残ります。
  リクエストヘッダ／ボディは記録しません（`Authorization` 等の秘匿値が
  プロファイルに残らないよう、`TraceableDatabase` がバインド値を伏せるのと
  同じ方針）。本番では Profiler は no-op なのでオーバーヘッドはありません。

## バリデーション

`Polidog\Relayer\Validation` は [Zod](https://zod.dev/)（TypeScript）に
着想を得たスキーマバリデータです。フォーム入力（常に文字列で届く）を
coercion しつつ検証し、フィールドごとのエラーメッセージを 1 パスでまとめて
返します。追加の依存はありません。

### スキーマの宣言

`Validator` ファサードで組み立てます:

```php
use Polidog\Relayer\Validation\Validator;

$schema = Validator::object([
    'email' => Validator::string()->trim()->email(),
    'name'  => Validator::string()->trim()->required('Name is required.'),
    'age'   => Validator::int()->min(0)->optional(),
    'role'  => Validator::enum(['admin', 'member'])->default('member'),
]);
```

| ファクトリ                     | スキーマ                                                  |
| ------------------------------ | --------------------------------------------------------- |
| `Validator::string()`          | 文字列。`min/max/length/regex/email/url/trim/lower/upper`  |
| `Validator::int()`             | 整数。数値文字列を coercion。`min/max/positive/nonNegative`|
| `Validator::float()`           | 浮動小数点数。数値文字列を coercion                        |
| `Validator::bool()`            | 真偽値                                                    |
| `Validator::enum([...])`       | 許可値のいずれか。`literal()` は単一値                     |
| `Validator::object([...])`     | 連想配列。未知キーは既定で除去、`passthrough()` で保持     |
| `Validator::array($element)`   | 各要素を `$element` スキーマで検証                         |
| `Validator::email()` / `url()` | `string()->trim()->email()` / `url()` のショートカット     |

すべてのスキーマで使える修飾子（イミュータブル — 元のスキーマは変化せず
clone を返すので部品として再利用できます）:

| 修飾子                       | 意味                                            |
| ---------------------------- | ----------------------------------------------- |
| `optional()`                 | 未入力なら `null`。以降の検証はスキップ          |
| `nullable()`                 | `null` を許容（キー自体は必須）                  |
| `default($value)`            | 未入力時に使う既定値                            |
| `required(?$message)`        | 必須に戻す＋未入力メッセージの上書き             |
| `refine($predicate, $msg)`   | 任意の述語で追加検証                            |
| `transform($fn)`             | 検証通過後に最終変換                            |
| `satisfies($judge, $cond, $msg, $t)` | `Judge` による意味的チェック（後述）        |

`StringSchema` / `IntSchema` / `EnumSchema` では空文字を「未入力」として
扱うため、`optional` / `required` / `default` がフォームで直感的に効きます。

### パースする

```php
$result = $schema->safeParse($_POST);

if ($result->success) {
    $data = $result->data;          // coercion 済みの値
} else {
    $errors = $result->errors;      // ['email' => '...', 'address.zip' => '...']
}
```

- `safeParse($input): ParseResult` — 検証エラーで例外を投げません。
  `success` を見て分岐します。
- `parse($input): mixed` — 失敗時に `ParseError`（`$errors` を保持）を送出。
- ネストした `object` のエラーキーはドットパス（`address.zip`）になります。

### フォームアクションとの組み合わせ

`$ctx->action()` と一緒に使うのが典型例です
（`example/src/Pages/signup/page.psx`）:

```php
$schema = Validator::object([
    'name'     => Validator::string()->trim()->required('Name is required.'),
    'email'    => Validator::string()->trim()->email(),
    'password' => Validator::string()->min(8, 'Password must be at least 8 characters.'),
]);

$signup = $ctx->action('signup', function (array $form) use ($schema, &$errors): void {
    $result = $schema->safeParse($form);
    if (!$result->success) {
        $errors = $result->errors;   // フィールド別にビューへ
        return;
    }
    // $result->data は coercion 済み
});
```

### 意味的なチェック（TypeSafe Jev）

`satisfies($judge, $condition, $message, $threshold = 0.5)` は、コードでは
書けない検証（「スパムか」「本当に問い合わせ内容か」）を行います。値は
state `{"value": …}` として `Judge` に渡り、条件が成り立つ確率が
`$threshold` 以上なら通過します。

`TYPESAFE_API_KEY`（任意で `TYPESAFE_MODEL`、既定 `jev-latest`）を設定すると
`Polidog\Relayer\Validation\Judge` が `JevJudge` にバインドされ、
`HttpClient` 経由で [TypeSafe](https://docs.typesafe.ai/) の Jev に `noul`
質問を投げます。キー未設定なら `Judge` は登録されません。

```php
use Polidog\Relayer\Validation\Judge;

$schema = Validator::object([
    'body' => Validator::string()->trim()->min(10)
        ->satisfies($judge, '`value` is a genuine support question, not spam or ads', 'スパムと判定されました。', 0.7),
]);
```

- 安いチェック（`min`, `regex` 等）は `satisfies()` の前に置く — 手前で
  落ちればリモート呼び出しは発生しません。
- 呼び出しごとにネットワーク往復とトークン課金が発生します。閾値は自分の
  データで調整してください。
- API 失敗時は `safeParse()`/`parse()` から `JudgeException` が投げられます。
  障害時にフォームを止めるかはアプリ側で catch して決めてください。
- 別バックエンドは `Judge::probability(string $condition, mixed $state): float` を実装。

## 多言語化 (i18n)

依存ゼロのトランスレータ、ファイルベースのカタログ、自動ロケール解決、
そしてフレームワーク標準メッセージのローカライズを提供します。**設定で
オプトイン**で、i18n 関連の環境変数を一切設定しなければ単一ロケール
（英語）のままコスト無しで動き、フレームワークの全文字列は i18n 導入前と
バイト単位で同一です。

### 設定

```
APP_LOCALE=en            # デフォルト / アクティブロケール（既定: en）
APP_LOCALES=en,ja        # サポートロケール（既定: APP_LOCALE のみ）
LOCALE_COOKIE=locale     # Cookie ソースの Cookie 名（既定: locale）
LOCALE_PATH_PREFIX=true  # /{locale}/... ルーティングの opt-out（既定: true）
```

`Translator` と `LocaleResolver` は常にコンテナへ登録されます（autowire・
public）。ただしロケールの*切り替え*（Cookie / `Accept-Language` /
パスプレフィックス解決）が実際に作用するのは **`APP_LOCALES` に 2 つ以上**
ロケールを並べたときだけです。未設定（または単一ロケール）の場合は
全リクエストが `APP_LOCALE` に解決され、**パスの書き換えは一切起きません**
— `/en/*` のルートは i18n 導入前とまったく同じに動きます。
`LOCALE_PATH_PREFIX=false` は複数ロケールアプリで `/{locale}/...`
ルーティングを*無効化*するだけ（Cookie / `Accept-Language` は有効のまま）で、
単一ロケールアプリでプレフィックスルーティングを有効化することはできません
（区別すべきものが無いため）。

`APP_LOCALE` はデフォルトの*アクティブ*ロケールであり、フレームワークの
フォールバックではありません。組み込みの `relayer.*` メッセージは常に
**英語**（同梱の完全なカタログ）にフォールバックするため、フレームワーク
文字列で未翻訳キーがそのまま露出することはありません。

### ロケール解決の優先順位

リクエストごとに `LocaleResolver` が以下の優先順（上が最優先）でロケールを
決定します:

1. **URL パスプレフィックス** — 先頭セグメントがサポートロケールのとき
   `/{locale}/...`。ルーターがマッチするパスを書き換える唯一のソースで、
   `/ja/about` と `/about` は同じ `src/Pages/about/page.psx` に到達します。
2. **セッション** — **既にセッションが開始済みのときだけ**参照します。
   ロケール判定のためだけにセッションを開始するとリクエスト毎に
   `Set-Cookie` が出て匿名ページの CDN キャッシュを壊すため、リゾルバは
   それをしません。既にセッションを持つログイン済みフローでは保存済みの
   `_locale` が尊重されます。
3. **Cookie** — `LOCALE_COOKIE`（CDN セーフ、セッション不要）。
   `route.php` のハンドラから `Response::withCookie()` で設定します。例:
   `->withCookie('locale', 'ja', ['expires' => new DateTimeImmutable('+1 year')])`。
4. **`Accept-Language`** — サポートリストに対し q 値でネゴシエート。
5. **デフォルト** — `APP_LOCALE`。

照合はプライマリサブタグ単位（`ja-JP` はサポートされた `ja` に一致）で、
解決値は `APP_LOCALES` の正規表記です。決定したロケールは
`<html lang="…">` にも反映され、`$request->locale()` で取得できます。

> **defer フラグメントとパスプレフィックスルーティング。** `<X defer />`
> のサブリクエストは `/{locale}` を含まないルート絶対の `/_defer/{name}`
> URL で取得されます（Rosanna がルートに固定するため）。よって親ページの
> パスプレフィックスは伝わらず、フラグメントのロケールは URL パスでは
> なく Cookie / `Accept-Language` / デフォルトから解決されます。
> `/{locale}/…` プレフィックスだけでロケールを切り替えていて defer
> フラグメントも同じ言語にしたい場合は、`LOCALE_COOKIE` も設定して
> ください（または `Accept-Language` に委ねる）。Cookie は CDN セーフで、
> このケースの想定キャリアです。

### 自分のコンテンツを翻訳する

`<projectRoot>/translations/{locale}.php` に PHP カタログを置きます。
フラットでもネストでも可で、フレームワークのカタログにマージ（上書き）
されます:

```php
// translations/ja.php
return [
    'home.title'   => 'ようこそ',
    'cart.items'   => '{count}点|{count}点', // パイプ = 複数形
    'user'         => ['greeting' => 'こんにちは、{name}さん'],
];
```

`Translator` は任意のページ・レイアウト・サービスに注入できます:

```php
use Polidog\Relayer\I18n\Translator;

return static fn (Translator $t) => h('h1', [], $t->trans('home.title'));
// プレースホルダ:  $t->trans('user.greeting', ['name' => $name])
// 複数形:          $t->transChoice('cart.items', $count)
```

`transChoice()` は `one|other` のパイプ区切りメッセージから簡易 CLDR
ルール（英語型 one/other、日本語・中国語・韓国語などは単一形）で形を
選びます。未知のキーはキー自身（プレースホルダ置換後）にフォールバック
します — 見えるが致命的にはなりません。

### フレームワーク標準メッセージのローカライズ

バリデーションメッセージと HTTP エラーの理由句（HTML エラーページ、および
API ルートの JSON `{"error": …}` ボディ）は、同じカタログの `relayer.*`
名前空間で解決され、`en` と `ja` を同梱しています。バリデーションスキーマ
はコンテナ外で構築されるため、AppRouter がリクエスト毎に設定する
プロセス全体のアンビエント保持器（`Polidog\Relayer\I18n\Translators`）
経由で現在のトランスレータに到達します。`refine()` / `required('…')` に
渡した独自メッセージは常にそのまま透過されます。CLI 出力（`relayer …`）は
現時点では英語のみです。

## ロガー

[Monolog](https://github.com/Seldaek/monolog) を実装に使った PSR-3
ロガーです。アプリは標準の `Psr\Log\LoggerInterface` に依存するため、
PSR-3 でログを出すサードパーティライブラリと同じ束縛を共有できます。

### 有効化

ロガーは **常に登録されます**。`HttpClient` と同様、必須設定がないため
どのページ／コンポーネントからでも `Psr\Log\LoggerInterface` を依存と
して受け取れ、追加設定は不要です。任意の環境変数が2つあります:

```
LOG_LEVEL=info     # しきい値。PSR-3 の8レベルのいずれか。既定 dev=debug, prod=info
LOG_FILE=/var/log/app.log   # 出力先パス。既定 php://stderr
```

未設定ならログは **STDERR** に出ます（12-factor: `docker logs`・
journald・プラットフォームのログドレインが回収）。ファイルに出したい
デプロイだけ `LOG_FILE` を設定します——ディレクトリ作成・`.gitignore`・
ローテーションはその場合あなたの管理範囲です。

### 使い方

ページ／コンポーネントのコンストラクタで `Psr\Log\LoggerInterface` を
受け取ります:

```php
use Psr\Log\LoggerInterface;

final class CheckoutPage extends PageComponent
{
    public function __construct(private readonly LoggerInterface $log) {}

    public function render(): string
    {
        $this->log->info('checkout started for {user}', ['user' => $userId]);
        // ...
    }
}
```

`{placeholder}` 補間（PSR-3 §1.2）は出力に適用されます。慣例の
`['exception' => $e]` コンテキストキーは Monolog が整形します。

### 自動で得られるもの

- **Profiler**（dev）— 各エントリはプロファイラのタイムラインに
  `log` イベント（ラベルはレベル）として写され、補間済みメッセージと
  **秘匿化した**コンテキストのコピーを持ちます。`pass`/`pwd`/`secret`/
  `token`/`api_key`/`auth` を含むキーの値はマスクされ、`Throwable` は
  `Class: message` に短縮されます（プロファイルは `var/cache/profiler/`
  配下の素の JSON——`TraceableDatabase` がバインド値を伏せるのと同じ
  方針）。この秘匿化は**プロファイラ側だけ**で、実際の Monolog 出力に
  はアプリが選んだ元のコンテキストがそのまま渡ります。本番では別名は
  デコレータ無しで直接 Monolog を指すのでオーバーヘッドはありません。

## プロファイラ

dev 限定のリクエストプロファイラです。各リクエストを `Profile`（URL・
メソッド・ステータス・イベント列）として記録し、`/_profiler` の Web
ビューで確認できます。**本番ではゼロコスト** — ユーザーコードは環境を
気にせず `Profiler` 依存を受け取れます。

### 仕組み

`Profiler::class` は常に DI にバインドされます:

- **prod**（`APP_ENV` が dev/development 以外）→ `NullProfiler`。全メソッド
  no-op で、`if profiler enabled` 分岐なしに呼び出せます。
- **dev**（`APP_ENV=dev`）→ `RecordingProfiler`。イベントは `Profile` に
  溜まり、リクエスト終了時に `FileProfilerStorage` が
  `<projectRoot>/var/cache/profiler` へ JSON 永続化します。

dev では Traceable デコレータ群が AppRouter / Database / EtagStore /
SessionStorage / Authenticator をラップし、`db.query`・`cache.etag_*`・
`session.*` などのスパンを自動でプロファイルへ流します。描画中に Rosanna が出す notice
（属性を捨てたときなど）は `rosanna.notice` / `rosanna.warning` として記録し、そのあと
元のエラーハンドラに渡します。`<X defer />`
によるサブリクエストは `parentToken` で親リクエストに紐づきます。

### Web ビュー

`AppRouter` は通常ディスパッチの **前に** `/_profiler` を横取りします
（`ProfilerStorage` が `setProfiler()` で wire されているとき＝ dev のみ） —
プロファイラ自身はプロファイルされません:

| URL                  | 内容                                                |
| -------------------- | --------------------------------------------------- |
| `/_profiler`         | 直近のリクエスト一覧（defer は親行に折り畳み）       |
| `/_profiler/<token>` | 1 リクエストの詳細（イベント時系列・サブリクエスト） |

純粋な HTML のみ（JS も外部 CSS もなし）でオフラインでも動きます。

### コードから計測する

ページやサービスのコンストラクタで `Profiler` を受け取れます:

```php
use Polidog\Relayer\Profiler\Profiler;

public function __construct(private readonly Profiler $profiler) {}

// 一発イベント
$this->profiler->collect('app', 'cache warmed', ['keys' => 12]);

// 計時スパン（stop() で確定）
$span = $this->profiler->start('app', 'heavy compute');
$result = $this->compute();
$span->stop(['rows' => \count($result)]);

// 呼び出しを計時してスパンを自動確定（戻り値をそのまま返す。例外時は
// error ペイロードを記録して再送出）
$user = $this->profiler->measure('lib', 'sdk.fetchUser',
    fn () => $this->thirdPartySdk->fetchUser($id));
```

`NullProfiler` でも同じ呼び出しがそのまま no-op になるため、環境による
分岐は不要です。

### 自前ライブラリをトレースする

サードパーティ SDK や内部サービスをプロファイラのタイムラインに出したい
ときは、**呼び出し箇所を `measure()` で包む** — これが機能の全てです。
記録するのは `collector`/`label`/所要時間 **だけ** で、引数や戻り値は
記録しません。汎用ラッパーはどの引数がパスワードやトークンか判別できない
ため、明示的に渡されたもの以外は何も記録しない設計です。ペイロードが要る
場合は `start()` + `stop()` を使い、安全な値だけを渡してください。

同じ依存を多数の箇所から呼び、毎回 `measure()` を書かずに全呼び出しを
トレースしたい場合は、薄いデコレータ（フレームワーク本体の `Traceable*`
と同じパターン）を書き、`AppConfigurator` から **dev のときだけ** 差し
替えます:

```php
final class TraceableWeatherApi implements WeatherApi
{
    public function __construct(
        private readonly WeatherApi $inner,
        private readonly Profiler $profiler,
    ) {}

    public function forecast(string $city): Forecast
    {
        // label/ペイロードは意図的に選ぶ — 実クライアントが受け取り得る
        // API キーではなく city を記録する。
        return $this->profiler->measure('lib', 'weather.forecast',
            fn () => $this->inner->forecast($city));
    }
}

// config: AppConfigurator::configure()
if ($_ENV['APP_ENV'] === 'dev') {
    $container->register(TraceableWeatherApi::class)
        ->setArguments([new Reference(HttpWeatherApi::class), new Reference(Profiler::class)])
        ->setPublic(true);
    $container->setAlias(WeatherApi::class, TraceableWeatherApi::class)->setPublic(true);
}
```

prod では素の alias のままなので、デコレータとプロファイラのコストは dev
にしか存在しません（`TraceableDatabase` / `TraceableHttpClient` と全く同じ
配線）。redaction は各デコレータの責務（キーではなく city を記録）で、
契約ごとの判断を奪って dev プロファイル JSON に秘匿値を漏らす「全サービス
透過トレース」プロキシは意図的に用意していません。

### 保存済みプロファイルの削除

`vendor/bin/relayer profiler:clear` は `var/cache/profiler` 配下の JSON
プロファイルを削除し、`/_profiler` をまっさらな状態に戻します。削除する
のはストレージが書き出す `*.json` のみで（ディレクトリは次の dev リクエスト
で再生成されます）、キャッシュが無い場合はその旨を表示して成功扱いとする
ため、何度実行しても安全です。

## ソース構成

| Namespace                                              | 役割                                                                |
| ------------------------------------------------------ | ------------------------------------------------------------------- |
| `Polidog\Relayer\Relayer`                    | エントリポイント（env 読込 + DI 構築 + router 配線）                |
| `Polidog\Relayer\AppConfigurator`              | サービス登録の拡張点                                                |
| `Polidog\Relayer\InjectorContainer`            | PSR-11 アダプタ（リフレクション autowire + 304 短絡）               |
| `Polidog\Relayer\Router\AppRouter`             | `src/Pages/` を対象としたファイルベースルーター                       |
| `Polidog\Relayer\Router\Component\*`           | `PageComponent` / `ErrorPageComponent` / `FunctionPage` ほか        |
| `Polidog\Relayer\Router\Layout\*`              | `LayoutComponent` + ネストレイアウトのレンダリング                  |
| `Polidog\Relayer\Router\Document\*`            | HTML ドキュメントラッパ・メタデータ                                 |
| `Polidog\Relayer\Router\Form\*`                | CSRF トークン + フォームアクションのディスパッチ                    |
| `Polidog\Relayer\Router\Routing\*`             | ページスキャナ / ルートテーブル / マッチャ                          |
| `Polidog\Relayer\Db\Database`                  | 最小 SQL コントラクト（既定 `PdoDatabase`・キャッシュ・dev トレース）|
| `Polidog\Relayer\Db\DatabaseException`         | DB 層が送出する単一の例外型                                          |
| `Polidog\Relayer\Http\Client\HttpClient`       | 最小 HTTP コントラクト（既定 `CurlHttpClient`・キャッシュ・dev トレース）|
| `Polidog\Relayer\Http\Client\HttpResponse`     | HTTP クライアントの戻り値（status / headers / body / json()）       |
| `Polidog\Relayer\Http\Client\HttpClientException` | HTTP クライアント層が送出する単一の例外型                         |
| `Polidog\Relayer\Http\Cache`                   | `#[Cache]` アトリビュート                                           |
| `Polidog\Relayer\Http\CachePolicy`             | ヘッダー送出 + 条件付き GET 評価                                    |
| `Polidog\Relayer\Http\EtagStore`               | 差し替え可能な ETag ストレージインターフェース                      |
| `Polidog\Relayer\Http\FileEtagStore`           | ファイルベースのデフォルト `EtagStore` 実装                         |
| `Polidog\Relayer\Auth\Auth`                    | `#[Auth]` アトリビュート                                            |
| `Polidog\Relayer\Auth\Authenticator`           | セッションベースの認証オーケストレータ                              |
| `Polidog\Relayer\Auth\Identity` / `Credentials`| principal とログインハンドシェイクの値オブジェクト                  |
| `Polidog\Relayer\Auth\UserProvider`            | アプリ供給のユーザー検索インターフェース                            |
| `Polidog\Relayer\Auth\PasswordHasher`          | パスワードハッシュ抽象（既定: `NativePasswordHasher`）              |
| `Polidog\Relayer\Auth\SessionStorage`          | セッションストレージ抽象（既定: `NativeSession`）                   |
| `Polidog\Relayer\Validation\Validator`         | Zod 風スキーマビルダのファサード（`safeParse` / `parse`）          |
| `Polidog\Relayer\Validation\Schema`            | スキーマ基底＋各型（string/int/float/bool/enum/array/object）       |
| `Polidog\Relayer\Profiler\Profiler`            | リクエストトレーシングのファサード（dev: 記録 / prod: no-op）       |
| `Polidog\Relayer\Profiler\ProfilerWebView`     | `/_profiler` の dev ビュー（一覧＋詳細）                            |

コンポーネントのランタイムは `polidog/rosanna`（JSX 風の描画と PSX コンパイラ）と
`polidog/rosanna-defer`（遅延描画の断片）です。DI、dotenv、Symfony の YAML config はすべて
`Relayer::boot()` 内で配線されるので、追加でインストールするものは
ありません。

## `polidog/use-php` からの移行

Relayer は `polidog/rosanna` と `polidog/rosanna-defer` の上で動くようになりました。

**`useState` とその上に成り立つ機能は廃止しました。** `useState`、`useFormAction`、
`fc()`、`onClick` / `onChange` / `onInput` / `onSubmit`、`wire:*`、Snapshot ストレージ、
ページの部分更新が対象です。イベント prop を描画すると例外になります。代わりに
サーバアクション（`$ctx->action()`）か React アイランドを使ってください。
`USEPHP_SNAPSHOT_SECRET` は読まれなくなり、`AppRouter::setUsePhp()` は
`setRosanna()` に変わりました。

1. `vendor/bin/relayer upgrade` を実行します。`composer.json` の scripts にある
   アセット publish の設定を置き換え、編集していないスキャフォールドのファイルを
   更新します。
2. `.psx` と PHP の `Polidog\UsePhp\Html\H`、`Polidog\UsePhp\Runtime\Element` などを
   `Polidog\Rosanna\…` に変更します。
3. `fc(fn, defer: new Defer(...))` を `deferred(fn, new Defer(...))` に置き換えます。
   `Defer` は `Polidog\Rosanna\Defer\Defer`、関数は
   `Polidog\Rosanna\Defer\deferred` です。
4. 自前の JS とテンプレートの `window.usePHP` を `window.Rosanna` に、
   `X-UsePHP-Defer` ヘッダーを `X-Rosanna-Defer` に、`data-usephp-*` を
   `data-rosanna-*` に変更します。フォームのフィールドを直接読んでいる場合は、
   `_usephp_action` と `_usephp_csrf` も `_rosanna_action` と `_rosanna_csrf` に
   変更します。
5. プリコンパイルは `vendor/bin/relayer compile` で行います。
   `vendor/bin/usephp compile` はなくなり、`vendor/bin/rosanna compile` は
   Relayer に必要な deferred manifest を書き出しません。

6. コミットする `.env` に `APP_ENV=dev` を書かなくなり、`APP_ENV` のない `.env` は
   本番扱いになりました。`relayer upgrade` は手を入れていない `.env` を書き換えるとき、
   `APP_ENV=dev` を gitignore 対象の `.env.local` に移します。ファイルがなければ作り、
   `APP_ENV` を指定していなければ行を追記し、指定済みなら触りません。手を入れた `.env`
   は内容にかかわらずそのまま残し、`.env.local` も書かないので、`APP_ENV` は自分で
   確かめてください。`relayer init` が `.env.local` を書くのは新規プロジェクトだけです。
   別の環境では `echo APP_ENV=dev >> .env.local` を実行してください。どちらのコマンドも
   先に `.gitignore` が `.env.local` を除外していることを確かめ、確かめられなければ何も
   書きません。`.env.local` が Git で追跡されていると `.gitignore` は効かないため、
   `upgrade` は `.env` と `.env.local` をそのままにして失敗します（`init` はこのファイルを
   作りません）。`git rm --cached .env.local` を実行してコミットし、`relayer upgrade` を
   もう一度実行してください。
7. ページを包んでいた `<div data-rosanna="…">` はなくなりました。この要素に頼る
   CSS や JS を直します。
8. 雛形の `Caddyfile` は実際にリクエストを `public/worker.php` に送るようになりました
   （以前の worker ブロックにはリクエストが届いていませんでした）。手を入れていなければ
   `relayer upgrade` で worker モードが有効になります。これは本番用で、単一バイナリか
   `frankenphp run --config Caddyfile` で使います。開発には
   `php -S 127.0.0.1:8000 -t public` か `docker compose up --build` を使ってください。
   どちらもリクエストごとに起動し直し、このファイルを読みません。worker ではコンテナの
   サービスがリクエストをまたいで生き続けるので、自分のサービスのプロパティに
   リクエストごとの状態を持たせないでください。持たせるものはリクエストの後に
   `RequestLifecycle::onReset()` で消します（名前ごとに 1 つで、同じ名前なら置き換わります）:

   ```php
   use Polidog\Rosanna\Runtime\RequestLifecycle;

   RequestLifecycle::onReset(self::class, function (): void {
       $this->items = [];
   });
   ```

   クラシック（リクエストごと）モードのままにするには、`Caddyfile` から `index` と
   `worker` の行を消してください。

Rosanna は一部の prop を React と違うように描画します。`style` は文字列で渡してください
（`style="color: red"`）。配列は捨てられます。`key` は特別扱いされず、`<li key="1">` は
そのまま出力されます。生 HTML を差し込む手段はなく、`dangerouslySetInnerHTML` もほかの
スカラーでない属性と同じく捨てられます。Rosanna は捨てた属性ごとに `E_USER_NOTICE` を
出し、dev では[プロファイラ](#プロファイラ)が `rosanna` イベントとして記録します。

フィールド名とセッションのキーが変わるので、旧バージョンが描画したフォームは
デプロイの時点で動かなくなります。古い HTML や `usephp.js` が配信されないよう、
デプロイ時に CDN のキャッシュを消してください。

## テスト実行

```bash
vendor/bin/phpunit
```

## ライセンス

MIT
