<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Some authors have a single name only (e.g. "Mehr-un-Nisa", or a consortium),
 * which Europe PMC and CrossRef give as a last or full name without a first one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('authors', function (Blueprint $table) {
            $table->string('first_name', 150)->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('authors')
            ->whereNull('first_name')
            ->update(['first_name' => DB::raw("COALESCE(full_name, last_name, '')")]);

        Schema::table('authors', function (Blueprint $table) {
            $table->string('first_name', 150)->nullable(false)->change();
        });
    }
};
