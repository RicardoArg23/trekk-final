<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CU 20 - Registrar conformidad: el cliente califica por separado la salida (guía, organización
 * y recorrido) y el paquete (servicios y alojamiento), cada uno con su comentario opcional.
 * Las conformidades existentes no se pierden: su valoración y su comentario pasan a los de la
 * salida, y el paquete toma la misma valoración (sin comentario).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conformidades', function (Blueprint $table) {
            $table->renameColumn('valoracion', 'valoracion_salida');
            $table->renameColumn('comentario', 'comentario_salida');
        });

        Schema::table('conformidades', function (Blueprint $table) {
            $table->unsignedTinyInteger('valoracion_paquete')->nullable()->after('comentario_salida');
            $table->text('comentario_paquete')->nullable()->after('valoracion_paquete');
        });

        DB::table('conformidades')->update(['valoracion_paquete' => DB::raw('valoracion_salida')]);
    }

    public function down(): void
    {
        Schema::table('conformidades', function (Blueprint $table) {
            $table->dropColumn(['valoracion_paquete', 'comentario_paquete']);
        });

        Schema::table('conformidades', function (Blueprint $table) {
            $table->renameColumn('valoracion_salida', 'valoracion');
            $table->renameColumn('comentario_salida', 'comentario');
        });
    }
};
