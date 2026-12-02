<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function down(): void
    {
        Schema::table('appointments', static function (Blueprint $table): void {
            $table->dropIndex(['status', 'start_time']);
        });
    }

    public function up(): void
    {
        Schema::table('appointments', static function (Blueprint $table): void {
            $table->index(['status', 'start_time']);
        });
    }
};
