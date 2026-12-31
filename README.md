# Storyteller

世界設定から小説本文まで、AIと相談しながら組み立てる非公開の執筆ワークスペースです。

- 複数の小説を作成・切り替え。左から右へ進むタイムラインに、世界設定・周辺環境・登場人物・描写の4レーンを並べて整理します。時点には任意の時間ラベルを付け、左右に並べ替えられます。
- AIの提案は確認後にそのまま、または編集して反映できます。小説ごとの設定で自動反映にも切り替えられます。AIは新規追加と既存項目の更新のみ可能です。
- レーンの「＋」でノードを追加し、選択したノードを下のエディタで編集・移動できます。AIは選択したノードの推敲を補助できます。本文プレビューとUTF-8のTXTは、描写だけを時点の左から右、同じ時点では上から下の順に連結します。
- OpenRouterのAPIキーを暗号化して保存し、主モデル・代替モデルを設定できます。利用履歴には実モデル、トークン数とOpenRouterが返した費用を記録します。

## ローカル（Windows / XAMPP）

PHP 8.2以上と `pdo_sqlite`、`curl`、`openssl`、`mbstring` が必要です。Composerは不要です。

プロジェクトのルートで、Git Bashから管理者を初期登録します。パスワードはシェル履歴やプロセス引数に渡さないでください。

```bash
read -rsp '管理者パスワード（12–72バイト）: ' ADMIN_PASSWORD; printf '\n'
printf '%s\n' "$ADMIN_PASSWORD" | /c/xampp/php/php.exe bin/storyteller.php create-admin admin
unset ADMIN_PASSWORD
/c/xampp/php/php.exe -S 127.0.0.1:8080 -t public
```

<http://127.0.0.1:8080/> にアクセスし、登録した管理者でログインします。XAMPP Apacheで使う場合は、Apache 2.4で `.htaccess` の `Require` (`AllowOverride AuthConfig`) が有効であることを確認し、`http://localhost/storyteller/public/` を開きます。本番環境にはリポジトリ全体を公開せず、必ず後述の分離構成にします。

「OpenRouter 設定」でAPIキーを登録し、[OpenRouterの公開カタログ](https://openrouter.ai/models)から主モデルと、任意で代替モデルを選びます。モデル名・ID・提供元で検索し、提供元、入力単価、出力単価で並べ替えられます。カタログの取得にAPIキーは使わず、取得失敗時にも保存済みのモデルは保持されます。チャット送信時は対象の小説の設定・本文と、直近の会話をOpenRouterに送信します。ネットワークに送信したくない情報は入力しないでください。

```bash
/c/xampp/php/php.exe tests/run.php
/c/xampp/php/php.exe tests/migrate-timeline.php
/c/xampp/php/php.exe -d extension=zip tests/update.php
```

## さくらのレンタルサーバー（PHP 8.3）

本番URLは <https://kyosserver.sakura.ne.jp/storyteller/> です。非公開の `~/storyteller` と公開用の `~/www/storyteller` を分けます。公開側には起動用の `index.php` と、生成される `bootstrap-path.php` のみを置きます。サーバーのPHP（Web/CLI）は 8.3 系とし、Webのワンクリック更新には `zip` 拡張も有効にしてください。SSH接続情報と正しいホスト鍵は事前にWSL側で設定します。

`main` にコミットした版をGitHubへプッシュした後、WSL Bashで以下を実行します。

```bash
# 必要な場合のみ: export STORYTELLER_REMOTE_PHP='/path/to/php'
bash /mnt/c/xampp/htdocs/storyteller/upload-to-server.sh
```

既定の接続先は `kyosserver@kyosserver.sakura.ne.jp:22`、非公開側は `/home/kyosserver/storyteller`、公開側は `/home/kyosserver/www/storyteller` です。別の環境では `STORYTELLER_SSH_TARGET`、`STORYTELLER_REMOTE_APP`、`STORYTELLER_REMOTE_PUBLIC`、`STORYTELLER_SSH_PORT` で上書きできます。非公開側はどのドメインの公開ディレクトリの配下にも置かないでください。スクリプトはSSHのホスト鍵を検証し、コミット済みのアプリファイルだけをアップロードします。開発環境のSQLite DBや暗号化キーは送信しません。

初回だけ、SSHで非公開ディレクトリへ移動し、`php "releases/$(cat storage/deployed-commit.txt)/bin/storyteller.php" create-admin admin` を実行します。上のローカル例と同様に `read -rs` と `printf` でパスワードを標準入力から渡します。OpenRouterのAPIキーは、本番URLでログインして設定画面から登録します。

### ワンクリック更新

ログイン後、「OpenRouter 設定」の「アプリのアップデート」に現在のコミットと、公開リポジトリ `towakey/storyteller` の `main` の最新コミットが表示されます。「最新情報を確認」で再取得し、差分があれば「最新バージョンに更新」を押します。GitHubトークンは不要です。更新直前にも `main` を確認するため、画面表示後に別のコミットが公開された場合は確認からやり直します。

アプリ本体と静的ファイルを非公開の `releases/<コミットSHA>/` に揃えたあと、`storage/deployed-commit.txt` だけを原子的に切り替えます。過去のリリースは自動で削除しません。公開側の起動ファイルやデプロイ構成自体を変更するときは、SSH経由のアップロードを行ってください。

`storage/storyteller.sqlite` が本文・チャット・ログイン・設定の実データ、`storage/app.key` がAPIキーの暗号化キーです。両方を非公開のまま安全にバックアップしてください。SQLiteのオンラインバックアップ機能を使用するか、書き込みを止めてからコピーします。暗号化キーを失った場合は、OpenRouterのAPIキーを再登録してください。

従来のデータベースを開くと、既存の描写ごとに、従来の並び順で時点を作成します。世界設定・周辺環境・登場人物は最初の時点に配置します。描写がない小説にも時点を1つ作成します。これまでの本文・チャット履歴・APIキー設定はそのままです。