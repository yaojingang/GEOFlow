<?php

namespace App\Console\GeoFlowCli;

final class CommandSpec
{
    /** @var list<string> */
    private const GLOBAL_OPTIONS = [
        'config', 'profile', 'base-url', 'token', 'token-stdin', 'timeout', 'allow-insecure-http',
        'help', 'version', 'no-interaction', 'quiet', 'verbose', 'ansi', 'no-ansi',
    ];

    /**
     * @return array<string,array{
     *   name:string,
     *   prefix:list<string>,
     *   arity:int,
     *   options:list<string>,
     *   operation:?string,
     *   danger:bool,
     *   usage:string
     * }>
     */
    public static function all(): array
    {
        return [
            'config.init' => self::spec('config.init', ['config', 'init'], 2, ['file', 'force'], null, false, 'config init --base-url URL [--token-stdin] [--file PATH] [--force]'),
            'config.show' => self::spec('config.show', ['config', 'show'], 2, [], null, false, 'config show [--config PATH]'),
            'login' => self::spec('login', ['login'], 1, ['username', 'password', 'password-stdin', 'file', 'force', 'scopes', 'permission-set'], 'auth.login', false, 'login --base-url URL [--profile NAME] [--scopes LIST | --permission-set account|tasks|read] [--username USER] [--password-stdin] [--file PATH] [--force]'),
            'account.leads.export' => self::spec('account.leads.export', ['account', 'leads', 'export'], 3, ['input', 'output'], null, false, 'account leads export --input FILE|- --output NEW.csv'),
            'account.manage' => self::spec('account.manage', ['account', 'manage'], 3, ['input', 'dry-run', 'plan', 'client-request-id', 'upload', 'upload-list', 'output', 'credentials-file'], null, false, 'account manage ACTION --input FILE|- [--credentials-file PRIVATE] [--upload FILE | --upload-list JSON | --output NEW] [--dry-run | --plan PLAN --client-request-id ID]'),
            'account.info' => self::spec('account.info', ['account', 'info'], 2, [], null, false, 'account info'),
            'account.catalog' => self::spec('account.catalog', ['account', 'catalog'], 2, [], null, false, 'account catalog'),
            'account.describe' => self::spec('account.describe', ['account', 'describe'], 3, [], null, false, 'account describe OPERATION'),
            'account.whoami' => self::spec('account.whoami', ['account', 'whoami'], 2, [], null, false, 'account whoami'),
            'account.logout' => self::spec('account.logout', ['account', 'logout'], 2, [], null, false, 'account logout'),
            'account.project.list' => self::spec('account.project.list', ['account', 'project', 'list'], 3, [], null, false, 'account project list'),
            'account.region.search' => self::spec('account.region.search', ['account', 'region', 'search'], 3, ['project', 'search'], null, false, 'account region search --project ID --search TERM'),
            'account.task.list' => self::spec('account.task.list', ['account', 'task', 'list'], 3, ['project', 'page'], null, false, 'account task list [--project ID] [--page N]'),
            'account.task.get' => self::spec('account.task.get', ['account', 'task', 'get'], 4, ['project'], null, false, 'account task get ID --project ID'),
            'account.auth.can-i' => self::spec('account.auth.can-i', ['account', 'auth', 'can-i'], 4, ['project', 'task'], null, false, 'account auth can-i tasks.enqueue|tasks.update --task ID --project ID'),
            'account.task.update' => self::spec('account.task.update', ['account', 'task', 'update'], 4, ['project', 'input', 'dry-run', 'plan', 'client-request-id'], null, false, 'account task update ID --project ID --input FILE|- (--dry-run | --plan PLAN --client-request-id ID)'),
            'account.task.enqueue' => self::spec('account.task.enqueue', ['account', 'task', 'enqueue'], 4, ['project', 'plan', 'client-request-id'], null, false, 'account task enqueue ID --project ID --plan PLAN --client-request-id ID'),
            'account.receipt' => self::spec('account.receipt', ['account', 'receipt'], 3, [], null, false, 'account receipt CLIENT_REQUEST_ID'),
            'capabilities' => self::spec('capabilities', ['capabilities'], 1, [], null, false, 'capabilities'),
            'whoami' => self::spec('whoami', ['whoami'], 1, [], null, false, 'whoami'),
            'doctor' => self::spec('doctor', ['doctor'], 1, [], null, false, 'doctor'),
            'logout' => self::spec('logout', ['logout'], 1, [], null, false, 'logout [--profile NAME]'),
            'profile.list' => self::spec('profile.list', ['profile', 'list'], 2, [], null, false, 'profile list'),
            'profile.show' => self::spec('profile.show', ['profile', 'show'], 3, [], null, false, 'profile show NAME'),
            'profile.bind' => self::spec('profile.bind', ['profile', 'bind'], 2, ['instance-id', 'admin-id'], null, false, 'profile bind (--profile NAME | --config PATH) --instance-id ID --admin-id ID'),
            'api' => self::spec('api', ['api'], 2, ['input', 'idempotency-key', 'client-request-id'], null, false, 'api OPERATION_ID [--input FILE|-] [--idempotency-key KEY] [--client-request-id ID]'),
            'site.list' => self::spec('site.list', ['site', 'list'], 2, [], null, false, 'site list'),
            'site.show' => self::spec('site.show', ['site', 'show'], 3, [], null, false, 'site show SITE'),
            'operation.get' => self::spec('operation.get', ['operation', 'get'], 3, [], null, false, 'operation get ID'),
            'operation.lookup' => self::spec('operation.lookup', ['operation', 'lookup'], 3, [], null, false, 'operation lookup CLIENT_REQUEST_ID'),
            'operation.wait' => self::spec('operation.wait', ['operation', 'wait'], 3, ['wait-seconds'], null, false, 'operation wait ID [--wait-seconds N]'),
            'updater.status' => self::spec('updater.status', ['updater', 'status'], 2, [], null, false, 'updater status'),
            'updater.plan' => self::spec('updater.plan', ['updater', 'plan'], 2, ['action', 'recovery-point'], null, false, 'updater plan --action update|backup|restore|switch-back [--recovery-point ID]'),
            'updater.recovery-points' => self::spec('updater.recovery-points', ['updater', 'recovery-points'], 2, [], null, false, 'updater recovery-points'),
            'updater.operation.get' => self::spec('updater.operation.get', ['updater', 'operation', 'get'], 4, [], null, false, 'updater operation get ID'),
            'updater.operation.lookup' => self::spec('updater.operation.lookup', ['updater', 'operation', 'lookup'], 4, [], null, false, 'updater operation lookup CLIENT_REQUEST_ID'),
            'updater.operation.wait' => self::spec('updater.operation.wait', ['updater', 'operation', 'wait'], 4, ['wait-seconds'], null, false, 'updater operation wait CLIENT_REQUEST_ID [--wait-seconds 600]'),
            'updater.update' => self::spec('updater.update', ['updater', 'update'], 2, ['plan', 'client-request-id', 'credentials-file', 'allow-maintenance', 'confirm-host-access'], null, false, 'updater update --plan FILE --client-request-id ID [--credentials-file FILE] [--allow-maintenance] [--confirm-host-access]'),
            'updater.backup' => self::spec('updater.backup', ['updater', 'backup'], 2, ['plan', 'client-request-id', 'credentials-file', 'allow-maintenance', 'confirm-host-access'], null, false, 'updater backup --plan FILE --client-request-id ID [--credentials-file FILE] [--allow-maintenance] [--confirm-host-access]'),
            'updater.restore' => self::spec('updater.restore', ['updater', 'restore'], 2, ['plan', 'client-request-id', 'credentials-file', 'allow-maintenance', 'confirm-host-access'], null, false, 'updater restore --plan FILE --client-request-id ID [--credentials-file FILE] [--allow-maintenance] [--confirm-host-access]'),
            'updater.switch-back' => self::spec('updater.switch-back', ['updater', 'switch-back'], 2, ['plan', 'client-request-id', 'credentials-file', 'allow-maintenance', 'confirm-host-access'], null, false, 'updater switch-back --plan FILE --client-request-id ID [--credentials-file FILE] [--allow-maintenance] [--confirm-host-access]'),
            'catalog' => self::spec('catalog', ['catalog'], 1, [], 'catalog', false, 'catalog'),
            'task.list' => self::spec('task.list', ['task', 'list'], 2, ['page', 'per-page', 'status', 'search'], 'task.list', false, 'task list [--page N] [--per-page N] [--status STATUS] [--search TEXT]'),
            'task.create' => self::spec('task.create', ['task', 'create'], 2, ['json', 'idempotency-key'], 'task.create', false, 'task create --json FILE [--idempotency-key KEY]'),
            'task.get' => self::spec('task.get', ['task', 'get'], 3, [], 'task.get', false, 'task get TASK_ID'),
            'task.update' => self::spec('task.update', ['task', 'update'], 3, ['json', 'idempotency-key'], 'task.update', false, 'task update TASK_ID --json FILE [--idempotency-key KEY]'),
            'task.delete' => self::spec('task.delete', ['task', 'delete'], 3, ['yes'], 'task.delete', true, 'task delete TASK_ID [--yes]'),
            'task.start' => self::spec('task.start', ['task', 'start'], 3, ['enqueue-now', 'idempotency-key'], 'task.start', false, 'task start TASK_ID [--enqueue-now] [--idempotency-key KEY]'),
            'task.stop' => self::spec('task.stop', ['task', 'stop'], 3, ['idempotency-key'], 'task.stop', false, 'task stop TASK_ID [--idempotency-key KEY]'),
            'task.enqueue' => self::spec('task.enqueue', ['task', 'enqueue'], 3, ['job-type', 'payload-json', 'idempotency-key'], 'task.enqueue', false, 'task enqueue TASK_ID [--job-type TYPE] [--payload-json FILE] [--idempotency-key KEY]'),
            'task.jobs' => self::spec('task.jobs', ['task', 'jobs'], 3, ['status', 'limit'], 'task.jobs', false, 'task jobs TASK_ID [--status STATUS] [--limit N]'),
            'job.get' => self::spec('job.get', ['job', 'get'], 3, [], 'job.get', false, 'job get JOB_ID'),
            'material.summary' => self::spec('material.summary', ['material', 'summary'], 2, [], 'material.summary', false, 'material summary'),
            'material.list' => self::spec('material.list', ['material', 'list'], 3, ['page', 'per-page', 'search'], 'material.list', false, 'material list TYPE [--page N] [--per-page N] [--search TEXT]'),
            'material.create' => self::spec('material.create', ['material', 'create'], 3, ['json', 'idempotency-key'], 'material.create', false, 'material create TYPE --json FILE [--idempotency-key KEY]'),
            'material.get' => self::spec('material.get', ['material', 'get'], 4, [], 'material.get', false, 'material get TYPE ID'),
            'material.update' => self::spec('material.update', ['material', 'update'], 4, ['json', 'idempotency-key'], 'material.update', false, 'material update TYPE ID --json FILE [--idempotency-key KEY]'),
            'material.delete' => self::spec('material.delete', ['material', 'delete'], 4, ['yes'], 'material.delete', true, 'material delete TYPE ID [--yes]'),
            'material.item-list' => self::spec('material.item-list', ['material', 'item-list'], 4, ['page', 'per-page'], 'material.item-list', false, 'material item-list TYPE ID [--page N] [--per-page N]'),
            'material.item-create' => self::spec('material.item-create', ['material', 'item-create'], 4, ['json', 'idempotency-key'], 'material.item-create', false, 'material item-create TYPE ID --json FILE [--idempotency-key KEY]'),
            'material.item-upload' => self::spec('material.item-upload', ['material', 'item-upload'], 4, ['image', 'file', 'idempotency-key'], 'material.item-upload', false, 'material item-upload TYPE ID --image FILE [--idempotency-key KEY]'),
            'material.item-delete' => self::spec('material.item-delete', ['material', 'item-delete'], 4, ['ids', 'json', 'yes'], 'material.item-delete', true, 'material item-delete TYPE ID (--ids 1,2 | --json FILE) [--yes]'),
            'article.list' => self::spec('article.list', ['article', 'list'], 2, ['page', 'per-page', 'task-id', 'status', 'review-status', 'ai-quality-status', 'author-id', 'search'], 'article.list', false, 'article list [--page N] [--per-page N] [--task-id ID] [--status STATUS] [--review-status STATUS] [--ai-quality-status STATUS] [--author-id ID] [--search TEXT]'),
            'article.create' => self::spec('article.create', ['article', 'create'], 2, self::articleCreateOptions(), 'article.create', false, 'article create (--json FILE | direct fields) [--idempotency-key KEY]'),
            'article.get' => self::spec('article.get', ['article', 'get'], 3, [], 'article.get', false, 'article get ARTICLE_ID'),
            'article.update' => self::spec('article.update', ['article', 'update'], 3, self::articleUpdateOptions(), 'article.update', false, 'article update ARTICLE_ID (--json FILE | direct fields) [--idempotency-key KEY]'),
            'article.review' => self::spec('article.review', ['article', 'review'], 3, ['status', 'note', 'risk-override-reason', 'workflow-version', 'idempotency-key'], 'article.review', false, 'article review ARTICLE_ID --status STATUS [--note TEXT] [--risk-override-reason TEXT] [--workflow-version N] [--idempotency-key KEY]'),
            'article.publish' => self::spec('article.publish', ['article', 'publish'], 3, ['workflow-version', 'risk-override-reason', 'idempotency-key'], 'article.publish', false, 'article publish ARTICLE_ID [--workflow-version N] [--risk-override-reason TEXT] [--idempotency-key KEY]'),
            'article.schedule' => self::spec('article.schedule', ['article', 'schedule'], 3, ['workflow-version', 'idempotency-key'], 'article.schedule', false, 'article schedule ARTICLE_ID [--workflow-version N] [--idempotency-key KEY]'),
            'article.hold' => self::spec('article.hold', ['article', 'hold'], 3, ['status', 'workflow-version', 'idempotency-key'], 'article.hold', false, 'article hold ARTICLE_ID --status draft|private [--workflow-version N] [--idempotency-key KEY]'),
            'article.ai-quality-status' => self::spec('article.ai-quality-status', ['article', 'ai-quality-status'], 3, [], 'article.ai-quality-status', false, 'article ai-quality-status ARTICLE_ID'),
            'article.ai-quality-recheck' => self::spec('article.ai-quality-recheck', ['article', 'ai-quality-recheck'], 3, ['idempotency-key'], 'article.ai-quality-recheck', false, 'article ai-quality-recheck ARTICLE_ID [--idempotency-key KEY]'),
            'article.ai-quality-override' => self::spec('article.ai-quality-override', ['article', 'ai-quality-override'], 3, ['reason', 'idempotency-key'], 'article.ai-quality-override', false, 'article ai-quality-override ARTICLE_ID --reason TEXT [--idempotency-key KEY]'),
            'article.ai-optimize' => self::spec('article.ai-optimize', ['article', 'ai-optimize'], 3, ['level', 'model-id', 'idempotency-key'], 'article.ai-optimize', false, 'article ai-optimize ARTICLE_ID [--level LEVEL] [--model-id MODEL_ID] [--idempotency-key KEY]'),
            'article.ai-optimization-status' => self::spec('article.ai-optimization-status', ['article', 'ai-optimization-status'], 3, [], 'article.ai-optimization-status', false, 'article ai-optimization-status ARTICLE_ID'),
            'article.ai-optimization-candidate' => self::spec('article.ai-optimization-candidate', ['article', 'ai-optimization-candidate'], 3, ['run-id'], 'article.ai-optimization-candidate', false, 'article ai-optimization-candidate ARTICLE_ID [--run-id RUN_ID]'),
            'article.ai-optimization-apply' => self::spec('article.ai-optimization-apply', ['article', 'ai-optimization-apply'], 3, ['run-id', 'candidate-hash', 'idempotency-key'], 'article.ai-optimization-apply', false, 'article ai-optimization-apply ARTICLE_ID --run-id RUN_ID --candidate-hash HASH --idempotency-key KEY'),
            'article.ai-optimization-cancel' => self::spec('article.ai-optimization-cancel', ['article', 'ai-optimization-cancel'], 3, ['run-id', 'idempotency-key'], 'article.ai-optimization-cancel', false, 'article ai-optimization-cancel ARTICLE_ID --run-id RUN_ID --idempotency-key KEY'),
            'article.ai-optimization-rollback' => self::spec('article.ai-optimization-rollback', ['article', 'ai-optimization-rollback'], 3, ['run-id', 'idempotency-key'], 'article.ai-optimization-rollback', false, 'article ai-optimization-rollback ARTICLE_ID --run-id RUN_ID --idempotency-key KEY'),
            'article.ai-optimization-run-candidate' => self::spec('article.ai-optimization-run-candidate', ['article', 'ai-optimization-run-candidate'], 3, ['run-id'], 'article.ai-optimization-run-candidate', false, 'article ai-optimization-run-candidate ARTICLE_ID --run-id RUN_ID'),
            'article.trash' => self::spec('article.trash', ['article', 'trash'], 3, ['idempotency-key'], 'article.trash', false, 'article trash ARTICLE_ID [--idempotency-key KEY]'),
        ];
    }

