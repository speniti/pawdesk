<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->string('email')->nullable(false)->change();
        });
    }

    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            // Minimum data at first contact (#223): the composite unique
            // index on [tenant_id, email] survives the SQLite table rebuild
            // and keeps treating NULLs as distinct, so email-less customers
            // never collide.
            $table->string('email')->nullable()->change();
        });
    }
};
