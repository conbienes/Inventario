@extends("theme.$theme.layout")

@push('css')
    @include('BonoRegalo.partials._estilos')
    <style>
        .ct-tarjeta { border: 2px solid var(--br-border); border-radius: 10px; padding: .75rem 1rem; cursor: pointer; transition: border-color .15s, background .15s; }
        .ct-tarjeta:hover { border-color: var(--br-primary); }
        .ct-tarjeta input:checked + .ct-cuerpo, .ct-tarjeta.ct-elegida { background: var(--br-highlight); }
        .ct-tarjeta.ct-elegida { border-color: var(--br-primary); }
        .ct-numero { font-family: SFMono-Regular, Menlo, Consolas, monospace; font-size: 1.05rem; letter-spacing: .04em; }
        .ct-paso { width: 28px; height: 28px; border-radius: 50%; background: var(--br-primary); color: #fff; display: inline-flex; align-items: center; justify-content: center; font-weight: 700; margin-right: .5rem; }
    </style>
@endpush

@section('content')
    <div class="container-fluid">
        <div class="d-flex flex-wrap align-items-center justify-content-between mb-3">
            <div>
                <h3 class="mb-1 font-weight-bold">
                    <i class="fas fa-exchange-alt mr-2 text-primary"></i>Cambiar tarjeta de una venta
                </h3>
                <p class="text-muted mb-0">Para cuando se registró una tarjeta distinta a la que se le entregó al cliente.</p>
            </div>
            <a href="{{ route('BonoRegalo.informesTarjetas', ['numero' => $factura->numero_factura, 'alcance' => 'todos']) }}"
                class="btn btn-outline-secondary">
                <i class="fas fa-arrow-left mr-1"></i> Volver a ventas
            </a>
        </div>

        @if (session('success'))
            <div class="alert alert-success alert-dismissible fade show">
                <i class="fas fa-check-circle mr-2"></i>{{ session('success') }}
                <button type="button" class="close" data-dismiss="alert" aria-label="Cerrar"><span aria-hidden="true">&times;</span></button>
            </div>
        @endif
        @if (session('warning'))
            <div class="alert alert-warning">
                <i class="fas fa-exclamation-triangle mr-2"></i>{{ session('warning') }}
            </div>
        @endif
        @if ($factura->anulada_at)
            <div class="alert alert-danger">
                <i class="fas fa-ban mr-2"></i><strong>VENTA ANULADA</strong> el {{ \Carbon\Carbon::parse($factura->anulada_at)->format('d/m/Y H:i') }}.
                @if ($factura->motivo_anulacion)
                    <div class="mt-1">Motivo: {{ $factura->motivo_anulacion }}</div>
                @endif
                <div class="small mt-1">No cuenta en informes ni se envía a BC.</div>
            </div>
        @endif
        @if ($errors->any())
            <div class="alert alert-danger">
                <i class="fas fa-times-circle mr-2"></i><strong>No se completó la operación:</strong>
                <ul class="mb-0 mt-1">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="row">
            {{-- Datos de la venta --}}
            <div class="col-lg-4 mb-4">
                <div class="card shadow-sm h-100">
                    <div class="card-header bg-primary text-white font-weight-bold">
                        <i class="fas fa-receipt mr-1"></i> Recibo {{ $factura->numero_factura }}
                    </div>
                    <div class="card-body">
                        @php
                            $cliente = $factura->cliente;
                            $nombreCliente = $cliente?->razons ?: trim(collect([$cliente?->nombre, $cliente?->segundo_nombre, $cliente?->apellidos, $cliente?->segundo_apellido])->filter()->implode(' '));
                        @endphp
                        <dl class="mb-0">
                            <dt class="text-muted small">Fecha</dt>
                            <dd>{{ \Carbon\Carbon::parse($factura->fecha)->isoFormat('D MMM YYYY') }}</dd>
                            <dt class="text-muted small">Cliente</dt>
                            <dd>{{ $nombreCliente ?: '—' }} <span class="text-muted">· {{ $cliente?->cedula }}</span></dd>
                            <dt class="text-muted small">Vendió</dt>
                            <dd>{{ $factura->usuario?->nombre ?? '—' }}</dd>
                            <dt class="text-muted small">Total</dt>
                            <dd class="h5 font-weight-bold mb-3">${{ number_format($factura->total, 0, ',', '.') }}</dd>
                            <dt class="text-muted small">Estado en BC</dt>
                            <dd class="mb-0">
                                @if ($factura->estado_bc === 'ENVIADO')
                                    <span class="badge badge-success">Enviado</span>
                                @elseif ($factura->estado_bc === 'ERROR')
                                    <span class="badge badge-danger">Error</span>
                                @else
                                    <span class="badge badge-secondary">Pendiente</span>
                                @endif
                            </dd>
                        </dl>
                        @if ($factura->estado_bc === 'ENVIADO')
                            <div class="alert alert-warning small mt-3 mb-0">
                                <i class="fas fa-info-circle mr-1"></i>
                                Esta venta ya está en BC. El importe no cambia (las tarjetas deben valer lo mismo),
                                pero la descripción del asiento en BC conserva el número de la tarjeta anterior.
                            </div>
                        @endif
                    </div>
                </div>
            </div>

            {{-- Formulario --}}
            <div class="col-lg-8 mb-4">
                @unless($factura->anulada_at)
                <div class="card shadow-sm">
                    <div class="card-body">
                        <form method="POST" action="{{ route('BonoRegalo.cambiarTarjeta', $factura->numero_factura) }}" id="formCambio">
                            @csrf

                            <h6 class="font-weight-bold mb-3"><span class="ct-paso">1</span>¿Qué tarjeta quedó mal registrada?</h6>
                            <div class="row">
                                @foreach ($factura->items as $item)
                                    @if ($item->tarjeta)
                                        <div class="col-md-6 mb-3">
                                            <label class="ct-tarjeta d-flex align-items-center mb-0 w-100 {{ (string) old('tarjeta_anterior') === (string) $item->tarjeta_id || $factura->items->count() === 1 ? 'ct-elegida' : '' }}">
                                                <input type="radio" name="tarjeta_anterior" value="{{ $item->tarjeta_id }}" class="mr-3"
                                                    @checked((string) old('tarjeta_anterior') === (string) $item->tarjeta_id || $factura->items->count() === 1)
                                                    data-valor="{{ (float) $item->tarjeta->valor }}">
                                                <div>
                                                    <div class="ct-numero">{{ $item->tarjeta->numero }}</div>
                                                    <small class="text-muted">Valor ${{ number_format($item->tarjeta->valor, 0, ',', '.') }}</small>
                                                </div>
                                            </label>
                                        </div>
                                    @endif
                                @endforeach
                            </div>

                            <h6 class="font-weight-bold mt-2 mb-2"><span class="ct-paso">2</span>¿Qué tarjeta se le entregó realmente al cliente?</h6>
                            <div class="form-group">
                                <input type="text" name="numero_nueva" value="{{ old('numero_nueva') }}" class="form-control form-control-lg ct-numero"
                                    inputmode="numeric" maxlength="19" autocomplete="off" placeholder="Número de 16 dígitos" required>
                                <small class="text-muted">Debe estar activa (sin vender) y valer lo mismo que la que se reemplaza.</small>
                            </div>

                            <h6 class="font-weight-bold mt-3 mb-2"><span class="ct-paso">3</span>Motivo</h6>
                            <div class="form-group">
                                <textarea name="motivo" rows="2" class="form-control" maxlength="255" required
                                    placeholder="Ej: el cajero escaneó la tarjeta de al lado; el cliente se llevó la terminada en 2768">{{ old('motivo') }}</textarea>
                            </div>

                            <div class="d-flex flex-wrap align-items-center justify-content-between pt-2 border-top">
                                <small class="text-muted mb-2 mb-md-0">
                                    <i class="fas fa-shield-alt mr-1"></i>El cambio queda registrado con tu usuario, la fecha y el motivo.
                                </small>
                                <button type="submit" class="btn btn-primary btn-lg">
                                    <i class="fas fa-exchange-alt mr-1"></i> Cambiar tarjeta
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
                @endunless

                @unless($factura->anulada_at)
                <div class="card shadow-sm mt-4 border-danger">
                    <div class="card-header bg-danger text-white font-weight-bold"><i class="fas fa-ban mr-1"></i> Anular venta</div>
                    <div class="card-body">
                        <p class="small text-muted mb-2">Úsala solo si la venta no debió existir. Las tarjetas vuelven a estar activas y la venta deja de contar en los informes.</p>
                        <form method="POST" action="{{ route('BonoRegalo.anularVenta', $factura->numero_factura) }}"
                            onsubmit="return confirm('¿Anular la venta {{ $factura->numero_factura }}?');">
                            @csrf
                            <div class="form-group">
                                <textarea name="motivo" rows="2" class="form-control" maxlength="255" required placeholder="Motivo de la anulación"></textarea>
                            </div>
                            <div class="text-right">
                                <button type="submit" class="btn btn-danger"><i class="fas fa-ban mr-1"></i> Anular venta</button>
                            </div>
                        </form>
                    </div>
                </div>
                @endunless

                {{-- Historial --}}
                @if ($historial->isNotEmpty())
                    <div class="card shadow-sm mt-4">
                        <div class="card-header font-weight-bold"><i class="fas fa-history mr-1"></i> Cambios hechos en esta venta</div>
                        <div class="table-responsive">
                            <table class="table table-sm mb-0">
                                <thead class="thead-light">
                                    <tr>
                                        <th>Fecha</th>
                                        <th>Quitada</th>
                                        <th>Puesta</th>
                                        <th>Quién</th>
                                        <th>Motivo</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($historial as $h)
                                        <tr>
                                            <td class="text-nowrap">{{ \Carbon\Carbon::parse($h->created_at)->format('Y-m-d H:i') }}</td>
                                            <td class="ct-numero small">{{ $h->tarjeta_anterior_numero }}</td>
                                            <td class="ct-numero small">{{ $h->tarjeta_nueva_numero }}</td>
                                            <td>{{ $h->usuario_nombre ?? $h->usuario_id }}</td>
                                            <td>{{ $h->motivo }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif
            </div>
        </div>
    </div>
@endsection

@push('js')
    <script>
        (function() {
            const form = document.getElementById('formCambio');
            if (!form) return;

            // Resalta la tarjeta elegida
            form.querySelectorAll('input[name="tarjeta_anterior"]').forEach(function(r) {
                r.addEventListener('change', function() {
                    form.querySelectorAll('.ct-tarjeta').forEach(l => l.classList.remove('ct-elegida'));
                    r.closest('.ct-tarjeta').classList.add('ct-elegida');
                });
            });

            // Confirmación antes de cambiar
            form.addEventListener('submit', function(e) {
                const elegida = form.querySelector('input[name="tarjeta_anterior"]:checked');
                const nueva = (form.numero_nueva.value || '').replace(/\D/g, '');
                if (!elegida) return; // la validación del servidor lo explica
                const anterior = elegida.closest('.ct-tarjeta').querySelector('.ct-numero').textContent.trim();
                if (!confirm('¿Cambiar la tarjeta ' + anterior + ' por la ' + nueva + '?\n\n' +
                        'La ' + anterior + ' quedará activa de nuevo y la ' + nueva + ' quedará vendida en este recibo.')) {
                    e.preventDefault();
                }
            });
        })();
    </script>
@endpush
