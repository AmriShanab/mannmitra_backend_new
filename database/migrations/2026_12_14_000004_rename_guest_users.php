<?php

use App\Support\Nickname;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Gives people who registered as "Guest-xxxxx" a friendly username. */
    public function up(): void
    {
        DB::table('users')->where('role', 'anonymous')->where('name', 'like', 'Guest-%')
            ->orderBy('id')->pluck('id')
            ->each(fn ($id) => DB::table('users')->where('id', $id)->update(['name' => Nickname::generate()]));
    }

    public function down(): void
    {
        // The old random names are not worth restoring.
    }
};
