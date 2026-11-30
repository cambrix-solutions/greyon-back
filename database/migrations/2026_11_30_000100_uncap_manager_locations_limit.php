<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The system `Manager` package carried a `locations` limit of 0, which also
 * capped how many destinations one seat may hold, so no Manager could be
 * invited to a destination ("This seat allows at most 0 locations").
 * Creating destinations is already blocked by the missing `locations_create`
 * permission, so the limit becomes unlimited (null).
 */
return new class extends Migration
{
    public function up(): void
    {
        $id = DB::table('packages')->where('name', 'Manager')->where('is_system', true)->value('id');
        if (! $id) {
            return;
        }

        DB::table('package_limits')
            ->where('package_id', $id)
            ->where('resource_key', 'locations')
            ->update(['max_count' => null]);
    }

    public function down(): void
    {
    }
};
