<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Backlog B5: the later exercise that tested the corrective action again.
        Schema::table('findings', function (Blueprint $table) {
            $table->foreignId('retest_exercise_id')->nullable()->constrained('exercises')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('findings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('retest_exercise_id');
        });
    }
};
