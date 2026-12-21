<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\IpRule;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RoleAndUserSeeder extends Seeder
{
    public function run(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $permissions = [
            'files.view',
            'files.upload',
            'files.delete',
            'folders.manage',
            'chat.post',
            'forum.post',
            'forum.moderate',
            'users.manage',
            'admins.manage',
            'ip.manage',
        ];

        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $superAdminRole = Role::findOrCreate(UserRole::SuperAdmin->value, 'web');
        $adminRole = Role::findOrCreate(UserRole::Admin->value, 'web');
        $userRole = Role::findOrCreate(UserRole::User->value, 'web');

        $superAdminRole->syncPermissions($permissions);

        $adminRole->syncPermissions([
            'files.view',
            'files.upload',
            'files.delete',
            'folders.manage',
            'chat.post',
            'forum.post',
            'forum.moderate',
            'users.manage',
        ]);

        $userRole->syncPermissions([
            'files.view',
            'chat.post',
            'forum.post',
        ]);

        $accounts = [
            [
                'username' => 'yushie31ph',
                'name' => 'yushie31ph',
                'password' => 'Allawan31-',
                'role' => UserRole::SuperAdmin->value,
            ],
            [
                'username' => 'yushie31ph1',
                'name' => 'yushie31ph1',
                'password' => 'Allawan31-',
                'role' => UserRole::Admin->value,
            ],
            [
                'username' => 'gianne',
                'name' => 'Gianne',
                'password' => 'gianne123',
                'role' => UserRole::User->value,
            ],
            [
                'username' => 'vanallen',
                'name' => 'Vanallen',
                'password' => 'vanallen123',
                'role' => UserRole::User->value,
            ],
            [
                'username' => 'netaniah',
                'name' => 'Netaniah',
                'password' => 'netaniah123',
                'role' => UserRole::User->value,
            ],
        ];

        $superAdmin = null;

        foreach ($accounts as $account) {
            $user = User::query()->updateOrCreate(
                ['username' => $account['username']],
                [
                    'name' => $account['name'],
                    'email' => null,
                    'password' => Hash::make($account['password']),
                ]
            );

            $user->forceFill(['email_verified_at' => $user->email_verified_at ?? now()])->save();
            $user->syncRoles([$account['role']]);

            if ($account['role'] === UserRole::SuperAdmin->value) {
                $superAdmin = $user;
            }
        }

        Setting::setValue('app_name', 'Cavern of Gianne');
        if (Setting::getValue('ip_mode') === null) {
            Setting::setValue('ip_mode', 'blocklist');
        }

        if (app()->isLocal() && $superAdmin !== null) {
            IpRule::firstOrCreate(
                ['ip_address' => '127.0.0.1'],
                [
                    'label' => 'Localhost (IPv4)',
                    'status' => 'allowed',
                    'reason' => 'Seeded for local development',
                    'created_by' => $superAdmin->id,
                ]
            );

            IpRule::firstOrCreate(
                ['ip_address' => '::1'],
                [
                    'label' => 'Localhost (IPv6)',
                    'status' => 'allowed',
                    'reason' => 'Seeded for local development',
                    'created_by' => $superAdmin->id,
                ]
            );
        }
    }
}
