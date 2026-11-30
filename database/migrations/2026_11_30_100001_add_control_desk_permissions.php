<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Capabilities of «Mesa de Control» (docs/mesa-de-control.md, section 6).
     * Unlike earlier modules, existing roles receive them by what they
     * already do, so the boards are usable right after the deploy:
     *
     * - control-desk.view-own: the root roles, the Administrador and roles
     *   that attend conversations (conversations.reply);
     * - control-desk.view-team: the root roles, the Administrador, and roles
     *   with organization or department reach that supervise conversations
     *   or consult reports (a personal reach only ever sees its own board);
     * - control-desk.configure: the root roles, the Administrador and global
     *   roles that may change the platform settings (settings.update).
     *
     * No grant is removed and no other permission changes.
     *
     * @var list<string>
     */
    private const NEW_PERMISSIONS = [
        'control-desk.view-own',
        'control-desk.view-team',
        'control-desk.configure',
    ];

    public function up(): void
    {
        DB::transaction(function (): void {
            $now = now();

            foreach (self::NEW_PERMISSIONS as $name) {
                DB::table('permissions')->insertOrIgnore(['name' => $name, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
            }

            $permissionIds = DB::table('permissions')->where('guard_name', 'web')->whereIn('name', self::NEW_PERMISSIONS)->pluck('id', 'name');

            // Roles holding any of the given permissions.
            $holders = fn (array $permissions): Builder => DB::table('role_has_permissions')
                ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
                ->whereIn('permissions.name', $permissions)
                ->select('role_has_permissions.role_id');

            $administration = fn (Builder $roles): Builder => $roles->where('is_root', true)->orWhere('name', 'administrator');

            $grants = [
                'control-desk.view-own' => DB::table('roles')
                    ->where('guard_name', 'web')
                    ->where(fn (Builder $roles) => $administration($roles)->orWhereIn('id', $holders(['conversations.reply'])))
                    ->pluck('id'),
                'control-desk.view-team' => DB::table('roles')
                    ->where('guard_name', 'web')
                    ->where(fn (Builder $roles) => $administration($roles)->orWhere(fn (Builder $reach) => $reach
                        ->whereIn('scope', ['global', 'departments'])
                        ->whereIn('id', $holders(['conversations.supervise', 'reports.view']))))
                    ->pluck('id'),
                'control-desk.configure' => DB::table('roles')
                    ->where('guard_name', 'web')
                    ->where(fn (Builder $roles) => $administration($roles)->orWhere(fn (Builder $global) => $global
                        ->where('scope', 'global')
                        ->whereIn('id', $holders(['settings.update']))))
                    ->pluck('id'),
            ];

            foreach ($grants as $permission => $roleIds) {
                foreach ($roleIds as $roleId) {
                    DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permissionIds[$permission], 'role_id' => $roleId]);
                }
            }
        });

        Cache::forget((string) config('permission.cache.key'));
    }

    /**
     * Reverse the migrations: the permissions are removed with their grants
     * (foreign keys cascade).
     */
    public function down(): void
    {
        DB::transaction(function (): void {
            DB::table('permissions')->where('guard_name', 'web')->whereIn('name', self::NEW_PERMISSIONS)->delete();
        });

        Cache::forget((string) config('permission.cache.key'));
    }
};
