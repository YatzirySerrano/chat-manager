<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * team-chat.internal-channel.write («Escribir a analistas por Chat
     * interno»): field staff with a user account write their requests from
     * the platform when WhatsApp is down, through a connection of the
     * «Chat interno» channel. Only the root roles receive it; nobody else
     * gains anything until an administrator grants it, so nothing changes
     * on deploy.
     */
    private const PERMISSION = 'team-chat.internal-channel.write';

    public function up(): void
    {
        DB::transaction(function (): void {
            $now = now();

            DB::table('permissions')->insertOrIgnore(['name' => self::PERMISSION, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);

            $permissionId = DB::table('permissions')->where('guard_name', 'web')->where('name', self::PERMISSION)->value('id');

            foreach (DB::table('roles')->where('guard_name', 'web')->where('is_root', true)->pluck('id') as $roleId) {
                DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $roleId]);
            }
        });

        Cache::forget((string) config('permission.cache.key'));
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            DB::table('permissions')->where('guard_name', 'web')->where('name', self::PERMISSION)->delete();
        });

        Cache::forget((string) config('permission.cache.key'));
    }
};