    /** @return array{name:string,prefix:list<string>,arity:int,options:list<string>,operation:?string,danger:bool,usage:string} */
    public static function resolve(array $positionals): array
    {
        foreach (self::all() as $spec) {
            if (array_slice($positionals, 0, count($spec['prefix'])) !== $spec['prefix']) {
                continue;
            }
            if (count($positionals) !== $spec['arity']) {
                throw new CliException('命令位置参数数量无效: '.implode(' ', $positionals));
            }

            return $spec;
        }

        throw new CliException('未知命令或子命令: '.implode(' ', $positionals));
    }

    /** @param array<string,mixed> $options */
    public static function validateOptions(array $spec, array $options): void
    {
        $allowed = array_flip(array_merge(self::GLOBAL_OPTIONS, $spec['options']));
        foreach (array_keys($options) as $option) {
            if (! isset($allowed[$option])) {
                throw new CliException("命令 {$spec['name']} 不支持选项 --{$option}");
            }
        }
    }

    /** @return list<string> */
    public static function knownOptions(): array
    {
        $options = self::GLOBAL_OPTIONS;
        foreach (self::all() as $spec) {
            $options = array_merge($options, $spec['options']);
        }

        return array_values(array_unique($options));
    }

    /** @return list<string> */
    public static function booleanOptions(): array
    {
        return [
            'dry-run', 'ai-generated', 'allow-insecure-http', 'ansi', 'enqueue-now', 'force', 'help',
            'allow-maintenance', 'confirm-host-access', 'no-ansi', 'no-interaction', 'password-stdin', 'quiet', 'token-stdin', 'verbose', 'version', 'yes',
        ];
    }

