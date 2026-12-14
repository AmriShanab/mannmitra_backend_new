<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('therapist_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('qualification')->nullable();
            $table->string('languages')->nullable();
            $table->text('bio')->nullable();
            $table->timestamps();
        });

        // One working window per weekday (0 = Sunday), Indian time.
        Schema::create('therapist_hours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedTinyInteger('weekday');
            $table->string('start_time', 5);
            $table->string('end_time', 5);
            $table->unique(['user_id', 'weekday']);
        });

        // While someone is paying, their chosen slot is reserved until this time.
        Schema::table('appointments', function (Blueprint $table) {
            $table->timestamp('held_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropColumn('held_until');
        });
        Schema::dropIfExists('therapist_hours');
        Schema::dropIfExists('therapist_profiles');
    }
};
