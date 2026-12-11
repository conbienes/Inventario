<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro (auditoría) de cada cambio de tarjeta en una venta de Bono Regalo:
 * quién lo hizo, cuándo, qué tarjeta se quitó, cuál se puso y por qué.
 *
 * Ejecutar SOLO esta migración:
 *   php artisan migrate --path=database/migrations/2026_12_11_000004_create_br_cambios_tarjeta_table.php
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('br_cambios_tarjeta', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('factura_id'); // facturasBonoR.id es BIGINT con signo
            $table->string('numero_factura', 45);
            $table->unsignedBigInteger('tarjeta_anterior_id');
            $table->string('tarjeta_anterior_numero', 20);
            $table->unsignedBigInteger('tarjeta_nueva_id');
            $table->string('tarjeta_nueva_numero', 20);
            $table->decimal('valor', 10, 2);
            $table->string('estado_bc', 20)->nullable(); // estado de la factura en BC al momento del cambio
            $table->string('motivo', 255);
            $table->unsignedBigInteger('usuario_id');
            $table->timestamps();

            $table->index('factura_id', 'br_cambios_tarjeta_factura_index');
            $table->foreign('factura_id')->references('id')->on('facturasBonoR');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('br_cambios_tarjeta');
    }
};
