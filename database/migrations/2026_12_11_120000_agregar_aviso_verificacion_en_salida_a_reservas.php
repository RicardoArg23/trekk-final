<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cuándo se le avisó al cliente que su certificado médico, cargado a tiempo pero sin verificar
 * al llegar el límite, se verifica en el punto de encuentro. Se avisa una sola vez por reserva.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservas', function (Blueprint $table) {
            $table->timestamp('fecha_hora_aviso_verificacion_en_salida')->nullable()->after('motivo_cancelacion');
        });
    }

    public function down(): void
    {
        Schema::table('reservas', function (Blueprint $table) {
            $table->dropColumn('fecha_hora_aviso_verificacion_en_salida');
        });
    }
};
