<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

use function Laravel\Prompts\password;

/**
 * Adds a staff login from the server, e.g. `woodstone:add-user kitchen kitchen --name="Kitchen"`.
 * The password is asked with a hidden prompt. The Users page in the app does the same.
 */
class AddUserCommand extends Command
{
    protected $signature = 'woodstone:add-user {username} {role : waiter, kitchen, cashier, bartender, store_keeper or admin} {--name= : Name shown in the app}';

    protected $description = 'Add a staff login (waiter, kitchen, cashier…) with a hidden password prompt';

    public function handle(): int
    {
        $username = mb_strtolower((string) $this->argument('username'));
        $role = Role::tryFrom(mb_strtolower((string) $this->argument('role')));
        if ($role === null || $role === Role::SuperAdmin) {
            $this->error('Role must be one of: waiter, kitchen, cashier, bartender, store_keeper, admin');

            return self::FAILURE;
        }
        $name = (string) ($this->option('name') ?: ucfirst($username));

        $secret = password(label: 'Password for '.$username, required: true);
        $confirm = password(label: 'Confirm password', required: true);
        $validator = Validator::make(
            ['username' => $username, 'password' => $secret, 'password_confirmation' => $confirm],
            [
                'username' => ['required', 'string', 'min:3', 'max:50', 'regex:/^[a-z0-9._-]+$/', Rule::unique('users', 'username')],
                'password' => ['required', 'string', Password::default(), 'confirmed'],
            ],
        );
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $user = new User(['name' => $name, 'username' => $username]);
        $user->forceFill(['password' => $secret, 'role' => $role, 'is_active' => true, 'must_change_password' => false])->save();
        Audit::record('user.created_cli', $user, ['username' => $username, 'role' => $role->value]);
        $this->info("Added \"{$username}\" ({$role->label()}). Sign in at ".route('login'));

        return self::SUCCESS;
    }
}
