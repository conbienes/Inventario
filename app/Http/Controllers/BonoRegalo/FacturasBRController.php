<?php

namespace App\Http\Controllers\BonoRegalo;

use App\Actions\BonoRegalo\CambiarTarjetaVenta;
use App\Actions\BonoRegalo\RegistrarVentaBono;
use App\Http\Requests\BonoRegalo\CambiarTarjetaRequest;
use App\Models\BonoRegalo\FacturaBonoR;
use Illuminate\Support\Facades\DB;
use App\Exports\FacturasBRMultiExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\BonoRegalo\FiltrosRequest;
use App\Http\Requests\BonoRegalo\VentaBonoRequest;
use App\Models\BonoRegalo\CargaBC;
use App\Models\BonoRegalo\ClienteBonoR;
use App\Models\BonoRegalo\PaymentMethod;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Maatwebsite\Excel\Facades\Excel;

class FacturasBRController extends Controller
{
    public function index()
    {
        // Las tarjetas se buscan por AJAX (buscarTarjetasBR); aquí solo los métodos de pago
        $paymentMethods = PaymentMethod::all();

        return view('BonoRegalo.Facturas.index', compact('paymentMethods'));
    }

    public function store(VentaBonoRequest $request, RegistrarVentaBono $registrarVenta)
    {
        try {
            $factura = $registrarVenta->handle(
                ClienteBonoR::findOrFail($request->cliente),
                array_map('intval', $request->tarjetas),
                $request->payments,
                (int) Auth::id(),
            );

            return redirect()
                ->route('BonoRegalo.IndexFacturas')
                ->with('success', "Recibo De Caja # {$factura->numero_factura} creado correctamente.");
        } catch (\DomainException $e) {
            // Reglas de negocio: el mensaje es para el usuario
            return back()->with('error', $e->getMessage())->withInput();
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'No se pudo registrar la venta. Intenta de nuevo o contacta a soporte.')->withInput();
        }
    }

    /** Buscar facturas (agrupadas por número). El cajero ve sus ventas; el administrador, todas. */
    public function informesTarjetas(FiltrosRequest $request)
    {
        // Alcance: "mios" (solo recibos del usuario) o "todos". Por defecto: el administrador ve todos y el resto los suyos.
        $esAdmin = Gate::allows('bono-regalo.admin');
        $alcance = in_array($request->input('alcance'), ['mios', 'todos'], true)
            ? $request->input('alcance')
            : ($esAdmin ? 'todos' : 'mios');

        $base = CargaBC::query()
            ->when($alcance === 'mios', fn($q) => $q->where('idEmpleado', Auth::id()));

        $hayFiltros = collect($request->only(['fecha_inicio', 'fecha_fin', 'numero', 'cedula']))->filter()->isNotEmpty();

        // Sin filtros: ventas de hoy
        $base->when(!$hayFiltros, fn($q) => $q->where('fecha', now()->toDateString()))
            ->when($request->filled('numero'), fn($q) => $q->where('factura', 'like', '%' . $request->numero . '%'))
            ->when($request->filled('cedula'), fn($q) => $q->where('cedula', 'like', '%' . $request->cedula . '%'))
            ->when($request->filled('fecha_inicio'), fn($q) => $q->where('fecha', '>=', Carbon::parse($request->fecha_inicio)->toDateString()))
            ->when($request->filled('fecha_fin'), fn($q) => $q->where('fecha', '<=', Carbon::parse($request->fecha_fin)->toDateString()));

        // Columnas ordenables (sobre los agregados)
        $sortMap = [
            'factura' => 'factura',
            'tarjeta' => 'tarjetas',
            'fecha' => 'fecha_min',
            'cedula' => 'cedula_min',
            'valor_tarjeta' => 'valor_total',
            'valor_total' => 'valor_total',
        ];
        $sortColumn = $sortMap[$request->get('sort', 'fecha')] ?? 'fecha_min';
        $direction = strtolower($request->get('direction', 'desc'));

        // Agrupado por factura (MIN/SUM evitan problemas con ONLY_FULL_GROUP_BY)
        $facturas = $base
            ->selectRaw("
                factura,
                GROUP_CONCAT(tarjeta ORDER BY tarjeta SEPARATOR ', ') AS tarjetas,
                MIN(fecha) AS fecha_min,
                MIN(cedula) AS cedula_min,
                SUM(valor_tarjeta) AS valor_total,
                MAX(anulada_at) AS anulada_at,
                MIN(id) AS id_ref
            ")
            ->groupBy('factura')
            ->orderBy($sortColumn, $direction)
            ->paginate(10)
            ->appends($request->query());

        return view('BonoRegalo.Facturas.BuscarFacturas', compact('facturas', 'alcance'));
    }

    /** Pantalla para cambiar la tarjeta equivocada de una venta (solo administradores) */
    public function formCambiarTarjeta(string $numero)
    {
        abort_unless(Gate::allows('bono-regalo.admin'), 403);

        $factura = FacturaBonoR::with(['cliente', 'usuario', 'items.tarjeta'])->where('numero_factura', $numero)->firstOrFail();

        $historial = DB::table('br_cambios_tarjeta as c')
            ->leftJoin('empleados as e', 'e.id', '=', 'c.usuario_id')
            ->where('c.factura_id', $factura->id)
            ->orderByDesc('c.created_at')
            ->get(['c.*', 'e.nombre as usuario_nombre']);

        return view('BonoRegalo.Facturas.cambiarTarjeta', compact('factura', 'historial'));
    }

    public function cambiarTarjeta(CambiarTarjetaRequest $request, string $numero, CambiarTarjetaVenta $cambiarTarjeta)
    {
        $factura = FacturaBonoR::where('numero_factura', $numero)->firstOrFail();

        try {
            $r = $cambiarTarjeta->handle(
                $factura,
                (int) $request->tarjeta_anterior,
                $request->numero_nueva,
                $request->motivo,
                (int) Auth::id(),
            );
        } catch (\DomainException $e) {
            return back()->withErrors(['cambio' => $e->getMessage()])->withInput();
        } catch (\Throwable $e) {
            report($e);

            return back()->withErrors(['cambio' => 'No se pudo hacer el cambio. Intenta de nuevo o contacta a soporte.'])->withInput();
        }

        return redirect()
            ->route('BonoRegalo.formCambiarTarjeta', $numero)
            ->with('success', "Listo: en el recibo {$numero} la tarjeta {$r['anterior']} se cambió por la {$r['nueva']}. "
                . "La tarjeta {$r['anterior']} quedó activa de nuevo.");
    }

    /**
     * Anula una venta (solo administradores). Si ya estaba en BC, avisa para que contabilidad la elimine allá.
     */
    public function anularVenta(Request $request, string $numero, \App\Actions\BonoRegalo\AnularVentaBono $anular)
    {
        abort_unless(Gate::allows('bono-regalo.admin'), 403);

        $request->merge(['motivo' => trim((string) $request->input('motivo'))]);
        $request->validate([
            'motivo' => 'required|string|min:5|max:255',
        ], [
            'motivo.required' => 'Escribe el motivo de la anulación.',
            'motivo.min' => 'El motivo es muy corto: explica brevemente por qué se anula.',
            'motivo.max' => 'El motivo no puede superar 255 caracteres.',
        ]);

        $factura = FacturaBonoR::where('numero_factura', $numero)->firstOrFail();

        try {
            $r = $anular->handle($factura, $request->motivo, (int) Auth::id());
        } catch (\DomainException $e) {
            return back()->withErrors(['anulacion' => $e->getMessage()])->withInput();
        } catch (\Throwable $e) {
            report($e);

            return back()->withErrors(['anulacion' => 'No se pudo anular la venta. Intenta de nuevo o contacta a soporte.'])->withInput();
        }

        $mensaje = "La venta {$r['numero']} quedó ANULADA el {$r['anulada_at']}. Las tarjetas volvieron a estar activas.";
        if ($r['enviada_bc']) {
            $mensaje .= ' ⚠ Esta venta YA estaba cargada en Business Central: avisa a contabilidad para que la elimine allá y no se cargue dos veces.';
        }

        return redirect()
            ->route('BonoRegalo.formCambiarTarjeta', $numero)
            ->with($r['enviada_bc'] ? 'warning' : 'success', $mensaje);
    }

    public function exportarExcel(FiltrosRequest $request)
    {
        $from = $request->input('from', now()->toDateString());
        $to = $request->input('to', $from);

        return Excel::download(new FacturasBRMultiExport(new Request(['from' => $from, 'to' => $to])), 'facturas_br.xlsx');
    }
}
