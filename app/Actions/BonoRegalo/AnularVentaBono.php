<?php

namespace App\Actions\BonoRegalo;

use App\Models\BonoRegalo\FacturaBonoR;
use App\Models\BonoRegalo\Payment;
use App\Models\BonoRegalo\TarjetaBonoR;
use Illuminate\Support\Facades\DB;

/**
 * Anula una venta de Bono Regalo (solo administradores; la validación de permiso va en el controlador).
 *
 * - Las tarjetas vuelven a estar activas para venderse de nuevo.
 * - Los pagos quedan como "failed", que es lo que usa Payment::exitosos(): dejan de sumar en
 *   informes, resúmenes y cierres sin borrar el registro.
 * - La venta y sus líneas de CargaBC quedan marcadas con fecha de anulación; FacturaBCService
 *   ya no la envía a BC.
 *
 * Si la venta ya estaba en BC, este proceso NO borra el asiento allí: solo avisa (y devuelve
 * `enviada_bc`) para que contabilidad la elimine en Business Central y no se cargue dos veces.
 *
 * @throws \DomainException  regla de negocio, el mensaje es para el usuario
 */
class AnularVentaBono
{
    public function handle(FacturaBonoR $factura, string $motivo, int $usuarioId): array
    {
        return DB::transaction(function () use ($factura, $motivo, $usuarioId) {
            // Bloquear la venta: evita dos anulaciones simultáneas o una anulación mientras se envía a BC
            $venta = FacturaBonoR::whereKey($factura->id)->lockForUpdate()->firstOrFail();

            if ($venta->anulada_at) {
                throw new \DomainException('Esta venta ya está anulada desde el ' . $venta->anulada_at->format('d/m/Y H:i') . '.');
            }

            $enviadaBC = $venta->estado_bc === 'ENVIADO'
                || DB::table('bc_lineas_enviadas')->where('factura_id', $venta->id)->exists();

            $ahora = now();

            // 1) Tarjetas de la venta: vuelven al inventario
            $tarjetaIds = DB::table('item_facturaBonoR')->where('factura_id', $venta->id)->pluck('tarjeta_id');
            if ($tarjetaIds->isNotEmpty()) {
                TarjetaBonoR::whereIn('id', $tarjetaIds)->lockForUpdate()->get();
                TarjetaBonoR::whereIn('id', $tarjetaIds)->update(['estado' => 'activa', 'updated_at' => $ahora]);
            }
            // Las líneas quedan marcadas: así la tarjeta se puede volver a vender (el UNIQUE es solo
            // sobre líneas vigentes, ver migración 2026_12_16_000001) y se conserva el historial
            DB::table('item_facturaBonoR')->where('factura_id', $venta->id)->update(['anulada_at' => $ahora, 'updated_at' => $ahora]);

            // 2) Pagos: dejan de contar como venta efectiva
            Payment::where('invoice_id', $venta->id)->update(['status' => 'failed', 'updated_at' => $ahora]);

            // 3) Copia desnormalizada que usan informes y exportaciones
            DB::table('CargaBC')
                ->where('factura', $venta->numero_factura)
                ->whereNull('anulada_at')
                ->update(['anulada_at' => $ahora, 'updated_at' => $ahora]);

            // 4) La venta queda marcada (no se borra: se conserva el historial)
            $venta->forceFill([
                'anulada_at' => $ahora,
                'anulada_por' => $usuarioId,
                'motivo_anulacion' => mb_substr($motivo, 0, 255),
            ])->save();

            return [
                'numero' => (string) $venta->numero_factura,
                'enviada_bc' => $enviadaBC,
                'anulada_at' => $ahora->format('d/m/Y H:i'),
            ];
        }, 3);
    }
}
