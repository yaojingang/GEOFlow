# GEOFlow 3.3.1

> Languages: [简体中文](../../README.md) | [English](README_en.md) | [日本語](README_ja.md) | [Español](README_es.md) | [Русский](README_ru.md) | [Português (BR)](README_pt_BR.md)

## 60秒でわかるGEOFlow

信頼できるナレッジからAIコンテンツ制作、品質チェック、人によるレビュー、複数サイトへの配信まで、GEOFlowの運用フローを紹介します。

https://github.com/user-attachments/assets/8dbbf34e-e9c1-4139-977a-8e78394e34d9

*中国語の紹介動画 · 60秒*

---

> 企業サイト向けのオープンソースGEO運用プラットフォーム

GEOFlowは、企業ナレッジの取り込み、AIによる記事・特集の制作、画像選択、品質検査、人によるレビュー、複数サイトへの配信、AI可視性分析を一つの運用フローにつなぎます。ブランド、グロース、コンテンツの各チームは、企業サイト、GEOチャンネル、業界情報サイト、社内運用基盤を構築し、情報源、コンテンツの版、公開結果、運用データを同じ管理画面で扱えます。

[クイックスタート](#クイックスタート) · [画面プレビュー](#画面プレビュー) · [主要機能](#geoflow-331の主要機能) · [デプロイガイド](../deployment/DEPLOYMENT.md) · [変更履歴](../CHANGELOG_en.md) · [公式サイト](https://www.geoflow.me)

[![Source version](https://img.shields.io/badge/source-3.3.1-2563eb)](../../version.json)
[![Latest release](https://img.shields.io/github/v/release/yaojingang/GEOFlow?display_name=tag)](https://github.com/yaojingang/GEOFlow/releases/latest)
[![PHP](https://img.shields.io/badge/PHP-8.3%2B-777bb4)](https://www.php.net/)
[![CI](https://github.com/yaojingang/GEOFlow/actions/workflows/ci.yml/badge.svg)](https://github.com/yaojingang/GEOFlow/actions/workflows/ci.yml)
[![License](https://img.shields.io/badge/License-AGPL--3.0-blue.svg)](../../LICENSE)
[![GitHub stars](https://img.shields.io/github/stars/yaojingang/GEOFlow?style=social)](https://github.com/yaojingang/GEOFlow/stargazers)

> **バージョンについて：** 現在のソース版は安定版 `3.3.1` です。正確なバージョンは [`version.json`](../../version.json)、配布パッケージとアップグレード手順は [GitHub Releases](https://github.com/yaojingang/GEOFlow/releases) を参照してください。`main` には継続して更新が入るため、デプロイ時はリリースタグまたはレビュー済みコミットに固定してください。

---

## GEOFlowが解決する課題

企業のGEO運用には、ブランドナレッジ、モデル設定、コンテンツ制作、品質確認、サイト実装、チャンネル配信、効果分析が必要です。これらが別々のツールに分かれると、資料の出所、レビュー判断、公開結果の対応関係を追いにくくなります。

GEOFlowは一つの管理画面で運用フローを管理します。

```mermaid
flowchart LR
    A[信頼できるナレッジと素材] --> B[AIコンテンツ制作]
    B --> C[AI品質ゲート]
    C --> D[人によるレビュー]
    D --> E1[企業サイト]
    D --> E2[ホストサイトと配信チャンネル]
    D --> E3[手動投稿とChrome連携]
    E1 --> F[アクセスとAI可視性の分析]
    E2 --> F
    E3 --> F
    F -. 運用フィードバック .-> A
```

ナレッジの出所、タスク設定、モデル呼び出し、品質判定の根拠、手動承認、公開状態、チャンネルログを記録し、チームがコンテンツ資産を継続的に見直せるようにします。

---

## 画面プレビュー

<table>
  <tr>
    <td width="50%"><img src="../../resources/knowledge/ai-workspace/media/01-ai-workspace-start.webp" alt="GEOFlow Admin UI V3画像付きヘルプワークスペース" /><br /><sub>画像付きヘルプワークスペース</sub></td>
    <td width="50%"><img src="../../resources/knowledge/ai-workspace/media/03-analytics-overview.webp" alt="GEOFlow Admin UI V3分析概要" /><br /><sub>分析概要</sub></td>
  </tr>
  <tr>
    <td width="50%"><img src="../../resources/knowledge/ai-workspace/media/05-task-list.webp" alt="GEOFlow Admin UI V3タスク管理" /><br /><sub>タスク管理</sub></td>
    <td width="50%"><img src="../../resources/knowledge/ai-workspace/media/10-article-quality.webp" alt="GEOFlow Admin UI V3記事AI品質検査" /><br /><sub>記事AI品質検査</sub></td>
  </tr>
  <tr>
    <td width="50%"><img src="../../resources/knowledge/ai-workspace/media/19-hosted-sites.webp" alt="GEOFlow Admin UI V3ホスト型チャンネルサイト" /><br /><sub>ホスト型チャンネルサイト</sub></td>
    <td width="50%"><img src="../../resources/knowledge/ai-workspace/media/20-manual-publication.webp" alt="GEOFlow Admin UI V3手動投稿ワークスペース" /><br /><sub>手動投稿ワークスペース</sub></td>
  </tr>
</table>

これらは3.0に組み込まれた匿名化済みヘルプ素材です。ナレッジ支援、タスク実行、品質検査、ホストサイト、手動投稿、分析の主要フローを確認できます。

---

## GEOFlow 3.3.1の主要機能

| 機能 | 現在の運用方法 |
|------|----------------|
| ナレッジとコンテンツ制作 | TXT、Markdown、DOCX、PDF、PPTXを取り込み、ナレッジ、タイトル、キーワード、画像、著者、プロンプト、モデルを管理し、ベクトル検索、画像選択、プロンプトのリアルタイムテストを利用できます。 |
| AI品質ゲート | 根拠、データ、引用、広告ルール、公開文脈を検査し、スコア、原文位置、修正案、履歴を保存します。自動最適化、スコアによる承認、人によるレビューに対応します。 |
| 特集と継続的な更新 | 既存記事を特集にまとめ、AI生成、記事のグループ化、レビュー、公開、定期更新を行えます。カード、読書ガイド、時系列の三つのレイアウトを提供します。 |
| レビューと運用連携 | 下書き、公開、ごみ箱、一括出力を管理します。Toutiao、Sohu、NetEaseのウェブ配信は手動作業票となり、Chromeアシスタントで取得して公開結果を返します。 |
| 企業サイトと複数サイト配信 | SEOメタデータ、Open Graph、Schema、発見用ファイル、正規URLを出力し、テーマパッケージ、短い動画、ホストサイト、GEOFlow Agent、WordPress REST、汎用HTTP APIに対応します。 |
| リンクプールと推薦 | 主サイトと自社ホストサイト向けに内部リンクと健全性確認済みの外部リンクを管理し、カテゴリ、キーワード、キャンペーンごとに推薦して出力・表示・クリックを計測します。 |
| AI可視性と運用保守 | キーワードのサンプル、特集、情報源、競合、ワードクラウド、アクセス、AIクローラーを分析します。Updaterが署名付き更新、完全バックアップ、環境検証、復元を担当します。 |
| チームと開発者向け機能 | Admin UI V3 は 6 言語、レスポンシブ表示、PWA、画像付きヘルプに対応します。API v1、CLI、Agent Skillから既存のコンテンツ操作、リモートテーマ下書き、署名付きプレビューを利用できます。 |

### 3.3.1 に含まれる最近の更新

- セキュリティ強化：都市別サブサイト、タスク、AI Butler のプロジェクト分離と、ログイン、トークン、配信先サイトのパッケージ、ワンクリックデプロイの保護を強化しました。すべてのサイトで更新を推奨します。
- タスクのスケジューリング：予約公開と記事生成を別々の経路で実行し、生成の同時実行数を枠で制御します。プロバイダーのレート制限中は再試行回数を消費せずに待機します。
- 品質検査から公開までの流れ：編集画面に公開の進捗と次の操作を表示し、権限に応じた手動許可に対応しました。公開禁止と判定された記事を許可できるのはスーパー管理者だけです。
- 4階層ロール権限とプロジェクト管理（SaaS V1）：スーパー管理者・管理者・スタッフ・クライアントの4ロール、プロジェクト管理センターと全体切替、ホストサイトの排他的紐付け、クライアント即時作成、分析・リード・記事・タスク・特集のプロジェクト単位分離を追加しました。
- 都市別サブサイトと下書き専用タスク：都市ごとのサブサイト管理とフロント配信、公開前にレビューできる下書き専用生成モードを追加しました。
- AIワークスペースへの DeepSeek Harness Agent 統合：独立した Harness ランタイム、HMAC 署名通信、マルチターンツール実行、セッション永続化、添付ファイル、保護操作の確認フローを追加しました。
- サイトテーマの 3.x 共通互換：テーマパッケージは引き続き `3.*` を既定とし、4.0 以上のメジャーアップデートを除き 3.x 全系列でアップロード互換性を維持します。
- 管理画面・安定性・依存関係セキュリティ：ドロップダウン余白の統一と更新通知の修正、本文生成タイムアウトの 600 秒化、GLM Preview の思考予算と診断ログ、品質スケジュール修正、および Composer・npm（`dompurify`）のセキュリティ更新を実施しました。

- 特集とAI特集タスクで記事のグループ化、並べ替え、一括作成、レビュー、公開、定期更新を行い、ホーム、ナビゲーション、記事からのリンク、Sitemapに接続できます。
- リンクプールに取り込み前の検証、推薦キャンペーン、サイト設定、テーマ適応とロールバック、出力・読者表示・クリックの計測を追加しました。
- プロンプトのリアルタイムテストは未保存の下書きをナレッジと選題に組み合わせ、生成文のストリーミング、実行停止、AI診断の原文位置表示に対応します。
- ナレッジベースと企業ナレッジでTXT、Markdown、DOCXに加えてPDFとPPTXからテキストを抽出できます。スキャンや画像のみの文書には事前のOCRが必要です。
- 画像ライブラリの備考とタグを使って記事画像を選び、タスクの枚数上限を適用し、モデルが選ばなかった場合は一定間隔で挿入します。
- Toutiao、Sohu、NetEaseは手動作業票、Chromeアシスタント、結果の記録で配信し、最終公開は担当者が確認します。
- AI可視性に特集分類、情報源と競合の根拠、ワードクラウドの整理、過去 7 日間の成功サンプル表示と手動再取得を追加しました。
- テーマライブラリに厳選・自作・アーカイブの区分と検証済みの短い動画を追加し、パッケージは 3.x互換を既定として最低バージョンと機能依存を確認します。
- 記事の一括操作、スコアによる承認、自動公開、Volcengineのマルチモーダル埋め込みを修正し、ホスト別に有効化する送信プロキシと依存関係のセキュリティ更新を追加しました。

利用方法は[リンクプールとプロンプトテスト](../operations/link-pool-and-prompt-test.md)、[ナレッジ取り込み](../knowledge-import.md)、[手動配信](../distribution/platform-web-assisted-publishing.md)、[AI可視性](../ai-visibility-operations.md)を参照してください。CLIとSkillはそれぞれのプレビュー版を維持し、リモートテーマの公開とロールバックの範囲は[リモート管理](../api/remote-management-preview.md)に記載しています。

詳細は [中国語の変更履歴](../CHANGELOG.md) と [英語の変更履歴](../CHANGELOG_en.md) を参照してください。

---

## 利用シーン

| シーン | 推奨構成 | 主な機能 |
|--------|----------|----------|
| 企業サイトのGEO運用 | 製品、事例、FAQ、業界知識、ブランドルールを基に継続運用 | 企業ナレッジ、タスク、品質ゲート、サイト公開、分析 |
| 既存サイト内のGEOチャンネル | サブドメインまたは別パスに情報、ナレッジ、ソリューションのチャンネルを開設 | テーマ、カテゴリ、SEO、スケジュール、リードフォーム |
| 業界情報サイト | 一つの業界、テーマ、課題領域で検証可能な長期コンテンツを管理 | RAG、レビュー、引用しやすい出力、sitemap、`llms.txt` |
| 社内コンテンツ運用 | 公開フロントエンドを抑え、ブランド、グロース、コンテンツチームが制作とレビューを管理 | 素材、API、CLI、手動投稿、権限、監査 |
| 複数ブランドと複数サイト | 一つの管理画面から複数サイト、カテゴリ、公開先を管理 | ホストサイト、Agent、WordPress、汎用API、配信ログ |

GEOFlowは、実際の事業資料、明確なレビュー責任者、継続的な運用計画を持つチーム向けです。ナレッジの品質、人の判断、定期的な保守が、ユーザーとAIからの信頼を支えます。

---

## セキュリティとガバナンス

| 範囲 | 境界 |
|------|------|
| コンテンツ品質 | ナレッジ根拠、ルールのバージョン、スコア、手動承認、結果の期限切れを追跡できます。 |
| アカウントと権限 | 機能リンクは権限に従い、機密操作はスーパー管理者が実行します。タスクと手動投稿の状態履歴を保存します。 |
| ブラウザー運用 | Chrome拡張は端末ペアリングと最小権限Tokenを使用し、外部サービスのパスワード、Cookie、OAuth認証情報を保存しません。 |
| 外部リクエスト | URL取り込み、配信、AI、テーマ参照、更新確認に共通の外部通信ポリシーを適用し、プライベートネットワーク、リダイレクト、応答サイズを制限します。 |
| 更新と復元 | Updaterは署名付きパッケージ、ローカルUnix socket、環境検証、完全バックアップ、復元ポイントを使用します。高リスク操作には追加認証が必要です。 |
| 匿名テレメトリー | 初期状態では無効です。有効化しても許可済みフィールドだけを送信し、事業コンテンツ、アカウント、メール、ドメイン、Cookie、秘密情報を除外します。 |

現在のセキュリティゲートとアップグレード手順は [デプロイガイド](../deployment/DEPLOYMENT.md) と対象バージョンのリリースノートを確認してください。

---

## コンポーネントと実行環境

| コンポーネント | 現在のソースバージョンまたは状態 | 説明 |
|----------------|----------------------------------|------|
| GEOFlow Core | `3.3.1` | Laravelアプリ、管理画面、フロントエンド、API、キュー、配信システム |
| GEOFlow CLI | `0.4.0-preview.2` | `bin/geoflow` を同梱し、macOS、Linux、WSLをサポート |
| Chrome運用アシスタント | `0.1.0` | ソースと配布用ファイルは `browser-extension/` と `dist/browser-extension/` に配置 |
| GEOFlow Updater | 独立コンポーネント | 対象リリースと明示的に互換性がある署名版を使用。詳細は [geoflow-updater](https://github.com/yaojingang/geoflow-updater) を参照 |
| 配信先Agent | チャンネルごとに生成 | ホーム、記事、静的アセット、Schema、sitemap、`llms.txt` を含む設定済みPHPパッケージを生成 |

実行要件：

| コンポーネント | 要件 |
|----------------|------|
| PHP | 8.3以上。DockerではPHP 8.4を利用可能 |
| データベース | PostgreSQL。pgvectorイメージまたは互換拡張を推奨 |
| Redis | キュー、キャッシュ、実行状態に使用 |
| Node.js | フロントエンドのビルドに使用。CIはNode.js 22 |
| コンテナ | Docker Compose。本番環境はNginxとphp-fpm |

---

## クイックスタート

### Dockerで開発と評価

```bash
git clone https://github.com/yaojingang/GEOFlow.git
cd GEOFlow
cp .env.example .env
docker compose build
docker compose up -d --remove-orphans
```

- フロントエンド： `http://localhost:18080`
- 管理画面： `http://localhost:18080/geo_admin/login`
- ポートは `APP_PORT`、管理画面のプレフィックスは `ADMIN_BASE_PATH` で変更できます。
- 初回起動時は `init` サービスがマイグレーションと空データベースの初期化を行います。

開発用管理者設定は [デプロイガイド](../deployment/DEPLOYMENT.md) に記載しています。本番環境では管理者パスワード、HTTPS、Cookieの安全設定、リバースプロキシを明示的に設定してください。

### Docker本番環境

本番環境では `docker-compose.prod.yml` とNginx、php-fpmを使用します。デプロイ前に `.env.prod`、データベースのバックアップ、HTTPS、永続化ディレクトリ、プロセス管理を準備してください。

```bash
cp .env.prod.example .env.prod

docker compose --env-file .env.prod -f docker-compose.prod.yml build
docker compose --env-file .env.prod -f docker-compose.prod.yml up -d postgres redis
docker compose --env-file .env.prod -f docker-compose.prod.yml up -d init
docker compose --env-file .env.prod -f docker-compose.prod.yml up -d --wait ai-quality-deadlines-queue
docker compose --env-file .env.prod -f docker-compose.prod.yml up -d app web queue ai-quality-queue ai-quality-backfill-queue ai-quality-deadlines-queue ai-optimization-queue knowledge-queue scheduler reverb generation-queue
```

本番構成、ヘルスチェック、リバースプロキシ、復旧方法は [`docs/deployment/DEPLOYMENT.md`](../deployment/DEPLOYMENT.md) を参照してください。

### 2.xからのアップグレード

データベース、`.env`、アップロード、`storage` をバックアップしてください。古いプロセスを停止して処理を完了させてから、マイグレーション、フロントエンドの再ビルド、サービスの再起動を行います。初期の2.xから更新する場合は、管理対象画像のreadinessチェックとセキュリティ監査も必要です。ホストサイトは、ワイルドカードDNS、ワイルドカードTLS、信頼済みプロキシ、Nginxの設定後に有効化してください。

既存環境は [安全な停止とマイグレーション手順](../deployment/DEPLOYMENT.md) に従ってください。`git pull` の直後にコンテナを再構築する運用は避けてください。正確なコマンドとコンポーネント互換性は対象のGitHub Releaseに従います。

---

## 開発者向け入口

### GEOFlow CLI

`bin/geoflow` はAPI v1を通じてカタログ、タスク、実行履歴、素材、記事を管理します。安全な設定、ログイン、JSONファイルまたはstdin、削除確認、構造化エラーに対応します。

[CLI中国語ガイド](../GEOFLOW_CLI.md) | [CLI英語ガイド](../GEOFLOW_CLI_en.md)

### GEOFlow Agent Skill

リポジトリには [GEOFlow Agent Skill](../../.agents/skills/geoflow/) が含まれています。Laravel開発、管理画面の運用、公開フロントエンド、テーマパッケージ、チャンネルサイト、旧版移行を扱います。Agent Skills対応ツールはリポジトリから検出でき、Codexでは `$geoflow` で呼び出せます。

インストールとロールバックは [Skill README](../../.agents/skills/geoflow/README.md) を参照してください。

### 開発とテスト

```bash
composer install
npm ci
npm run build
composer test
npm run test:analytics
vendor/bin/pint --test
```

変更を送る前に [コントリビューションガイド](../../CONTRIBUTING.md) を確認してください。

---

## オープンソースと商用ライセンス

現在のGEOFlowは [GNU Affero General Public License v3.0](../../LICENSE) で提供されます。Apache-2.0で公開済みの旧バージョンには元のライセンスが引き続き適用されます。旧ライセンス本文は [`docs/licenses/Apache-2.0.txt`](../licenses/Apache-2.0.txt) に保存されています。

**個人・企業ともにGEOFlowのオープンソース版をライセンス料なしで利用でき、商用利用も可能です。** AGPL-3.0を遵守する限り、以下の利用場面で別途GEOFlowの商用ライセンスを購入する必要はありません。社内利用、顧客へのサービス提供、サービス料金の請求だけを理由に商用ライセンスの購入が必要になることはありません。

| 利用場面 | ライセンス上の条件 |
|----------|--------------------|
| 個人学習、研究、教育、機能評価、テスト | 無料で利用、デプロイ、変更できます |
| 社内のナレッジ管理、コンテンツ制作、AI品質検査、チーム作業 | 従業員向けに無料でデプロイできます。営利企業も対象です |
| 自社の企業サイト、ブランドサイト、GEOサブチャネル、業界情報サイトの運営 | 商用運営を含め、無料で利用できます |
| 代理店、制作会社、コンサルタントによる顧客向けコンテンツ制作・運用代行 | 無料で利用でき、制作、コンサルティング、運用サービスの料金を請求できます |
| 顧客向けの導入、研修、保守、カスタム開発の納品 | 無料で利用でき、サービス料金を請求できます。ソフトウェアのコピーを引き渡す場合は、AGPLの配布・ソースコード提供に関する適用条件を遵守してください |
| GEOFlowを使ったホスティングやオンラインサービス（SaaS）の提供 | 無料で利用でき、サービスを有料で提供できます。変更版をネットワーク経由で提供する場合、対話するユーザーに完全な対応ソースコードを無料で取得する手段を提供してください |
| カスタム開発、再配布、AGPLを遵守するブランド変更やOEM納品 | 無料で利用できます。必要な表示を保持し、同一ライセンスとソースコード提供に関する適用条件を遵守してください。商標権は別途確認が必要です |
| ソースコード提供などのAGPLの義務に例外が必要な場合。たとえば、該当する義務が適用されてもコードの非公開を求めるホワイトラベル、OEM、プロプライエタリ製品への組み込み | 著作権者に個別の商用ライセンスを申請し、締結した契約に従って利用してください |

利用にあたっての注意点：

- **社内利用にも適用される条件があります。** 変更したGEOFlowを従業員がネットワーク経由で対話的に利用する場合、AGPL第13条に従い、完全な対応ソースコードを無料で取得する手段を目立つ形で提供する必要があります。変更版のネットワークサービスを外部ユーザーに提供する場合も同様です。提供対象者は利用・配布の方法によって決まり、公開GitHubリポジトリへの掲載が一律に求められるわけではありません。受領者がライセンスに基づいて持つ再配布の権利も保持されます。
- **業務データとソフトウェアのソースコードは分けて判断します。** 独立したナレッジベースの資料、顧客データ、生成した記事は、GEOFlowを利用したという理由だけでAGPLに基づく公開が必要になることは通常ありません。出力にライセンス対象のプログラムコードやその他の著作物が含まれる場合は、内容に応じた判断が必要です。
- **無料の対象はソフトウェアのライセンス料です。** サーバー、ドメイン、モデルAPIの呼び出し、外部サービス、別途購入する技術サポートの費用は利用者が負担します。

以上は既存ライセンスの利用場面別の説明であり、新たな例外を追加するものではありません。具体的な権利と義務は [LICENSE](../../LICENSE) に従います。[AGPL第13条](https://www.gnu.org/licenses/agpl-3.0.html#section13) と [プログラムの出力に関するGNUの説明](https://www.gnu.org/licenses/gpl-faq.en.html#WhatCaseIsOutputGPL) も参照してください。複雑なプロプライエタリ製品への組み込みや複数の法人が関わる納品では、事前の法的確認を推奨します。

商用ライセンスの初回連絡には [GitHub Issue](https://github.com/yaojingang/GEOFlow/issues/new) を利用できます。Issueは公開されるため、契約、価格、顧客情報、その他の機密情報を書かないでください。初回連絡後は非公開の連絡手段に移行できます。適用される義務はライセンス本文と署名済み契約で決まります。

外部コントリビューターは貢献物の著作権を保持し、マージ前に [GEOFlow Contributor License Agreement v1.0](../../CLA.md) への同意が必要です。CLAにより、プロジェクトはAGPL版の維持と個別の商用ライセンス提供を継続できます。

### 匿名テレメトリー

匿名テレメトリーは初期状態で無効です。デプロイ管理者が有効化し、HTTPSの収集先を設定した場合、ログイン済み管理画面から1日最大1回のアクティビティイベントを送信します。送信項目はランダムなインスタンスID、管理者の不可逆ダイジェスト、GEOFlowバージョン、イベント種別に限定されます。

```dotenv
GEOFLOW_TELEMETRY_ENABLED=false
```

ドメイン、ページパス、管理者アカウント、メール、記事本文、Cookie、`APP_KEY`、業務上の秘密情報は送信しません。収集先が空の場合はリクエストを送信しません。

---

## 他の言語

- [简体中文README](../../README.md)
- [English README](README_en.md)
- [Español README](README_es.md)
- [Русский README](README_ru.md)
- [Português (BR) README](README_pt_BR.md)

---

## Star履歴

[![Star History Chart](https://star-history.dera.page/svg?repos=yaojingang/GEOFlow&type=Date)](https://star-history.dera.page/#yaojingang/GEOFlow&Date)
