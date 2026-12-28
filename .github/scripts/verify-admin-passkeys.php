<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;

$root = $argv[1] ?? null;
if (! is_string($root) || $root === '' || ! is_file($root.'/vendor/autoload.php') || ! is_file($root.'/bootstrap/app.php')) {
    fwrite(STDERR, "Usage: php verify-admin-passkeys.php <release-path>\n");
    exit(2);
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$problems = [];
$verified = 0;
User::query()->where('is_admin', true)->chunkById(100, function ($admins) use (&$problems, &$verified): void {
    foreach ($admins as $admin) {
        if ($admin->adminPasskeysEnabled() || $admin->admin_passkey_disabled_at !== null) {
            $verified++;

            continue;
        }

        $problems[] = (string) $admin->email;
    }
});

if ($verified === 0 && $problems === []) {
    fwrite(STDERR, "No admin accounts found.\n");
    exit(1);
}
if ($problems !== []) {
    fwrite(STDERR, 'Admin accounts without an active passkey (or intentional admin_passkey_disabled_at): '.implode(', ', $problems)."\n");
    exit(1);
}

printf("Verified %d admin account(s) with passkeys enabled or intentionally disabled.\n", $verified);