    /** @return list<string> */
    public static function apiOperations(): array
    {
        $operations = array_values(array_filter(array_column(self::all(), 'operation')));
        sort($operations);

        return $operations;
    }

    /**
     * @return iterable<string,array{tokens:list<string>,operation:string,path_parameters:array<string,int|string>}>
     */
    public static function apiExamples(): iterable
    {
        $examples = [
            'login' => [['login', '--username', 'admin', '--password', 'password'], []],
            'catalog' => [['catalog'], []],
            'task.list' => [['task', 'list'], []],
            'task.create' => [['task', 'create', '--json', '{json}'], []],
            'task.get' => [['task', 'get', '7'], ['task' => 7]],
            'task.update' => [['task', 'update', '7', '--json', '{json}'], ['task' => 7]],
            'task.delete' => [['task', 'delete', '7', '--yes'], ['task' => 7]],
            'task.start' => [['task', 'start', '7'], ['task' => 7]],
            'task.stop' => [['task', 'stop', '7'], ['task' => 7]],
            'task.enqueue' => [['task', 'enqueue', '7', '--payload-json', '{json}'], ['task' => 7]],
            'task.jobs' => [['task', 'jobs', '7'], ['task' => 7]],
            'job.get' => [['job', 'get', '8'], ['job' => 8]],
            'material.summary' => [['material', 'summary'], []],
            'material.list' => [['material', 'list', 'categories'], ['type' => 'categories']],
            'material.create' => [['material', 'create', 'authors', '--json', '{json}'], ['type' => 'authors']],
            'material.get' => [['material', 'get', 'keywords', '9'], ['type' => 'keyword-libraries', 'id' => 9]],
            'material.update' => [['material', 'update', 'titles', '9', '--json', '{json}'], ['type' => 'title-libraries', 'id' => 9]],
            'material.delete' => [['material', 'delete', 'images', '9', '--yes'], ['type' => 'image-libraries', 'id' => 9]],
            'material.item-list' => [['material', 'item-list', 'knowledge', '9'], ['type' => 'knowledge-bases', 'id' => 9]],
            'material.item-create' => [['material', 'item-create', 'keywords', '9', '--json', '{json}'], ['type' => 'keyword-libraries', 'id' => 9]],
            'material.item-upload' => [['material', 'item-upload', 'images', '9', '--image', '{image}'], ['type' => 'image-libraries', 'id' => 9]],
            'material.item-delete' => [['material', 'item-delete', 'titles', '9', '--json', '{json}', '--yes'], ['type' => 'title-libraries', 'id' => 9]],
            'article.list' => [['article', 'list'], []],
            'article.create' => [['article', 'create', '--json', '{json}'], []],
            'article.get' => [['article', 'get', '10'], ['article' => 10]],
            'article.update' => [['article', 'update', '10', '--json', '{json}'], ['article' => 10]],
            'article.review' => [['article', 'review', '10', '--status', 'approved'], ['article' => 10]],
            'article.publish' => [['article', 'publish', '10'], ['article' => 10]],
            'article.schedule' => [['article', 'schedule', '10'], ['article' => 10]],
            'article.hold' => [['article', 'hold', '10', '--status', 'draft'], ['article' => 10]],
            'article.ai-quality-status' => [['article', 'ai-quality-status', '10'], ['article' => 10]],
            'article.ai-quality-recheck' => [['article', 'ai-quality-recheck', '10'], ['article' => 10]],
            'article.ai-quality-override' => [['article', 'ai-quality-override', '10', '--reason', 'verified evidence'], ['article' => 10]],
            'article.ai-optimize' => [['article', 'ai-optimize', '10', '--level', 'excellent_80', '--model-id', '4'], ['article' => 10]],
            'article.ai-optimization-status' => [['article', 'ai-optimization-status', '10'], ['article' => 10]],
            'article.ai-optimization-candidate' => [['article', 'ai-optimization-candidate', '10'], ['article' => 10]],
            'article.ai-optimization-apply' => [['article', 'ai-optimization-apply', '10', '--run-id', '12', '--candidate-hash', str_repeat('a', 64)], ['article' => 10, 'run' => 12]],
            'article.ai-optimization-cancel' => [['article', 'ai-optimization-cancel', '10', '--run-id', '12'], ['article' => 10, 'run' => 12]],
            'article.ai-optimization-rollback' => [['article', 'ai-optimization-rollback', '10', '--run-id', '12'], ['article' => 10, 'run' => 12]],
            'article.ai-optimization-run-candidate' => [['article', 'ai-optimization-run-candidate', '10', '--run-id', '12'], ['article' => 10, 'run' => 12]],
            'article.trash' => [['article', 'trash', '10'], ['article' => 10]],
        ];

        foreach (self::all() as $name => $spec) {
            if ($spec['operation'] === null) {
                continue;
            }
            if (! isset($examples[$name])) {
                throw new \LogicException("CommandSpec 缺少 API 示例: {$name}");
            }

            yield $name => [
                'tokens' => $examples[$name][0],
                'operation' => $spec['operation'],
                'path_parameters' => $examples[$name][1],
            ];
        }
    }

