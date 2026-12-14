<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Corrección 9: estado "Pendiente de reubicación" (PENDIENTE_REUBICACION, 21 caracteres).
 * La columna tenía lugar para 20: se amplía a 30.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservas', function (Blueprint $table) {
            $table->string('estado', 30)->change();
        });
    }

    public function down(): void
    {
        Schema::table('reservas', function (Blueprint $table) {
            $table->string('estado', 20)->change();
        });
    }
};
