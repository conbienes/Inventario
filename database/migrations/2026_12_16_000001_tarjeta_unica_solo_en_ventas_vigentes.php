<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Una tarjeta anulada debe poder venderse otra vez.
 *
 * Antes: UNIQUE(tarjeta_id) en item_facturaBonoR. Al anular una venta la tarjeta vuelve a "activa",
 * pero la línea de la venta anulada se conserva (historial), así que la nueva venta fallaba con
 * "Duplicate entry ... item_facturabonor_tarjeta_id_unique".
 *
 * Ahora: la línea guarda anulada_at y la regla es "una tarjeta solo puede estar en UNA venta vigente",
 * con una columna calculada (tarjeta_id si la línea no está anulada, NULL si lo está) y UNIQUE sobre ella.
 * MariaDB permite varios NULL en un UNIQUE, así que las líneas anuladas no estorban.
 *
 * Ejecutar SOLO esta migración:
 *   php artisan migrate --path=database/migrations/2026_12_16_000001_tarjeta_unica_solo_en_ventas_vigentes.php
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('item_facturaBonoR', 'anulada_at')) {
            DB::statement('ALTER TABLE item_facturaBonoR ADD COLUMN anulada_at TIMESTAMP NULL DEFAULT NULL');
        }

        // Líneas de ventas que ya se anularon antes de este cambio
        DB::statement('UPDATE item_facturaBonoR i JOIN facturasBonoR f ON f.id = i.factura_id
                       SET i.anulada_at = f.anulada_at
                       WHERE f.anulada_at IS NOT NULL AND i.anulada_at IS NULL');

        if (!Schema::hasColumn('item_facturaBonoR', 'tarjeta_vigente')) {
            DB::statement('ALTER TABLE item_facturaBonoR
                ADD COLUMN tarjeta_vigente BIGINT UNSIGNED AS (IF(anulada_at IS NULL, tarjeta_id, NULL)) PERSISTENT');
        }

        $indices = collect(DB::select('SHOW INDEX FROM item_facturaBonoR'))->pluck('Key_name')->unique();

        // La FK de tarjeta_id necesita un índice propio antes de quitar el UNIQUE
        if (!$indices->contains('item_facturabonor_tarjeta_id_index')) {
            DB::statement('ALTER TABLE item_facturaBonoR ADD INDEX item_facturabonor_tarjeta_id_index (tarjeta_id)');
        }
        if ($indices->contains('item_facturabonor_tarjeta_id_unique')) {
            DB::statement('ALTER TABLE item_facturaBonoR DROP INDEX item_facturabonor_tarjeta_id_unique');
        }
        if (!$indices->contains('item_facturabonor_tarjeta_vigente_unique')) {
            DB::statement('ALTER TABLE item_facturaBonoR ADD UNIQUE INDEX item_facturabonor_tarjeta_vigente_unique (tarjeta_vigente)');
        }
    }

    public function down(): void
    {
        // Solo se puede volver al UNIQUE(tarjeta_id) si ninguna tarjeta se revendió tras anularse
        DB::statement('ALTER TABLE item_facturaBonoR DROP INDEX item_facturabonor_tarjeta_vigente_unique');
        DB::statement('ALTER TABLE item_facturaBonoR DROP COLUMN tarjeta_vigente');
        DB::statement('ALTER TABLE item_facturaBonoR ADD UNIQUE INDEX item_facturabonor_tarjeta_id_unique (tarjeta_id)');
        DB::statement('ALTER TABLE item_facturaBonoR DROP INDEX item_facturabonor_tarjeta_id_index');
        DB::statement('ALTER TABLE item_facturaBonoR DROP COLUMN anulada_at');
    }
};
