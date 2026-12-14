<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Anulación de ventas de Bono Regalo (solo administradores).
 * - facturasBonoR: cuándo se anuló, quién y el motivo.
 * - CargaBC: fecha de anulación en cada línea, para que los informes y exportaciones la excluyan.
 *
 * Ejecutar SOLO esta migración:
 *   php artisan migrate --path=database/migrations/2026_12_14_000001_add_anulacion_ventas_bono_regalo.php
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('facturasBonoR', function (Blueprint $table) {
            if (!Schema::hasColumn('facturasBonoR', 'anulada_at')) {
                $table->timestamp('anulada_at')->nullable();
                $table->unsignedBigInteger('anulada_por')->nullable();
                $table->string('motivo_anulacion', 255)->nullable();
            }
        });

        Schema::table('CargaBC', function (Blueprint $table) {
            if (!Schema::hasColumn('CargaBC', 'anulada_at')) {
                $table->timestamp('anulada_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('CargaBC', function (Blueprint $table) {
            if (Schema::hasColumn('CargaBC', 'anulada_at')) {
                $table->dropColumn('anulada_at');
            }
        });

        Schema::table('facturasBonoR', function (Blueprint $table) {
            foreach (['anulada_at', 'anulada_por', 'motivo_anulacion'] as $col) {
                if (Schema::hasColumn('facturasBonoR', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
