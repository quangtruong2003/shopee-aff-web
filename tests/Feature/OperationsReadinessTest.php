<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class OperationsReadinessTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $tempDirectories = [];

    protected function setUp(): void
    {
        parent::setUp();
        AppSetting::current(fresh: true);
        $this->app->instance('env', 'production');
    }

    protected function tearDown(): void
    {
        foreach ($this->tempDirectories as $directory) {
            $this->deleteDirectory($directory);
        }
        $this->tempDirectories = [];

        parent::tearDown();
    }

    public function test_price_history_and_sitemap_routes_are_rate_limited(): void
    {
        $priceHistory = 'https://hoantienshopee.online/lich-su-gia-san-pham';
        for ($i = 0; $i < 60; $i++) {
            $this->get($priceHistory)->assertOk();
        }
        $this->get($priceHistory)->assertStatus(429);

        $sitemap = 'https://hoantienshopee.online/sitemap.xml';
        for ($i = 0; $i < 30; $i++) {
            $this->get($sitemap)->assertOk();
        }
        $this->get($sitemap)->assertStatus(429);
    }

    public function test_sitemap_group_route_is_rate_limited(): void
    {
        $group = 'https://hoantienshopee.online/sitemap-pages.xml';
        for ($i = 0; $i < 60; $i++) {
            $this->get($group)->assertOk();
        }
        $this->get($group)->assertStatus(429);
    }

    public function test_scheduled_command_failure_notifies_admins(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $event = new CommandFinished('seo:audit-health', new ArrayInput([]), new NullOutput, 1);

        Event::dispatch($event);
        $this->assertSame(0, $admin->notifications()->count());

        $previous = getenv('__LARAVEL_CONTEXT');
        putenv('__LARAVEL_CONTEXT={"testing":true}');
        try {
            Event::dispatch($event);
        } finally {
            $previous === false ? putenv('__LARAVEL_CONTEXT') : putenv('__LARAVEL_CONTEXT='.$previous);
        }

        $notification = $admin->notifications()->sole();
        $this->assertSame('Tác vụ định kỳ thất bại', $notification->data['title'] ?? null);
        $this->assertStringContainsString('seo:audit-health', (string) ($notification->data['body'] ?? ''));
        $this->assertStringContainsString('mã thoát 1', (string) ($notification->data['body'] ?? ''));
    }

    public function test_scheduled_callback_failure_notifies_admins(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $task = new CallbackEvent(new CacheEventMutex(app('cache')), static fn (): null => null);
        $task->description('seo-candidate-prune');

        Event::dispatch(new ScheduledTaskFailed($task, new RuntimeException('callback failed')));

        $notification = $admin->notifications()->sole();
        $this->assertSame('Tác vụ định kỳ thất bại', $notification->data['title'] ?? null);
        $this->assertStringContainsString('seo-candidate-prune', (string) ($notification->data['body'] ?? ''));
    }

    public function test_deploy_workflow_treats_ga4_as_optional_and_verifies_real_passkeys(): void
    {
        $deploy = (string) file_get_contents(base_path('.github/workflows/deploy.yml'));
        $this->assertStringContainsString("GA4_ENABLED: \${{ vars.GA4_ENABLED || 'false' }}", $deploy);
        $this->assertStringContainsString("if: vars.GA4_ENABLED == 'true'", $deploy);
        $this->assertStringContainsString('if [[ "$GA4_ENABLED" == true ]]; then', $deploy);
        $this->assertStringContainsString('ops/verify-admin-passkeys.php', $deploy);
        $this->assertStringNotContainsString('data-admin-passkey="login"', $deploy);

        $deployTermux = (string) file_get_contents(base_path('.github/scripts/deploy-termux.sh'));
        $this->assertStringContainsString('^GA4_ENABLED=true$', $deployTermux);
        $this->assertStringNotContainsString('SESSION_DRIVER must be database', $deployTermux);
        $this->assertStringContainsString('skip=true', (string) file_get_contents(base_path('.github/workflows/restore-drill.yml')));
    }

    public function test_backup_covers_secrets_offsite_copy_and_restore_drill(): void
    {
        $backup = (string) file_get_contents(base_path('.github/scripts/backup-database.sh'));
        foreach ([
            '.secrets.tar.gz.gpg',
            'storage/app/private/google-service-account.json',
            'storage/app/private/ga4-api-secret',
            'storage/app/private/cloudflare-admin-access.json',
            'storage/app/private/lg-browser-worker/token',
            'backup-offsite.remote',
            'rclone copy',
        ] as $needle) {
            $this->assertStringContainsString($needle, $backup);
        }

        $workflow = (string) file_get_contents(base_path('.github/workflows/backup.yml'));
        $this->assertStringContainsString('.secrets.tar.gz.gpg', $workflow);
        $this->assertStringContainsString('upload-artifact', $workflow);

        $this->assertFileExists(base_path('.github/scripts/restore-backup.sh'));
        $this->assertFileExists(base_path('.github/workflows/restore-drill.yml'));
        $this->assertFileExists(base_path('.github/scripts/verify-admin-passkeys.php'));
        $restore = (string) file_get_contents(base_path('.github/scripts/restore-backup.sh'));
        $this->assertStringContainsString('--verify-only', $restore);
        $this->assertStringContainsString('--confirm', $restore);
        $this->assertStringContainsString('app-keys', $restore);
        $this->assertStringContainsString('previous_keys', $restore);
        $this->assertStringContainsString('backup-restore-recipient.sha256', (string) file_get_contents(base_path('.github/workflows/restore-drill.yml')));

        $readme = (string) file_get_contents(base_path('README.md'));
        $this->assertStringContainsString('php artisan admin:create', $readme);
        $this->assertStringContainsString('BACKUP_GPG_PRIVATE_KEY', $readme);
        $this->assertStringContainsString('không lưu', $readme);
    }

    public function test_restore_backup_verify_only_executes_and_validates_app_keys(): void
    {
        $fixture = $this->buildRestoreFixture();
        $bash = $this->requireBashTools();
        $env = $this->commonProcessEnv([
            'APP_DIR' => $this->bashPath($fixture['root']),
            'BACKUP_GPG_HOMEDIR' => $fixture['bashGpgHome'],
        ]);

        try {
            $valid = new Process(
                [$bash, '.github/scripts/restore-backup.sh', '--verify-only', $this->bashPath($fixture['prefix'])],
                base_path(),
                $env,
                null,
                120,
            );
            $valid->run();
            $this->assertSame(0, $valid->getExitCode(), $valid->getErrorOutput());
            $this->assertStringContainsString('Restore drill verification PASSED', $valid->getOutput());

            $this->replaceFixtureArchive($fixture, 'app-keys.gpg', '{"key":"base64:test","cipher":"AES-256-CBC"}');
            $this->refreshFixtureChecksum($fixture);

            $missingField = new Process(
                [$bash, '.github/scripts/restore-backup.sh', '--verify-only', $this->bashPath($fixture['prefix'])],
                base_path(),
                $env,
                null,
                120,
            );
            $missingField->run();
            $this->assertNotSame(0, $missingField->getExitCode());
            $this->assertStringContainsString('Invalid app-keys backup', $missingField->getErrorOutput());

            file_put_contents($fixture['backupDir'].'/'.$fixture['base'].'.app-keys.gpg', 'not-gpg-ciphertext');
            $this->refreshFixtureChecksum($fixture);

            $undecryptable = new Process(
                [$bash, '.github/scripts/restore-backup.sh', '--verify-only', $this->bashPath($fixture['prefix'])],
                base_path(),
                $env,
                null,
                120,
            );
            $undecryptable->run();
            $this->assertNotSame(0, $undecryptable->getExitCode());
            $this->assertStringContainsString('Unable to decrypt APP_KEY backup', $undecryptable->getErrorOutput());
        } finally {
            $this->killGpgAgent($fixture['bashGpgHome']);
        }
    }

    public function test_verify_admin_passkeys_script_executes_against_real_database(): void
    {
        if (! extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite extension is required to execute verify-admin-passkeys.php.');
        }

        $root = $this->tempDirectory('ops-passkeys');
        $database = $root.'/database.sqlite';
        touch($database);
        $env = $this->commonProcessEnv([
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $database,
            'BCRYPT_ROUNDS' => '4',
        ]);

        $migrate = new Process([PHP_BINARY, 'artisan', 'migrate', '--force', '--no-interaction'], base_path(), $env, null, 180);
        $migrate->run();
        $this->assertSame(0, $migrate->getExitCode(), $migrate->getErrorOutput());

        $script = base_path('.github/scripts/verify-admin-passkeys.php');
        $appRoot = str_replace('\\', '/', base_path());

        $noAdmin = new Process([PHP_BINARY, $script, $appRoot], base_path(), $env, null, 120);
        $noAdmin->run();
        $this->assertSame(1, $noAdmin->getExitCode());
        $this->assertStringContainsString('No admin accounts found.', $noAdmin->getErrorOutput());

        $seed = $root.'/seed-admin.php';
        file_put_contents($seed, <<<'PHP'
<?php
require $argv[1].'/vendor/autoload.php';
$app = require $argv[1].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (($argv[2] ?? 'create') === 'disable') {
    App\Models\User::query()->where('email', 'admin@example.test')->update(['admin_passkey_disabled_at' => now()]);

    return;
}

$user = new App\Models\User;
$user->forceFill([
    'name' => 'Admin',
    'email' => 'admin@example.test',
    'password' => null,
    'is_admin' => true,
    'email_verified_at' => now(),
])->save();
PHP);

        $create = new Process([PHP_BINARY, $seed, $appRoot, 'create'], base_path(), $env, null, 120);
        $create->run();
        $this->assertSame(0, $create->getExitCode(), $create->getErrorOutput());

        $missingPasskey = new Process([PHP_BINARY, $script, $appRoot], base_path(), $env, null, 120);
        $missingPasskey->run();
        $this->assertSame(1, $missingPasskey->getExitCode());
        $this->assertStringContainsString('admin@example.test', $missingPasskey->getErrorOutput());

        $disable = new Process([PHP_BINARY, $seed, $appRoot, 'disable'], base_path(), $env, null, 120);
        $disable->run();
        $this->assertSame(0, $disable->getExitCode(), $disable->getErrorOutput());

        $verified = new Process([PHP_BINARY, $script, $appRoot], base_path(), $env, null, 120);
        $verified->run();
        $this->assertSame(0, $verified->getExitCode(), $verified->getErrorOutput());
        $this->assertStringContainsString('Verified 1 admin account(s)', $verified->getOutput());
    }

    /**
     * @return array{root: string, gpgHome: string, bashGpgHome: string, backupDir: string, base: string, prefix: string}
     */
    private function buildRestoreFixture(string $appKeysJson = '{"key":"base64:test","previous_keys":[],"cipher":"AES-256-CBC"}'): array
    {
        $bash = $this->requireBashTools();
        $root = $this->tempDirectory('ops-restore');
        $gpgHome = $root.'/gnupg';
        mkdir($gpgHome, 0700, true);
        @chmod($gpgHome, 0700);
        $backupDir = $root.'/backups';
        mkdir($backupDir, 0700, true);
        $base = '20261228T194300Z-test';
        $bashGpgHome = $this->bashPath($gpgHome);
        $env = $this->commonProcessEnv();

        $keygen = new Process(
            [$bash, '-c', 'gpg --batch --homedir "$1" --passphrase "" --pinentry-mode loopback --quick-generate-key "Test Backup <backup@example.invalid>" default default never', 'bash', $bashGpgHome],
            base_path(),
            $env,
            null,
            120,
        );
        $keygen->run();
        $this->assertSame(0, $keygen->getExitCode(), $keygen->getErrorOutput());

        $fixture = [
            'root' => $root,
            'gpgHome' => $gpgHome,
            'bashGpgHome' => $bashGpgHome,
            'backupDir' => $backupDir,
            'base' => $base,
            'prefix' => $backupDir.'/'.$base,
        ];

        $this->replaceFixtureArchive($fixture, 'sql.gz.gpg', (string) gzencode("CREATE TABLE users (id INT);\n"));
        $this->replaceFixtureArchive($fixture, 'app-keys.gpg', $appKeysJson);

        $secretDir = $root.'/secret';
        mkdir($secretDir, 0700, true);
        file_put_contents($secretDir.'/.env', "APP_KEY=base64:test\n");
        $tarPath = $root.'/secrets.tar.gz';
        $tar = new Process(
            [$bash, '-c', 'tar -czf "$1" -C "$2" .env', 'bash', $this->bashPath($tarPath), $this->bashPath($secretDir)],
            base_path(),
            $env,
            null,
            60,
        );
        $tar->run();
        $this->assertSame(0, $tar->getExitCode(), $tar->getErrorOutput());
        $this->replaceFixtureArchive($fixture, 'secrets.tar.gz.gpg', (string) file_get_contents($tarPath));
        $this->refreshFixtureChecksum($fixture);

        return $fixture;
    }

    /**
     * @param  array{root: string, bashGpgHome: string, backupDir: string, base: string}  $fixture
     */
    private function replaceFixtureArchive(array $fixture, string $suffix, string $plaintext): void
    {
        $bash = $this->requireBashTools();
        $destination = $fixture['backupDir'].'/'.$fixture['base'].'.'.$suffix;
        $process = new Process(
            [$bash, '-c', 'gpg --batch --no-options --homedir "$1" --yes --trust-model always --encrypt --recipient backup@example.invalid --output "$2"', 'bash', $fixture['bashGpgHome'], $this->bashPath($destination)],
            base_path(),
            $this->commonProcessEnv(),
            $plaintext,
            120,
        );
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
    }

    /**
     * @param  array{backupDir: string, base: string}  $fixture
     */
    private function refreshFixtureChecksum(array $fixture): void
    {
        $lines = '';
        foreach (['sql.gz.gpg', 'app-keys.gpg', 'secrets.tar.gz.gpg'] as $suffix) {
            $name = $fixture['base'].'.'.$suffix;
            $lines .= hash_file('sha256', $fixture['backupDir'].'/'.$name).'  '.$name."\n";
        }
        file_put_contents($fixture['backupDir'].'/'.$fixture['base'].'.gpg.sha256', $lines);
    }

    private function requireBashTools(): string
    {
        $bash = (new ExecutableFinder)->find('bash');
        if ($bash === null) {
            $this->markTestSkipped('bash is not available.');
        }

        $finder = new ExecutableFinder;
        foreach (['gpg', 'tar', 'gzip', 'sha256sum'] as $tool) {
            if ($finder->find($tool) === null) {
                $this->markTestSkipped($tool.' is not available.');
            }
        }

        return $bash;
    }

    private function killGpgAgent(string $bashGpgHome): void
    {
        $bash = (new ExecutableFinder)->find('bash');
        if ($bash === null) {
            return;
        }

        $process = new Process(
            [$bash, '-c', 'gpgconf --homedir "$1" --kill gpg-agent >/dev/null 2>&1 || true', 'bash', $bashGpgHome],
            base_path(),
            $this->commonProcessEnv(),
            null,
            30,
        );
        $process->run();
    }

    /**
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private function commonProcessEnv(array $overrides = []): array
    {
        $env = getenv();
        if (! is_array($env)) {
            $env = [];
        }
        $defaults = [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'DB_URL' => '',
            'SESSION_DRIVER' => 'array',
            'CACHE_STORE' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array',
        ];
        $appKey = config('app.key');
        if (is_string($appKey) && $appKey !== '') {
            $defaults['APP_KEY'] = $appKey;
        }

        $env = array_replace($env, $defaults, $overrides);
        $env['PATH'] = dirname(PHP_BINARY).PATH_SEPARATOR.($env['PATH'] ?? '');

        return $env;
    }

    private function bashPath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        if (DIRECTORY_SEPARATOR === '\\' && preg_match('/^([A-Za-z]):\//', $path, $matches) === 1) {
            return '/'.strtolower($matches[1]).substr($path, 2);
        }

        return $path;
    }

    private function tempDirectory(string $prefix): string
    {
        $directory = str_replace('\\', '/', rtrim(sys_get_temp_dir(), '\\/')).'/'.$prefix.'-'.bin2hex(random_bytes(4));
        $this->assertTrue(mkdir($directory, 0700, true));
        $this->tempDirectories[] = $directory;

        return $directory;
    }

    private function deleteDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            if ($file->isDir() && ! $file->isLink()) {
                @rmdir($file->getPathname());
            } else {
                @unlink($file->getPathname());
            }
        }
        @rmdir($directory);
    }
}
