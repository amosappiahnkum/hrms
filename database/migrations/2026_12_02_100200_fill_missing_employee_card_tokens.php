<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Gives a card code to every staff member still without one. 2026_12_02_100000 paged by offset while filling the very
 * column it filtered on, so it skipped everyone after the first 1,000 (54 staff in production). Walked by id here, so
 * filling a row can't move the next one out of reach. Codes already given are kept (cards may carry them).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('employees')->whereNull('card_token')->select('id')->lazyById()
            ->each(fn (object $row) => DB::table('employees')->where('id', $row->id)->update(['card_token' => (string) Str::uuid()]));
    }

    public function down(): void
    {
        // Nothing to undo: the codes stay with their staff.
    }
};
