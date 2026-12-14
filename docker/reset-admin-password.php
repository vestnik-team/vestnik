<?php
declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use PKP\cliTool\CommandLineTool;
use PKP\security\Role;
use PKP\security\Validation;

$password = (string) getenv('OJS_ADMIN_PASSWORD');
if (strlen($password) < 8) {
    fwrite(STDERR, "Set OJS_ADMIN_PASSWORD in .env (at least 8 characters).\n");
    exit(1);
}
if (($argv[1] ?? '') === '--check') {
    exit(0);
}

chdir('/var/www/html');
require 'tools/bootstrap.php';
new CommandLineTool($argv);

// A restored snapshot can have a different admin login from the initial install.
$admins = DB::table('users as u')
    ->join('user_user_groups as m', 'm.user_id', '=', 'u.user_id')
    ->join('user_groups as g', 'g.user_group_id', '=', 'm.user_group_id')
    ->where('g.role_id', Role::ROLE_ID_SITE_ADMIN)
    ->whereNull('g.context_id')
    ->where('u.disabled', false)
    ->whereRaw('(m.date_start IS NULL OR m.date_start <= NOW())')
    ->whereRaw('(m.date_end IS NULL OR m.date_end > NOW())')
    ->distinct()->get(['u.user_id', 'u.username']);

$admin = $admins->count() === 1 ? $admins->first() : $admins->firstWhere('username', '===', getenv('OJS_ADMIN_USER'));
if (!$admin) {
    throw new RuntimeException('Cannot identify an active site administrator. Check OJS_ADMIN_USER in .env.');
}

$hash = Validation::encryptCredentials($admin->username, $password);
$updated = DB::table('users')->where('user_id', $admin->user_id)->update([
    'password' => $hash,
    'must_change_password' => false,
]);
if ($updated !== 1) {
    throw new RuntimeException('Could not update the site administrator password.');
}
printf("Applied OJS_ADMIN_PASSWORD to site administrator %s.\n", $admin->username);
