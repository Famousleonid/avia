<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const KEY = 'access.disposition_report';

    public function up(): void
    {
        $roles = DB::table('roles')->whereIn('name', ['Admin', 'Manager'])->orderBy('id')->pluck('id');

        DB::table('project_settings')->insertOrIgnore([
            'key' => self::KEY,
            'value' => json_encode(['role_ids' => $roles->map(fn ($id) => (int) $id)->all()], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('project_settings')->where('key', self::KEY)->delete();
    }
};
