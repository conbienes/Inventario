<?php

namespace App\Actions\BonoRegalo;

use App\Models\BonoRegalo\FacturaBonoR;
use App\Models\BonoRegalo\TarjetaBonoR;
use Illuminate\Support\Facades\DB;

/**
 * Corrige una venta en la que se registró la tarjeta equivocada:
 * la tarjeta anterior vuelve a estar activa y la nueva queda vendida en la misma venta.
 *
 * Solo se permite si ambas tarjetas valen lo mismo, para que el total, los pagos y el
 * importe enviado a BC no cambien. Todo ocurre en una transacción y queda registrado
 * en br_cambios_tarjeta (quién, cuándo, qué tarjetas y por qué).
 *
 * @throws \DomainException  regla de negocio, el mensaje es para el usuario
 */
class CambiarTarjetaVenta
{
    public function handle(FacturaBonoR $factura, int $tarjetaAnteriorId, string $numeroNueva, string $motivo, int $usuarioId): array
    {
        return DB::transaction(function () use ($factura, $tarjetaAnteriorId, $numeroNueva, $motivo, $usuarioId) {
            if ($factura->anulada_at) {
                throw new \DomainException('Esta venta está anulada: no se pueden cambiar sus tarjetas.');
            }

            $item = DB::table('item_facturaBonoR')
                ->where('factura_id', $factura->id)
                ->where('tarjeta_id', $tarjetaAnteriorId)
                ->lockForUpdate()
                ->first();

            if (!$item) {
                throw new \DomainException('La tarjeta seleccionada no pertenece a esta venta.');
            }

            $nueva = TarjetaBonoR::where('numero', $numeroNueva)->first();
            if (!$nueva) {
                throw new \DomainException("No existe ninguna tarjeta con el número {$numeroNueva}. Verifica el número o cárgala primero en Tarjetas.");
            }
            if ($nueva->id === $tarjetaAnteriorId) {
                throw new \DomainException('La tarjeta nueva es la misma que ya tiene la venta.');
            }

            // Bloquear las dos tarjetas (en orden de id para no cruzarse con una venta simultánea)
            $tarjetas = TarjetaBonoR::whereIn('id', [$tarjetaAnteriorId, $nueva->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $anterior = $tarjetas[$tarjetaAnteriorId];
            $nueva = $tarjetas[$nueva->id];

            $ventaNueva = DB::table('item_facturaBonoR as i')
                ->join('facturasBonoR as f', 'f.id', '=', 'i.factura_id')
                ->where('i.tarjeta_id', $nueva->id)
                ->whereNull('f.anulada_at')   // si estuvo en una venta anulada, está libre
                ->value('f.numero_factura');
            if ($ventaNueva) {
                throw new \DomainException("La tarjeta {$nueva->numero} ya está vendida en el recibo {$ventaNueva}.");
            }
            if ($nueva->estado !== 'activa') {
                throw new \DomainException("La tarjeta {$nueva->numero} no está activa, así que no se puede vender.");
            }

            $fmt = fn($v) => '$' . number_format((float) $v, 0, ',', '.');
            if (round((float) $nueva->valor, 2) !== round((float) $anterior->valor, 2)) {
                throw new \DomainException(
                    "La tarjeta nueva vale {$fmt($nueva->valor)} y la registrada vale {$fmt($anterior->valor)}. "
                    . 'Deben valer lo mismo para no cambiar el total ni los pagos de la venta.'
                );
            }

            $ahora = now();

            // 1) La venta queda con la tarjeta correcta (el precio no cambia: mismo valor)
            DB::table('item_facturaBonoR')->where('id', $item->id)->update(['tarjeta_id' => $nueva->id, 'updated_at' => $ahora]);

            // 2) Copia desnormalizada que usan informes e impresión
            DB::table('CargaBC')
                ->where('factura', $factura->numero_factura)
                ->where('tarjeta', $anterior->numero)
                ->update(['tarjeta' => $nueva->numero, 'updated_at' => $ahora]);

            // 3) Si la línea de esa tarjeta ya entró a BC, se reasigna para que un reintento no la duplique
            DB::table('bc_lineas_enviadas')
                ->where('factura_id', $factura->id)
                ->where('clave', "DET:{$anterior->id}")
                ->update(['clave' => "DET:{$nueva->id}", 'updated_at' => $ahora]);

            // 4) Estados: la equivocada vuelve al inventario, la correcta queda vendida
            TarjetaBonoR::whereKey($anterior->id)->update(['estado' => 'activa']);
            TarjetaBonoR::whereKey($nueva->id)->update(['estado' => 'inactiva']);

            // 5) Auditoría
            DB::table('br_cambios_tarjeta')->insert([
                'factura_id' => $factura->id,
                'numero_factura' => $factura->numero_factura,
                'tarjeta_anterior_id' => $anterior->id,
                'tarjeta_anterior_numero' => (string) $anterior->numero,
                'tarjeta_nueva_id' => $nueva->id,
                'tarjeta_nueva_numero' => (string) $nueva->numero,
                'valor' => $anterior->valor,
                'estado_bc' => $factura->estado_bc,
                'motivo' => $motivo,
                'usuario_id' => $usuarioId,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);

            return [
                'anterior' => (string) $anterior->numero,
                'nueva' => (string) $nueva->numero,
                'estado_bc' => $factura->estado_bc,
            ];
        }, 3);
    }
}
