<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')
            ->whereNotNull('tenant_id')
            ->orderBy('id')
            ->chunkById(100, function ($users): void {
                foreach ($users as $user) {
                    $roleName = $user->role === 'super_admin' ? 'member' : ($user->role ?: 'member');

                    DB::table('roles')->insertOrIgnore([
                        'house_id' => $user->tenant_id,
                        'name' => $roleName,
                        'guard_name' => 'web',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    $roleId = DB::table('roles')
                        ->where('house_id', $user->tenant_id)
                        ->where('name', $roleName)
                        ->where('guard_name', 'web')
                        ->value('id');

                    DB::table('house_user')->insertOrIgnore([
                        'user_id' => $user->id,
                        'house_id' => $user->tenant_id,
                        'role_id' => $roleId,
                        'model_type' => User::class,
                    ]);
                }
            });
    }

    public function down(): void
    {
        // Preserve migrated role assignments; the preceding package-table rollback is the destructive boundary.
    }
};
