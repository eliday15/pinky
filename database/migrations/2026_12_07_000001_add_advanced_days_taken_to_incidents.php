<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adelantar vacaciones del próximo año (Luis 2026-12-03).
 *
 * `advanced_days_taken` guarda cuántos días de la vacación aprobada se le
 * adelantaron al colaborador (quedan como deuda en
 * employees.vacation_days_advanced), para dejar rastro y devolverlos exactos si
 * la incidencia se elimina.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('incidents', 'advanced_days_taken')) {
            return;
        }

        Schema::table('incidents', function (Blueprint $table) {
            $table->unsignedInteger('advanced_days_taken')->default(0)->after('reserved_days_taken');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('incidents', 'advanced_days_taken')) {
            Schema::table('incidents', function (Blueprint $table) {
                $table->dropColumn('advanced_days_taken');
            });
        }
    }
};
