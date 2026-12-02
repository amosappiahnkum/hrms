<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * employees.card_token: the code behind a staff ID card's QR (scan/{token}). Kept apart from `uuid`, which is in every
 * HRMS screen address and API answer, so only the card carries it. Every staff member gets one now (no staff cards
 * were printed with the old code); new staff get one when added (Employee::booted).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->uuid('card_token')->nullable()->unique()->after('uuid');
        });

        // Walked by id (not offset pages): filling card_token must not move later rows out of reach (fixed 2026-12-02).
        DB::table('employees')->whereNull('card_token')->select('id')->lazyById()
            ->each(fn (object $row) => DB::table('employees')->where('id', $row->id)->update(['card_token' => (string) Str::uuid()]));
    }

    public function down(): void
    {
        Schema::table('employees', fn (Blueprint $table) => $table->dropColumn('card_token'));
    }
};
