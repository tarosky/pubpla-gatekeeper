# PubPla Gatekeeper - プロジェクトガイド

権限の強いアカウントを守る、アカウント・認証セキュリティのプラグイン。全体の方針とタスクは Epic #10 を参照。

環境構築・テスト・REST API の仕様・トラブルシューティングは Development.md にある（人間の開発者向け）。

@../Development.md

## 設計の約束事

コードを読むだけでは分からない前提。変えるときは Issue で議論してから。

- **権限の段階（T0〜T4）で強さを変える**：ロール名ではなく、実際に持っている権限で判定する。カスタムロールや `DISALLOW_FILE_MODS` で権限を削った環境にも対応するため（#3）。
- **画面や URL ではなく `authenticate` で強制する**：独自のログインフォーム、XML-RPC、REST API からのログインも同じ扱いになるように。`login_form` などの画面のフックだけに頼らない。
- **機能ごとにオン・オフできる**：Basic 認証の有無や、会員サイトかどうかで、必要な機能が違う。ただし #4 の action ガードのように、正規の操作を一切壊さない防御は常に有効にする。既定値は `PubPla_Gatekeeper_Settings::defaults()` の1か所で決める。
- **総合セキュリティプラグインにしない**：ほかのセキュリティプラグインと共存できる範囲に絞る。2FA そのものは Two Factor プラグインに任せ、こちらは強制だけを行う。
- **外部サービスが落ちたら通す（fail open）**：Have I Been Pwned などに届かないときは、チェックを飛ばす。利用者を締め出さない。
- **マルチサイトはネットワーク有効化専用**（`Network: true`）：ユーザーとログインはネットワークで共有されるので、一部のサイトだけで守っても、別のサイトから迂回できる。サイトごとに変えたい挙動は、有効化の単位ではなく設定で扱う。
- **投稿パスワードの Cookie はコアと互換に保つ**：`wp-postpass_{COOKIEHASH}` の値は、コアの `post_password_required()` がそのまま検証する。コアが方式を変えたら、`tests/TestPostPasswordRest.php` が落ちて分かるようにしてある。
- **公開されていない投稿の存在を漏らさない**：REST のエンドポイントは、下書き・非公開の投稿を「存在しない」と同じ応答にする。

## コーディング規約

- WordPress Coding Standards、PHPStan Level 5（baseline を増やさない）。
- クラスは `PubPla_Gatekeeper_` で始め、`includes/class-*.php` に置く（オートロードなし。`PubPla_Gatekeeper::load_dependencies()` で読み込む）。
- テキストドメインは `pubpla-gatekeeper`。画面・メール・REST・JS に出る文字列は英語で書き、翻訳関数を通す（翻訳は .org 公開後に GlotPress で管理する）。JS は `@deps` に `wp-i18n` を入れて `wp.i18n.__()` を使う。WP-CLI のメッセージは英語のままで翻訳しない。
- 対応バージョンは `composer.json`、Node は `.node-version`、CI のマトリックスは `.github/workflows/test.yml` を正とし、ここには書かない。

## テストの注意

- `npm test` は wp-env の中で動くので、プラグインは `wp-content/plugins/pubpla-gatekeeper` にある。CI はリポジトリを置いた場所から直接動かすので、`WP_PLUGIN_DIR` を前提にした関数（`is_network_only_plugin()` など）はテストで使わない。ファイルの場所に依存するテストは、CI の結果まで確認する。
- `$_GET` / `$_POST` / `$_REQUEST` を書き換えるテストは、`tear_down()` で元に戻す。
- wp-env の `.htaccess` を書き換えて動作を確認したら、元に戻す。