    public static function usage(): string
    {
        $lines = array_map(static fn (array $spec): string => '  geoflow '.$spec['usage'], self::all());

        return 'GEOFlow CLI '.CliVersion::VALUE.PHP_EOL.PHP_EOL
            .'Usage:'.PHP_EOL.implode(PHP_EOL, $lines).PHP_EOL.PHP_EOL
            .'Global options: --profile NAME --config PATH --base-url URL --token-stdin --timeout SECONDS '
            .'--allow-insecure-http --no-interaction --quiet (-q) --verbose (-v|-vv|-vvv) '
            .'--ansi --no-ansi'.PHP_EOL.PHP_EOL
            .'Secrets can be supplied through environment variables, hidden prompts, or stdin flags.'.PHP_EOL
            .'Article create direct fields: --title --excerpt --slug --status --review-status --keywords '
            .'--meta-description --task-id --author-id --category-id --ai-generated --content --content-file.'.PHP_EOL
            .'Article update direct fields: --title --excerpt --slug --keywords --meta-description '
            .'--task-id --author-id --category-id --content --content-file.'.PHP_EOL
            .'Material aliases: keywords, titles, images, knowledge.'.PHP_EOL;
    }

    /** @return list<string> */
    private static function articleCreateOptions(): array
    {
        return [
            'json', 'idempotency-key', 'title', 'excerpt', 'slug', 'status', 'review-status',
            'keywords', 'meta-description', 'task-id', 'author-id', 'category-id', 'ai-generated',
            'content', 'content-file',
        ];
    }

    /** @return list<string> */
    private static function articleUpdateOptions(): array
    {
        return [
            'json', 'idempotency-key', 'title', 'excerpt', 'slug', 'keywords',
            'meta-description', 'task-id', 'author-id', 'category-id', 'content', 'content-file',
        ];
    }

    /** @return array{name:string,prefix:list<string>,arity:int,options:list<string>,operation:?string,danger:bool,usage:string} */
    private static function spec(
        string $name,
        array $prefix,
        int $arity,
        array $options,
        ?string $operation,
        bool $danger,
        string $usage,
    ): array {
        return compact('name', 'prefix', 'arity', 'options', 'operation', 'danger', 'usage');
    }
}
