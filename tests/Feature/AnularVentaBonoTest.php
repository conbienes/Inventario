<?php

namespace Tests\Feature;

use App\Actions\BonoRegalo\AnularVentaBono;
use App\Actions\BonoRegalo\CambiarTarjetaVenta;
use App\Models\BonoRegalo\FacturaBonoR;
use App\Services\BonoRegalo\FacturaBCService;
use App\Services\BusinessCentralService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Anulación de ventas de Bono Regalo: tarjetas, pagos, informes y envío a BC. Sin llamadas reales a BC. */
class AnularVentaBonoTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.bc.company_id' => 'EMPRESA-TEST']);

        $this->crearTablas();
    }

    /** Crea (o completa) las tablas que usa el módulo, sin asumir cuáles creó otra prueba. */
    private function crearTablas(): void
    {
        $columnas = [
            'facturasBonoR' => [
                'anulada_at' => fn(Blueprint $t) => $t->timestamp('anulada_at')->nullable(),
                'anulada_por' => fn(Blueprint $t) => $t->unsignedBigInteger('anulada_por')->nullable(),
                'motivo_anulacion' => fn(Blueprint $t) => $t->string('motivo_anulacion', 255)->nullable(),
            ],
            'CargaBC' => [
                'anulada_at' => fn(Blueprint $t) => $t->timestamp('anulada_at')->nullable(),
            ],
            'item_facturaBonoR' => [
                'anulada_at' => fn(Blueprint $t) => $t->timestamp('anulada_at')->nullable(),
            ],
            'payments' => [
                'status' => fn(Blueprint $t) => $t->string('status')->default('paid'),
            ],
        ];

        if (!Schema::hasTable('facturasBonoR')) {
            Schema::create('facturasBonoR', function (Blueprint $t) {
                $t->id();
                $t->string('numero_factura')->nullable();
                $t->date('fecha')->nullable();
                $t->unsignedBigInteger('cliente_id')->nullable();
                $t->decimal('total', 15, 2)->default(0);
                $t->unsignedBigInteger('usuario_id')->nullable();
                $t->string('estado_bc')->default('PENDIENTE');
                $t->integer('bc_intentos')->default(0);
                $t->text('bc_ultimo_error')->nullable();
                $t->nullableTimestamps();
            });
        }
        if (!Schema::hasTable('CargaBC')) {
            Schema::create('CargaBC', function (Blueprint $t) {
                $t->id();
                $t->string('factura')->nullable();
                $t->string('tarjeta')->nullable();
                $t->nullableTimestamps();
            });
        }
        if (!Schema::hasTable('tarjetasBonoR')) {
            Schema::create('tarjetasBonoR', function (Blueprint $t) {
                $t->id();
                $t->string('numero')->nullable();
                $t->string('nit')->nullable();
                $t->decimal('valor', 15, 2)->default(0);
                $t->string('estado')->default('activa');
                $t->nullableTimestamps();
            });
        }
        if (!Schema::hasTable('item_facturaBonoR')) {
            Schema::create('item_facturaBonoR', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('factura_id');
                $t->unsignedBigInteger('tarjeta_id');
                $t->decimal('precio_unitario', 15, 2)->default(0);
                $t->nullableTimestamps();
            });
        }
        if (!Schema::hasTable('payments')) {
            Schema::create('payments', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('invoice_id');
                $t->unsignedBigInteger('method_id')->nullable();
                $t->decimal('amount', 15, 2)->default(0);
                $t->string('status')->default('paid');
                $t->nullableTimestamps();
            });
        }
        if (!Schema::hasTable('bc_lineas_enviadas')) {
            Schema::create('bc_lineas_enviadas', function (Blueprint $t) {
                $t->id();
                $t->bigInteger('factura_id');
                $t->string('clave', 40);
                $t->decimal('importe', 15, 2)->default(0);
                $t->string('bc_system_id', 36)->nullable();
                $t->nullableTimestamps();
            });
        }

        foreach ($columnas as $tabla => $cols) {
            Schema::table($tabla, function (Blueprint $t) use ($tabla, $cols) {
                foreach ($cols as $col => $crear) {
                    if (!Schema::hasColumn($tabla, $col)) {
                        $crear($t);
                    }
                }
            });
        }
    }

    /** Venta con una tarjeta de 100 pagada en efectivo. */
    private function venta(string $estadoBc = 'PENDIENTE'): FacturaBonoR
    {
        $tarjetaId = DB::table('tarjetasBonoR')->insertGetId(['numero' => '4198190000000001', 'valor' => 100, 'estado' => 'inactiva']);
        $numero = 'BR-ANUL-' . random_int(100000, 999999);

        $facturaId = DB::table('facturasBonoR')->insertGetId([
            'numero_factura' => $numero,
            'fecha' => now()->toDateString(),
            'total' => 100,
            'estado_bc' => $estadoBc,
        ]);

        DB::table('item_facturaBonoR')->insert(['factura_id' => $facturaId, 'tarjeta_id' => $tarjetaId, 'precio_unitario' => 100]);
        DB::table('payments')->insert(['invoice_id' => $facturaId, 'method_id' => 1, 'amount' => 100, 'status' => 'paid']);
        DB::table('CargaBC')->insert(['factura' => $numero, 'tarjeta' => '4198190000000001']);

        return FacturaBonoR::findOrFail($facturaId);
    }

    public function test_anula_devuelve_tarjetas_quita_pagos_y_marca_la_venta(): void
    {
        $factura = $this->venta();

        $r = app(AnularVentaBono::class)->handle($factura, 'Venta registrada por error', 1);

        $this->assertFalse($r['enviada_bc']);
        $this->assertNotNull(FacturaBonoR::find($factura->id)->anulada_at);
        $this->assertSame('Venta registrada por error', FacturaBonoR::find($factura->id)->motivo_anulacion);
        $this->assertSame('activa', DB::table('tarjetasBonoR')->value('estado'));
        $this->assertSame('failed', DB::table('payments')->value('status'));
        $this->assertNotNull(DB::table('CargaBC')->value('anulada_at'));
    }

    public function test_anular_marca_las_lineas_para_que_la_tarjeta_se_pueda_volver_a_vender(): void
    {
        $factura = $this->venta();

        app(AnularVentaBono::class)->handle($factura, 'Venta registrada por error', 1);

        // La línea se conserva (historial) pero queda anulada: el UNIQUE de BD es solo sobre líneas vigentes
        $this->assertSame(1, DB::table('item_facturaBonoR')->where('factura_id', $factura->id)->count());
        $this->assertNotNull(DB::table('item_facturaBonoR')->where('factura_id', $factura->id)->value('anulada_at'));
    }

    public function test_si_ya_estaba_en_bc_lo_informa_sin_revertir_nada_en_bc(): void
    {
        $factura = $this->venta('ENVIADO');

        $r = app(AnularVentaBono::class)->handle($factura, 'Duplicada, ya estaba en BC', 1);

        $this->assertTrue($r['enviada_bc']);
        $this->assertNotNull(FacturaBonoR::find($factura->id)->anulada_at);
    }

    public function test_no_se_puede_anular_dos_veces(): void
    {
        $factura = $this->venta();
        app(AnularVentaBono::class)->handle($factura, 'Primera anulación', 1);

        $this->expectException(\DomainException::class);
        app(AnularVentaBono::class)->handle(FacturaBonoR::find($factura->id), 'Segunda anulación', 1);
    }

    public function test_una_venta_anulada_no_se_envia_a_bc(): void
    {
        $factura = $this->venta();
        app(AnularVentaBono::class)->handle($factura, 'Venta registrada por error', 1);

        $bc = $this->mock(BusinessCentralService::class);
        $bc->shouldNotReceive('createCustomJournalLine');
        $bc->shouldNotReceive('findCustomJournalLine');

        $r = app(FacturaBCService::class)->enviar(FacturaBonoR::find($factura->id));

        $this->assertTrue($r['omitida']);
        $this->assertSame('anulada', $r['motivo']);
    }

    public function test_una_venta_anulada_no_permite_cambiar_tarjetas(): void
    {
        $factura = $this->venta();
        app(AnularVentaBono::class)->handle($factura, 'Venta registrada por error', 1);

        $this->expectException(\DomainException::class);
        app(CambiarTarjetaVenta::class)->handle(FacturaBonoR::find($factura->id), 1, '4198190000000002', 'Cambio de tarjeta', 1);
    }
}
