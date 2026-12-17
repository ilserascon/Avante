<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\CotizacionInventarioService;
use Illuminate\Http\Request;
use App\Models\Cotizacion;
use App\Models\Insumo;
use App\Models\Producto;
use App\Models\TipoInsumo;
use App\Models\TipoProducto;
use Barryvdh\DomPDF\Facade\Pdf; // Usa la facade de DomPDF
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;

class CotizacionController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            $user = auth()->user();
            if (!$user || !$user->puedeEditarCotizacion()) {
                abort(403, 'No tienes permiso para crear o editar cotizaciones.');
            }

            return $next($request);
        })->only(['create', 'store', 'edit', 'update']);

        $this->middleware(function ($request, $next) {
            $user = auth()->user();
            if (!$user || !$user->puedeGestionarEstatusCotizacion()) {
                abort(403, 'No tienes permiso para cambiar el estatus de cotizaciones.');
            }

            return $next($request);
        })->only(['cambiarEstatus']);
    }

    public function index(Request $request)
    {
        $query = Cotizacion::query()->with(['cliente', 'creadoPor']);

        if ($request->filled('fecha_inicio')) {
            $query->whereDate('fecha', '>=', $request->input('fecha_inicio'));
        }
        if ($request->filled('fecha_fin')) {
            $query->whereDate('fecha', '<=', $request->input('fecha_fin'));
        }
        if ($request->filled('estatus')) {
            $query->where('estatus', $request->input('estatus'));
        }

        if ($request->filled('folio')) {
            $digitos = preg_replace('/\D/', '', trim($request->input('folio')));
            if ($digitos !== '') {
                $query->whereRaw("LPAD(cotizaciones.id, 5, '0') LIKE ?", ['%' . $digitos . '%']);
            }
        }

        if ($request->filled('cliente')) {
            $cliente = trim($request->input('cliente'));
            $query->whereHas('cliente', function ($q) use ($cliente) {
                $q->where('nombre', 'like', '%' . $cliente . '%');
            });
        }

        $cotizaciones = $query->latest()->paginate(10)->withQueryString();

        return view('admin.cotizaciones.index', compact('cotizaciones'));
    }

    public function create()
    {
        $insumos = $this->insumosParaTabCotizacion();
        $tiposInsumoCotizacion = $this->tiposInsumoParaCotizacion();

        $insumosFijos = Insumo::whereIn('nombre', ['Ojillos', 'Cortinero', 'Puntas', 'Mensulas'])
            ->where('id_tipo_insumo', 2)
            ->where('borrado', 0)
            ->get()
            ->keyBy('nombre');

        // Mano de obra
        $manoObra = Insumo::whereIn('nombre', [
            'Mano de Obra Cortina',
            'Mano de Obra Tergal'
        ])
            ->where('id_tipo_insumo', 3)
            ->where('borrado', 0)
            ->get()
            ->keyBy('nombre');

        $telas = $this->insumosTelasParaCotizacion();
        $tergales = $this->insumosTergalesParaCotizacion();

        $forros = Insumo::where('id_tipo_insumo', 5)->where('borrado', 0)->get();

        $cortineros = Producto::where('id_tipo_producto', 1)
            ->where('borrado', 0)
            ->orderBy('nombre')
            ->get();
        $productos = Producto::with('tipoProducto')->where('borrado', 0)->orderBy('nombre')->get();
        $productosDisponibles = $this->mapProductosParaCotizacion();
        $tiposProductoCotizacion = $this->tiposProductoParaCotizacion();

        $insumosMaterialesVarios = $this->insumosParaMaterialesVarios();

        return view('admin.cotizaciones.create', compact(
            'insumos',
            'insumosMaterialesVarios',
            'tiposInsumoCotizacion',
            'insumosFijos',
            'manoObra',
            'telas',
            'tergales',
            'forros',
            'cortineros',
            'productos',
            'productosDisponibles',
            'tiposProductoCotizacion'
        ));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'cliente_id' => 'required|exists:clientes,id',
            'fecha' => 'required|date',
            'detalle' => 'array',
            'totales' => 'array',
            'insumos.*.area_descripcion' => 'nullable|string|max:255',
            'productos.*.area_descripcion' => 'nullable|string|max:255',
        ]);

        $detalle = $request->input('detalle', []);
        $totales = $request->input('totales', []);
        $detalles = $request->input('detalles', []);
        $insumosGlobales = $request->input('insumos', []);
        $productosGlobales = $request->input('productos', []);

        $cotizacion = new Cotizacion();
        $cotizacion->cliente_id = $validated['cliente_id'];
        $cotizacion->fecha = $validated['fecha'];
        $cotizacion->user_id = auth()->id();

        $setCotizacionColumn = function (string $column, $value) use ($cotizacion): void {
            if (Schema::hasColumn('cotizaciones', $column)) {
                $cotizacion->{$column} = $value;
            }
        };

        $detallesParaGuardar = [];
        if (!empty($detalles) && is_array($detalles)) {
            $detallesParaGuardar = $detalles;
        } elseif (!empty($detalle) && is_array($detalle)) {
            $detallesParaGuardar = [$detalle];
        }

        $detallesParaGuardar = $this->filtrarDetallesConContenido($detallesParaGuardar);

        if (empty($insumosGlobales) && is_array($detalles)) {
            foreach ($detalles as $bloque) {
                if (!empty($bloque['insumos']) && is_array($bloque['insumos'])) {
                    $insumosGlobales = array_merge($insumosGlobales, $bloque['insumos']);
                }
            }
        }

        if (empty($productosGlobales) && is_array($detalles)) {
            foreach ($detalles as $bloque) {
                if (!empty($bloque['productos']) && is_array($bloque['productos'])) {
                    $productosGlobales = array_merge($productosGlobales, $bloque['productos']);
                }
            }
        }

        if (empty($detallesParaGuardar) && !$this->tieneInsumosOProductos($insumosGlobales, $productosGlobales)) {
            return redirect()
                ->back()
                ->withInput()
                ->withErrors(['detalles' => 'Debe agregar al menos un concepto (Cortina, Tergal o Forro) o registrar insumos/productos.']);
        }

        // Backward compatibility in case frontend still sends global tabs nested in detalles.
        if (empty($insumosGlobales) && is_array($detallesParaGuardar)) {
            foreach ($detallesParaGuardar as $bloque) {
                if (!empty($bloque['insumos']) && is_array($bloque['insumos'])) {
                    $insumosGlobales = array_merge($insumosGlobales, $bloque['insumos']);
                }
            }
        }

        if (empty($productosGlobales) && is_array($detallesParaGuardar)) {
            foreach ($detallesParaGuardar as $bloque) {
                if (!empty($bloque['productos']) && is_array($bloque['productos'])) {
                    $productosGlobales = array_merge($productosGlobales, $bloque['productos']);
                }
            }
        }

        $setCotizacionColumn('utilidad', $totales['utilidad'] ?? null);
        $setCotizacionColumn('costo_decorador', $totales['costo_decorador'] ?? null);
        $setCotizacionColumn('precio_publico', $this->calcularPrecioPublicoCotizacion(
            $request,
            $detallesParaGuardar,
            $insumosGlobales,
            $productosGlobales,
            $totales['precio_publico'] ?? null
        ));
        $setCotizacionColumn('aplicar_iva', $request->has('aplicar_iva'));
        $setCotizacionColumn('descuento', $request->input('descuento', 0));
        $setCotizacionColumn('estatus', $request->input('estatus', 'solicitada'));

        $cotizacion->save();

        foreach ($detallesParaGuardar as $detalleBloque) {
            $dataDetalle = [];
            $tiposBloque = array_filter($detalleBloque['tipo'] ?? [], function ($v) {
                return $v !== '__dummy_cortina__' && $v !== '__dummy_tergal__';
            });

            $dataDetalle['lleva_cortina'] = in_array('cortina', $tiposBloque) ? 1 : 0;
            $dataDetalle['lleva_tergal'] = in_array('tergal', $tiposBloque) ? 1 : 0;
            $dataDetalle['lleva_forro'] = !empty($detalleBloque['lleva_forro']) ? 1 : 0;
            $dataDetalle['area'] = $detalleBloque['area'] ?? null;
            $dataDetalle['descripcion'] = $this->descripcionDesdeDetalleBloque($detalleBloque, $dataDetalle);

            if ($dataDetalle['lleva_cortina']) {
                $dataDetalle['tela_id'] = $detalleBloque['tela_id'] ?? null;
                $dataDetalle['ancho_tela'] = $detalleBloque['ancho_tela'] ?? null;
                $dataDetalle['ancho'] = $detalleBloque['ancho'] ?? null;
                $dataDetalle['largo'] = $detalleBloque['largo'] ?? null;
                $dataDetalle['no_lienzos'] = $detalleBloque['no_lienzos'] ?? null;
                $dataDetalle['no_lienzos_redondeado'] = $detalleBloque['no_lienzos_redondeado'] ?? null;
                $dataDetalle['bastilla'] = $detalleBloque['valor_bastilla'] ?? null;
                $dataDetalle['descripcion_tela'] = $detalleBloque['descripcion_tela'] ?? null;
                $dataDetalle['total_tela'] = $detalleBloque['total_tela'] ?? null;
                $dataDetalle['precio_m2_tela'] = $detalleBloque['precio_m2_tela'] ?? null;
                $dataDetalle['total_tela_final'] = $detalleBloque['total_tela_final'] ?? null;
                $dataDetalle['m2_1'] = $detalleBloque['m2_1'] ?? null;
                $dataDetalle['costo_mano_obra_1'] = $detalleBloque['costo_mano_obra_1'] ?? null;
                $dataDetalle['total_mano_obra_1'] = $detalleBloque['total_mano_obra_1'] ?? null;
            }

            if ($dataDetalle['lleva_tergal']) {
                $dataDetalle['tergal_id'] = $detalleBloque['tergal_id'] ?? null;
                $dataDetalle['ancho_tergal'] = $detalleBloque['ancho_tergal'] ?? null;
                $dataDetalle['ancho_tergal_real'] = $detalleBloque['ancho_tergal_real'] ?? null;
                $dataDetalle['largo_tergal'] = $detalleBloque['largo_tergal'] ?? null;
                $dataDetalle['no_lienzos_tergal'] = $detalleBloque['no_lienzos_tergal'] ?? null;
                $dataDetalle['no_lienzos_redondeado_tergal'] = $detalleBloque['no_lienzos_redondeado_tergal'] ?? null;
                $dataDetalle['bastilla_tergal'] = $detalleBloque['valor_bastilla_tergal'] ?? null;
                $dataDetalle['descripcion_tergal'] = $detalleBloque['descripcion_tergal'] ?? null;
                $dataDetalle['total_tergal'] = $detalleBloque['total_tergal'] ?? null;
                $dataDetalle['precio_m2_tergal'] = $detalleBloque['precio_m2_tergal'] ?? null;
                $dataDetalle['total_tergal_final'] = $detalleBloque['total_tergal_final'] ?? null;
                $dataDetalle['m2_2'] = $detalleBloque['m2_2'] ?? null;
                $dataDetalle['costo_mano_obra_2'] = $detalleBloque['costo_mano_obra_2'] ?? null;
                $dataDetalle['total_mano_obra_2'] = $detalleBloque['total_mano_obra_2'] ?? null;
            }

            if ($dataDetalle['lleva_forro']) {
                $dataDetalle['forro_id'] = $detalleBloque['forro_id'] ?? null;
                $dataDetalle['ancho_forro'] = $detalleBloque['ancho_forro'] ?? null;
                $dataDetalle['ancho_forro_real'] = $detalleBloque['ancho_forro_real'] ?? null;
                $dataDetalle['largo_forro'] = $detalleBloque['largo_forro'] ?? null;
                $dataDetalle['no_lienzos_forro'] = $detalleBloque['no_lienzos_forro'] ?? null;
                $dataDetalle['no_lienzos_redondeado_forro'] = $detalleBloque['no_lienzos_redondeado_forro'] ?? null;
                $dataDetalle['bastilla_forro'] = $detalleBloque['valor_bastilla_forro'] ?? null;
                $dataDetalle['descripcion_forro'] = $detalleBloque['descripcion_forro'] ?? null;
                $dataDetalle['total_forro'] = $detalleBloque['total_forro'] ?? null;
                $dataDetalle['precio_m2_forro'] = $detalleBloque['precio_m2_forro'] ?? null;
                $dataDetalle['total_final_forro'] = $detalleBloque['total_final_forro'] ?? null;
            }

            $dataDetalle['costo_total_tela_tergal_forro'] = $detalleBloque['costo_total_tela_tergal_forro'] ?? null;
            $dataDetalle['costo_total_mano_obra'] = $detalleBloque['costo_total_mano_obra'] ?? null;
            $dataDetalle['decorador_porcentaje'] = $detalleBloque['decorador_porcentaje'] ?? ($totales['decorador_porcentaje'] ?? 15);
            $dataDetalle['descuento'] = $detalleBloque['descuento'] ?? ($request->input('descuento', 0));
            $dataDetalle['cortinero_id'] = $detalleBloque['cortinero_id'] ?? null;
            $dataDetalle['cortinero_cantidad'] = $detalleBloque['cortinero_cantidad'] ?? null;
            $dataDetalle['cortinero_precio'] = $detalleBloque['cortinero_precio'] ?? null;
            $dataDetalle['cortinero_tergal_id'] = $detalleBloque['cortinero_tergal_id'] ?? null;
            $dataDetalle['cortinero_tergal_cantidad'] = $detalleBloque['cortinero_tergal_cantidad'] ?? null;
            $dataDetalle['cortinero_tergal_precio'] = $detalleBloque['cortinero_tergal_precio'] ?? null;

            $totalLienzosDetalle =
                (float) ($detalleBloque['no_lienzos_redondeado'] ?? 0) +
                (float) ($detalleBloque['no_lienzos_redondeado_tergal'] ?? 0) +
                (float) ($detalleBloque['no_lienzos_redondeado_forro'] ?? 0);

            $dataDetalle['total_lienzos'] = $detalleBloque['total_lienzos'] ?? ($totalLienzosDetalle > 0 ? $totalLienzosDetalle : null);
            $dataDetalle['total_m2_tela'] = $detalleBloque['total_m2_tela'] ?? ($detalleBloque['total_tela'] ?? null);
            $dataDetalle['total_m2_tergal'] = $detalleBloque['total_m2_tergal'] ?? ($detalleBloque['total_tergal'] ?? null);
            $dataDetalle['total_m2_forro'] = $detalleBloque['total_m2_forro'] ?? ($detalleBloque['total_forro'] ?? null);

            $materialesDetalle =
                ((float) ($detalleBloque['cortinero_cantidad'] ?? 0) * (float) ($detalleBloque['cortinero_precio'] ?? 0)) +
                ((float) ($detalleBloque['cortinero_tergal_cantidad'] ?? 0) * (float) ($detalleBloque['cortinero_tergal_precio'] ?? 0)) +
                $this->sumarMaterialesOtros($detalleBloque);

            $costoCortinaDetalle =
                (float) ($detalleBloque['costo_total_tela_tergal_forro'] ?? 0) +
                (float) ($detalleBloque['costo_total_mano_obra'] ?? 0) +
                $materialesDetalle;

            $dataDetalle['costo_cortina'] = $detalleBloque['costo_cortina'] ?? ($costoCortinaDetalle > 0 ? $costoCortinaDetalle : null);
            $dataDetalle['materiales_varios'] = $this->materialesVariosDesdeDetalleBloque($detalleBloque);

            $cotizacion->detallesCotizacion()->create($dataDetalle);
        }

        foreach ($this->filasPivotInsumos($insumosGlobales) as $fila) {
            $insumoId = $fila['insumo_id'];
            unset($fila['insumo_id']);
            $cotizacion->insumos()->attach($insumoId, $fila);
        }

        $this->guardarProductosCotizacion($cotizacion, $productosGlobales);

        return redirect()->route('admin.cotizaciones.index')->with('success', 'CotizaciÃ³n creada exitosamente.');
    }

    public function show($id)
    {
        $cotizacion = Cotizacion::with([
            'cliente',
            'creadoPor',
            'insumos.tipoInsumo',
            'productos.tipoProducto',
            'detallesCotizacion.tela',
            'detallesCotizacion.tergal',
            'detallesCotizacion.forro',
            'detallesCotizacion.cortinero',
            'detallesCotizacion.cortineroTergal',
            'detalleCotizacion.tela',
            'detalleCotizacion.tergal',
            'detalleCotizacion.forro',
            'detalleCotizacion.cortinero',
            'detalleCotizacion.cortineroTergal',
        ])->findOrFail($id);

        $detalles = $cotizacion->detallesCotizacion;
        if ($detalles->isEmpty() && $cotizacion->detalleCotizacion) {
            $detalles = collect([$cotizacion->detalleCotizacion]);
        }

        return view('admin.cotizaciones.show', compact('cotizacion', 'detalles'));
    }

    public function edit($id)
    {
        $cotizacion = Cotizacion::with([
            'insumos.tipoInsumo',
            'productos.tipoProducto',
            'detallesCotizacion',
            'detalleCotizacion',
        ])->findOrFail($id);

        if ($redirect = $this->redireccionSiCotizacionNoEditable($cotizacion)) {
            return $redirect;
        }

        $detalleCotizacion = $cotizacion->detalleCotizacion;

        $insumos = $this->insumosParaTabCotizacion();
        $tiposInsumoCotizacion = $this->tiposInsumoParaCotizacion();

        $insumosFijos = Insumo::whereIn('nombre', ['Ojillos', 'Cortinero', 'Puntas', 'Mensulas'])
            ->where('id_tipo_insumo', 2)
            ->where('borrado', 0)
            ->get()
            ->keyBy('nombre');

        $manoObra = Insumo::whereIn('nombre', [
            'Mano de Obra Cortina',
            'Mano de Obra Tergal'
        ])
            ->where('id_tipo_insumo', 3)
            ->where('borrado', 0)
            ->get()
            ->keyBy('nombre');

        $telas = $this->insumosTelasParaCotizacion();
        $tergales = $this->insumosTergalesParaCotizacion();
        $forros = Insumo::where('id_tipo_insumo', 5)->where('borrado', 0)->get();

        $cortineros = Producto::where('id_tipo_producto', 1)
            ->where('borrado', 0)
            ->orderBy('nombre')
            ->get();

        $productos = Producto::with('tipoProducto')->where('borrado', 0)->orderBy('nombre')->get();
        $productosDisponibles = $this->mapProductosParaCotizacion();
        $tiposProductoCotizacion = $this->tiposProductoParaCotizacion();

        $detallesExistentes = $cotizacion->detallesCotizacion;
        if ($detallesExistentes->isEmpty() && $detalleCotizacion) {
            $detallesExistentes = collect([$detalleCotizacion]);
        }

        $telas = $this->incluirInsumosUsadosEnDetalles($telas, $detallesExistentes, 'tela_id');
        $tergales = $this->incluirInsumosUsadosEnDetalles($tergales, $detallesExistentes, 'tergal_id');

        $cortineroIds = $detallesExistentes
            ->flatMap(function ($detalle) {
                return array_filter([
                    $detalle->cortinero_id,
                    $detalle->cortinero_tergal_id,
                ]);
            })
            ->unique()
            ->values()
            ->all();

        $descuentoCotizacion = $cotizacion->descuento ?? 0;
        $detallesExistentes = $detallesExistentes->map(function ($detalle) use ($descuentoCotizacion) {
            $data = $detalle->toArray();
            if (empty($data['descuento']) && $descuentoCotizacion) {
                $data['descuento'] = $descuentoCotizacion;
            }
            return $data;
        })->values();

        $insumosExistentes = $cotizacion->insumos
            ->reject(function ($insumo) use ($cortineroIds) {
                return in_array($insumo->id, $cortineroIds, true);
            })
            ->map(function ($insumo) {
                return [
                    'tipo_id' => $insumo->id_tipo_insumo,
                    'id' => $insumo->id,
                    'cantidad' => $insumo->pivot->cantidad,
                    'area_descripcion' => $insumo->pivot->area_descripcion,
                    'precio' => $insumo->pivot->precio_unitario,
                    'descuento' => $insumo->pivot->descuento ?? 0,
                ];
            })
            ->values();

        $productosExistentes = $cotizacion->productos
            ->map(function ($producto) {
                return [
                    'tipo_id' => $producto->id_tipo_producto,
                    'id' => $producto->id,
                    'cantidad' => $producto->pivot->cantidad,
                    'area_descripcion' => $producto->pivot->area_descripcion,
                    'ancho' => $producto->pivot->ancho,
                    'largo' => $producto->pivot->largo,
                    'precio' => $producto->pivot->precio_unitario,
                    'descuento' => $producto->pivot->descuento ?? 0,
                ];
            })
            ->values();

        $insumosMaterialesVarios = $this->insumosParaMaterialesVarios();

        return view('admin.cotizaciones.edit', compact(
            'cotizacion',
            'detalleCotizacion',
            'detallesExistentes',
            'insumosExistentes',
            'productosExistentes',
            'insumos',
            'insumosMaterialesVarios',
            'tiposInsumoCotizacion',
            'insumosFijos',
            'manoObra',
            'telas',
            'tergales',
            'forros',
            'cortineros',
            'productos',
            'productosDisponibles',
            'tiposProductoCotizacion'
        ));
    }

    public function update(Request $request, $id)
    {
        $cotizacion = Cotizacion::findOrFail($id);

        if ($redirect = $this->redireccionSiCotizacionNoEditable($cotizacion)) {
            return $redirect;
        }

        $validated = $request->validate([
            'cliente_id' => 'required|exists:clientes,id',
            'fecha' => 'required|date',
            'detalle' => 'array',
            'totales' => 'array',
            'insumos.*.area_descripcion' => 'nullable|string|max:255',
            'productos.*.area_descripcion' => 'nullable|string|max:255',
        ]);

        $detalle = $request->input('detalle', []);
        $totales = $request->input('totales', []);
        $detalles = $request->input('detalles', []);
        $insumosGlobales = $request->input('insumos', []);
        $productosGlobales = $request->input('productos', []);

        $setCotizacionColumn = function (string $column, $value) use ($cotizacion): void {
            if (Schema::hasColumn('cotizaciones', $column)) {
                $cotizacion->{$column} = $value;
            }
        };

        $detallesParaGuardar = [];
        if (!empty($detalles) && is_array($detalles)) {
            $detallesParaGuardar = $detalles;
        } elseif (!empty($detalle) && is_array($detalle)) {
            $detallesParaGuardar = [$detalle];
        }

        $detallesParaGuardar = $this->filtrarDetallesConContenido($detallesParaGuardar);

        if (empty($insumosGlobales) && is_array($detalles)) {
            foreach ($detalles as $bloque) {
                if (!empty($bloque['insumos']) && is_array($bloque['insumos'])) {
                    $insumosGlobales = array_merge($insumosGlobales, $bloque['insumos']);
                }
            }
        }

        if (empty($productosGlobales) && is_array($detalles)) {
            foreach ($detalles as $bloque) {
                if (!empty($bloque['productos']) && is_array($bloque['productos'])) {
                    $productosGlobales = array_merge($productosGlobales, $bloque['productos']);
                }
            }
        }

        if (empty($detallesParaGuardar) && !$this->tieneInsumosOProductos($insumosGlobales, $productosGlobales)) {
            return redirect()
                ->back()
                ->withInput()
                ->withErrors(['detalles' => 'Debe agregar al menos un concepto (Cortina, Tergal o Forro) o registrar insumos/productos.']);
        }

        try {
            DB::transaction(function () use (
                $cotizacion,
                $validated,
                $setCotizacionColumn,
                $totales,
                $request,
                $detallesParaGuardar,
                $insumosGlobales,
                $productosGlobales
            ) {
        $cotizacion->cliente_id = $validated['cliente_id'];
        $cotizacion->fecha = $validated['fecha'];
        $setCotizacionColumn('utilidad', $totales['utilidad'] ?? null);
        $setCotizacionColumn('costo_decorador', $totales['costo_decorador'] ?? null);
        $setCotizacionColumn('precio_publico', $this->calcularPrecioPublicoCotizacion(
            $request,
            $detallesParaGuardar,
            $insumosGlobales,
            $productosGlobales,
            $totales['precio_publico'] ?? null
        ));
        $setCotizacionColumn('aplicar_iva', $request->has('aplicar_iva'));
        $setCotizacionColumn('descuento', $request->input('descuento', 0));
        $cotizacion->save();

        $cotizacion->detallesCotizacion()->delete();

        foreach ($detallesParaGuardar as $detalleBloque) {
            $dataDetalle = [];
            $tiposBloque = array_filter($detalleBloque['tipo'] ?? [], function ($v) {
                return $v !== '__dummy_cortina__' && $v !== '__dummy_tergal__';
            });

            $dataDetalle['lleva_cortina'] = in_array('cortina', $tiposBloque) ? 1 : 0;
            $dataDetalle['lleva_tergal'] = in_array('tergal', $tiposBloque) ? 1 : 0;
            $dataDetalle['lleva_forro'] = !empty($detalleBloque['lleva_forro']) ? 1 : 0;
            $dataDetalle['area'] = $detalleBloque['area'] ?? null;
            $dataDetalle['descripcion'] = $this->descripcionDesdeDetalleBloque($detalleBloque, $dataDetalle);

            if ($dataDetalle['lleva_cortina']) {
                $dataDetalle['tela_id'] = $detalleBloque['tela_id'] ?? null;
                $dataDetalle['ancho_tela'] = $detalleBloque['ancho_tela'] ?? null;
                $dataDetalle['ancho'] = $detalleBloque['ancho'] ?? null;
                $dataDetalle['largo'] = $detalleBloque['largo'] ?? null;
                $dataDetalle['no_lienzos'] = $detalleBloque['no_lienzos'] ?? null;
                $dataDetalle['no_lienzos_redondeado'] = $detalleBloque['no_lienzos_redondeado'] ?? null;
                $dataDetalle['bastilla'] = $detalleBloque['valor_bastilla'] ?? null;
                $dataDetalle['descripcion_tela'] = $detalleBloque['descripcion_tela'] ?? null;
                $dataDetalle['total_tela'] = $detalleBloque['total_tela'] ?? null;
                $dataDetalle['precio_m2_tela'] = $detalleBloque['precio_m2_tela'] ?? null;
                $dataDetalle['total_tela_final'] = $detalleBloque['total_tela_final'] ?? null;
                $dataDetalle['m2_1'] = $detalleBloque['m2_1'] ?? null;
                $dataDetalle['costo_mano_obra_1'] = $detalleBloque['costo_mano_obra_1'] ?? null;
                $dataDetalle['total_mano_obra_1'] = $detalleBloque['total_mano_obra_1'] ?? null;
            }

            if ($dataDetalle['lleva_tergal']) {
                $dataDetalle['tergal_id'] = $detalleBloque['tergal_id'] ?? null;
                $dataDetalle['ancho_tergal'] = $detalleBloque['ancho_tergal'] ?? null;
                $dataDetalle['ancho_tergal_real'] = $detalleBloque['ancho_tergal_real'] ?? null;
                $dataDetalle['largo_tergal'] = $detalleBloque['largo_tergal'] ?? null;
                $dataDetalle['no_lienzos_tergal'] = $detalleBloque['no_lienzos_tergal'] ?? null;
                $dataDetalle['no_lienzos_redondeado_tergal'] = $detalleBloque['no_lienzos_redondeado_tergal'] ?? null;
                $dataDetalle['bastilla_tergal'] = $detalleBloque['valor_bastilla_tergal'] ?? null;
                $dataDetalle['descripcion_tergal'] = $detalleBloque['descripcion_tergal'] ?? null;
                $dataDetalle['total_tergal'] = $detalleBloque['total_tergal'] ?? null;
                $dataDetalle['precio_m2_tergal'] = $detalleBloque['precio_m2_tergal'] ?? null;
                $dataDetalle['total_tergal_final'] = $detalleBloque['total_tergal_final'] ?? null;
                $dataDetalle['m2_2'] = $detalleBloque['m2_2'] ?? null;
                $dataDetalle['costo_mano_obra_2'] = $detalleBloque['costo_mano_obra_2'] ?? null;
                $dataDetalle['total_mano_obra_2'] = $detalleBloque['total_mano_obra_2'] ?? null;
            }

            if ($dataDetalle['lleva_forro']) {
                $dataDetalle['forro_id'] = $detalleBloque['forro_id'] ?? null;
                $dataDetalle['ancho_forro'] = $detalleBloque['ancho_forro'] ?? null;
                $dataDetalle['ancho_forro_real'] = $detalleBloque['ancho_forro_real'] ?? null;
                $dataDetalle['largo_forro'] = $detalleBloque['largo_forro'] ?? null;
                $dataDetalle['no_lienzos_forro'] = $detalleBloque['no_lienzos_forro'] ?? null;
                $dataDetalle['no_lienzos_redondeado_forro'] = $detalleBloque['no_lienzos_redondeado_forro'] ?? null;
                $dataDetalle['bastilla_forro'] = $detalleBloque['valor_bastilla_forro'] ?? null;
                $dataDetalle['descripcion_forro'] = $detalleBloque['descripcion_forro'] ?? null;
                $dataDetalle['total_forro'] = $detalleBloque['total_forro'] ?? null;
                $dataDetalle['precio_m2_forro'] = $detalleBloque['precio_m2_forro'] ?? null;
                $dataDetalle['total_final_forro'] = $detalleBloque['total_final_forro'] ?? null;
            }

            $dataDetalle['costo_total_tela_tergal_forro'] = $detalleBloque['costo_total_tela_tergal_forro'] ?? null;
            $dataDetalle['costo_total_mano_obra'] = $detalleBloque['costo_total_mano_obra'] ?? null;
            $dataDetalle['decorador_porcentaje'] = $detalleBloque['decorador_porcentaje'] ?? ($totales['decorador_porcentaje'] ?? 15);
            $dataDetalle['descuento'] = $detalleBloque['descuento'] ?? ($request->input('descuento', 0));
            $dataDetalle['cortinero_id'] = $detalleBloque['cortinero_id'] ?? null;
            $dataDetalle['cortinero_cantidad'] = $detalleBloque['cortinero_cantidad'] ?? null;
            $dataDetalle['cortinero_precio'] = $detalleBloque['cortinero_precio'] ?? null;
            $dataDetalle['cortinero_tergal_id'] = $detalleBloque['cortinero_tergal_id'] ?? null;
            $dataDetalle['cortinero_tergal_cantidad'] = $detalleBloque['cortinero_tergal_cantidad'] ?? null;
            $dataDetalle['cortinero_tergal_precio'] = $detalleBloque['cortinero_tergal_precio'] ?? null;

            $totalLienzosDetalle =
                (float) ($detalleBloque['no_lienzos_redondeado'] ?? 0) +
                (float) ($detalleBloque['no_lienzos_redondeado_tergal'] ?? 0) +
                (float) ($detalleBloque['no_lienzos_redondeado_forro'] ?? 0);

            $dataDetalle['total_lienzos'] = $detalleBloque['total_lienzos'] ?? ($totalLienzosDetalle > 0 ? $totalLienzosDetalle : null);
            $dataDetalle['total_m2_tela'] = $detalleBloque['total_m2_tela'] ?? ($detalleBloque['total_tela'] ?? null);
            $dataDetalle['total_m2_tergal'] = $detalleBloque['total_m2_tergal'] ?? ($detalleBloque['total_tergal'] ?? null);
            $dataDetalle['total_m2_forro'] = $detalleBloque['total_m2_forro'] ?? ($detalleBloque['total_forro'] ?? null);

            $materialesDetalle =
                ((float) ($detalleBloque['cortinero_cantidad'] ?? 0) * (float) ($detalleBloque['cortinero_precio'] ?? 0)) +
                ((float) ($detalleBloque['cortinero_tergal_cantidad'] ?? 0) * (float) ($detalleBloque['cortinero_tergal_precio'] ?? 0)) +
                $this->sumarMaterialesOtros($detalleBloque);

            $costoCortinaDetalle =
                (float) ($detalleBloque['costo_total_tela_tergal_forro'] ?? 0) +
                (float) ($detalleBloque['costo_total_mano_obra'] ?? 0) +
                $materialesDetalle;

            $dataDetalle['costo_cortina'] = $detalleBloque['costo_cortina'] ?? ($costoCortinaDetalle > 0 ? $costoCortinaDetalle : null);
            $dataDetalle['materiales_varios'] = $this->materialesVariosDesdeDetalleBloque($detalleBloque);

            $cotizacion->detallesCotizacion()->create($dataDetalle);
        }

        $cotizacion->insumos()->detach();
        foreach ($this->filasPivotInsumos($insumosGlobales) as $fila) {
            $insumoId = $fila['insumo_id'];
            unset($fila['insumo_id']);
            $cotizacion->insumos()->attach($insumoId, $fila);
        }
        $this->guardarProductosCotizacion($cotizacion, $productosGlobales);
            });
        } catch (RuntimeException $e) {
            return redirect()
                ->back()
                ->withInput()
                ->with('error', $e->getMessage());
        }

        return redirect()
            ->route('admin.cotizaciones.index')
            ->with('success', 'CotizaciÃ³n actualizada exitosamente.');
    }

    private function detalleTieneContenido(array $detalleBloque): bool
    {
        $tiposBloque = array_filter($detalleBloque['tipo'] ?? [], function ($v) {
            return $v !== '__dummy_cortina__' && $v !== '__dummy_tergal__';
        });

        return in_array('cortina', $tiposBloque, true)
            || in_array('tergal', $tiposBloque, true)
            || !empty($detalleBloque['lleva_forro']);
    }

    private function filtrarDetallesConContenido(array $detalles): array
    {
        return array_values(array_filter($detalles, function ($detalleBloque) {
            return is_array($detalleBloque) && $this->detalleTieneContenido($detalleBloque);
        }));
    }

    private function tieneInsumosOProductos(array $insumos, array $productos): bool
    {
        foreach ($insumos as $fila) {
            $insumoId = (int) ($fila['id'] ?? 0);
            $cantidad = (float) ($fila['cantidad'] ?? 0);
            $precio = (float) ($fila['precio'] ?? 0);
            if ($insumoId && $cantidad > 0 && $precio > 0) {
                return true;
            }
        }

        foreach ($productos as $fila) {
            $productoId = (int) ($fila['id'] ?? 0);
            [, , $cantidad] = $this->medidasFilaProducto($fila);
            $precio = (float) ($fila['precio'] ?? 0);
            if ($productoId && $cantidad > 0 && $precio > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Las persianas se cotizan por metro cuadrado: la cantidad sale de multiplicar ancho por largo en metros.
     *
     * @return array{0: float|null, 1: float|null, 2: float} ancho, largo y cantidad a cobrar
     */
    private function medidasFilaProducto(array $productoFila): array
    {
        $ancho = (float) ($productoFila['ancho'] ?? 0);
        $largo = (float) ($productoFila['largo'] ?? 0);

        if ($ancho <= 0 || $largo <= 0) {
            return [null, null, (float) ($productoFila['cantidad'] ?? 0)];
        }

        return [$ancho, $largo, round($ancho * $largo, 2)];
    }

    private function calcularSubtotalLinea(float $cantidad, float $precio, float $descuento = 0): float
    {
        $bruto = $cantidad * $precio;
        if ($descuento > 0) {
            return round($bruto - ($bruto * ($descuento / 100)), 2);
        }

        return round($bruto, 2);
    }

    private function acumularFilaPivot(array &$acumulado, int $id, float $cantidad, float $precio, float $descuento = 0): void
    {
        if ($id <= 0 || $cantidad <= 0 || $precio <= 0) {
            return;
        }

        $subtotalLinea = $this->calcularSubtotalLinea($cantidad, $precio, $descuento);

        if (isset($acumulado[$id])) {
            $cantidadTotal = (float) $acumulado[$id]['cantidad'] + $cantidad;
            $precioUnitario = (float) $acumulado[$id]['precio_unitario'];
            $subtotalTotal = (float) $acumulado[$id]['subtotal'] + $subtotalLinea;
            $brutoTotal = $cantidadTotal * $precioUnitario;
            $acumulado[$id] = [
                'cantidad' => $cantidadTotal,
                'precio_unitario' => $precioUnitario,
                'descuento' => $brutoTotal > 0 ? round((1 - ($subtotalTotal / $brutoTotal)) * 100, 2) : 0,
                'subtotal' => round($subtotalTotal, 2),
            ];

            return;
        }

        $acumulado[$id] = [
            'cantidad' => $cantidad,
            'precio_unitario' => $precio,
            'descuento' => $descuento > 0 ? round($descuento, 2) : 0,
            'subtotal' => $subtotalLinea,
        ];
    }

    private function filasPivotInsumos(array $insumosGlobales): array
    {
        $agrupados = [];
        $independientes = [];

        foreach ($insumosGlobales as $insumoFila) {
            $insumoId = (int) ($insumoFila['id'] ?? 0);
            $cantidad = (float) ($insumoFila['cantidad'] ?? 0);
            $precio = (float) ($insumoFila['precio'] ?? 0);
            $descuento = (float) ($insumoFila['descuento'] ?? 0);
            $areaDescripcion = trim((string) ($insumoFila['area_descripcion'] ?? ''));

            if ($insumoId <= 0 || $cantidad <= 0 || $precio <= 0) {
                continue;
            }

            if ($areaDescripcion !== '') {
                $independientes[] = [
                    'insumo_id' => $insumoId,
                    'cantidad' => $cantidad,
                    'area_descripcion' => $areaDescripcion,
                    'precio_unitario' => $precio,
                    'descuento' => $descuento > 0 ? round($descuento, 2) : 0,
                    'subtotal' => $this->calcularSubtotalLinea($cantidad, $precio, $descuento),
                ];
                continue;
            }

            $this->acumularFilaPivot($agrupados, $insumoId, $cantidad, $precio, $descuento);
        }

        foreach ($agrupados as $insumoId => $datos) {
            $independientes[] = array_merge($datos, ['insumo_id' => (int) $insumoId]);
        }

        return $independientes;
    }

    /**
     * Los productos con medidas (persianas) conservan un renglon por pieza, aunque se repita el producto.
     * El resto se sigue agrupando por producto como en el resto de la cotizacion.
     *
        * @return list<array<string, mixed>>
     */
    private function filasPivotProductos(array $productosGlobales): array
    {
        $agrupados = [];
        $independientes = [];

        foreach ($productosGlobales as $productoFila) {
            $productoId = (int) ($productoFila['id'] ?? 0);
            [$ancho, $largo, $cantidad] = $this->medidasFilaProducto($productoFila);
            $precio = (float) ($productoFila['precio'] ?? 0);
            $descuento = (float) ($productoFila['descuento'] ?? 0);
            $areaDescripcion = trim((string) ($productoFila['area_descripcion'] ?? ''));

            if (($ancho === null || $largo === null) && $areaDescripcion === '') {
                $this->acumularFilaPivot($agrupados, $productoId, $cantidad, $precio, $descuento);
                continue;
            }

            if ($productoId <= 0 || $cantidad <= 0 || $precio <= 0) {
                continue;
            }

            $independientes[] = [
                'producto_id' => $productoId,
                'cantidad' => $cantidad,
                'area_descripcion' => $areaDescripcion !== '' ? $areaDescripcion : null,
                'ancho' => $ancho,
                'largo' => $largo,
                'precio_unitario' => $precio,
                'descuento' => $descuento > 0 ? round($descuento, 2) : 0,
                'subtotal' => $this->calcularSubtotalLinea($cantidad, $precio, $descuento),
            ];
        }

        $filas = [];
        foreach ($agrupados as $productoId => $datos) {
            $filas[] = array_merge($datos, [
                'producto_id' => (int) $productoId,
                'ancho' => null,
                'largo' => null,
            ]);
        }

        return array_merge($filas, $independientes);
    }

    private function guardarProductosCotizacion(Cotizacion $cotizacion, array $productosGlobales): void
    {
        $cotizacion->productos()->detach();

        foreach ($this->filasPivotProductos($productosGlobales) as $fila) {
            $productoId = $fila['producto_id'];
            unset($fila['producto_id']);

            $cotizacion->productos()->attach($productoId, $fila);
        }
    }

    private function calcularPrecioPublicoCotizacion(
        Request $request,
        array $detallesParaGuardar,
        array $insumosGlobales,
        array $productosGlobales,
        $precioPublicoForm = null
    ): ?float {
        $total = 0.0;
        $descuentoGlobal = (float) $request->input('descuento', 0);

        foreach ($detallesParaGuardar as $detalleBloque) {
            $materiales =
                ((float) ($detalleBloque['cortinero_cantidad'] ?? 0) * (float) ($detalleBloque['cortinero_precio'] ?? 0)) +
                ((float) ($detalleBloque['cortinero_tergal_cantidad'] ?? 0) * (float) ($detalleBloque['cortinero_tergal_precio'] ?? 0)) +
                $this->sumarMaterialesOtros($detalleBloque);

            $costoCortina = (float) ($detalleBloque['costo_cortina'] ?? 0);
            if ($costoCortina <= 0) {
                $costoCortina =
                    (float) ($detalleBloque['costo_total_tela_tergal_forro'] ?? 0) +
                    (float) ($detalleBloque['costo_total_mano_obra'] ?? 0) +
                    $materiales;
            }

            $precioDetalle = $costoCortina * 2;
            $descuentoDetalle = (float) ($detalleBloque['descuento'] ?? $descuentoGlobal);
            if ($descuentoDetalle > 0) {
                $precioDetalle -= $precioDetalle * ($descuentoDetalle / 100);
            }

            $total += $precioDetalle;
        }

        foreach ($insumosGlobales as $insumoFila) {
            $cantidad = (float) ($insumoFila['cantidad'] ?? 0);
            $precio = (float) ($insumoFila['precio'] ?? 0);
            $descuento = (float) ($insumoFila['descuento'] ?? 0);
            if ((int) ($insumoFila['id'] ?? 0) && $cantidad > 0 && $precio > 0) {
                $total += $this->calcularSubtotalLinea($cantidad, $precio, $descuento);
            }
        }

        foreach ($productosGlobales as $productoFila) {
            [, , $cantidad] = $this->medidasFilaProducto($productoFila);
            $precio = (float) ($productoFila['precio'] ?? 0);
            $descuento = (float) ($productoFila['descuento'] ?? 0);
            if ((int) ($productoFila['id'] ?? 0) && $cantidad > 0 && $precio > 0) {
                $total += $this->calcularSubtotalLinea($cantidad, $precio, $descuento);
            }
        }

        if ($request->has('aplicar_iva')) {
            $total *= 1.16;
        }

        if ($total > 0) {
            return round($total, 2);
        }

        $precioForm = (float) ($precioPublicoForm ?? 0);

        return $precioForm > 0 ? round($precioForm, 2) : null;
    }

    private function descripcionDesdeDetalleBloque(array $detalleBloque, array $dataDetalle): ?string
    {
        $texto = trim((string) ($detalleBloque['descripcion'] ?? ''));
        if ($texto !== '') {
            return $texto;
        }

        $partes = [];
        if (!empty($dataDetalle['lleva_cortina'])) {
            $partes[] = $detalleBloque['descripcion_tela'] ?? null;
        }
        if (!empty($dataDetalle['lleva_tergal'])) {
            $partes[] = $detalleBloque['descripcion_tergal'] ?? null;
        }
        if (!empty($dataDetalle['lleva_forro'])) {
            $partes[] = $detalleBloque['descripcion_forro'] ?? null;
        }

        $compuesta = trim(implode(' | ', array_filter($partes, fn ($parte) => trim((string) $parte) !== '')));

        return $compuesta !== '' ? $compuesta : null;
    }

    private function guardarDetalleCotizacion(Cotizacion $cotizacion, array $detalleData, array $totales = []): void
    {
        $tipoSeleccionado = (array) ($detalleData['tipo'] ?? []);

        $dataDetalle = [
            'lleva_cortina' => in_array('cortina', $tipoSeleccionado) ? 1 : 0,
            'lleva_tergal' => in_array('tergal', $tipoSeleccionado) ? 1 : 0,
            'lleva_forro' => !empty($detalleData['lleva_forro']) ? 1 : 0,
            'tela_id' => $detalleData['tela_id'] ?? null,
            'ancho_tela' => $detalleData['ancho_tela'] ?? null,
            'ancho' => $detalleData['ancho'] ?? null,
            'largo' => $detalleData['largo'] ?? null,
            'no_lienzos' => $detalleData['no_lienzos'] ?? null,
            'no_lienzos_redondeado' => $detalleData['no_lienzos_redondeado'] ?? null,
            'bastilla' => $detalleData['valor_bastilla'] ?? null,
            'descripcion' => $detalleData['descripcion'] ?? trim(implode(' | ', array_filter([
                $detalleData['descripcion_tela'] ?? null,
                $detalleData['descripcion_tergal'] ?? null,
                $detalleData['descripcion_forro'] ?? null,
            ]))),
            'tergal_id' => $detalleData['tergal_id'] ?? null,
            'ancho_tergal' => $detalleData['ancho_tergal'] ?? null,
            'ancho_tergal_real' => $detalleData['ancho_tergal_real'] ?? null,
            'largo_tergal' => $detalleData['largo_tergal'] ?? null,
            'no_lienzos_tergal' => $detalleData['no_lienzos_tergal'] ?? null,
            'no_lienzos_redondeado_tergal' => $detalleData['no_lienzos_redondeado_tergal'] ?? null,
            'bastilla_tergal' => $detalleData['valor_bastilla_tergal'] ?? null,
            'forro_id' => $detalleData['forro_id'] ?? null,
            'ancho_forro' => $detalleData['ancho_forro'] ?? null,
            'ancho_forro_real' => $detalleData['ancho_forro_real'] ?? null,
            'largo_forro' => $detalleData['largo_forro'] ?? null,
            'no_lienzos_forro' => $detalleData['no_lienzos_forro'] ?? null,
            'no_lienzos_redondeado_forro' => $detalleData['no_lienzos_redondeado_forro'] ?? null,
            'bastilla_forro' => $detalleData['valor_bastilla_forro'] ?? null,
            'total_tela' => $detalleData['total_tela'] ?? null,
            'precio_m2_tela' => $detalleData['precio_m2_tela'] ?? null,
            'descripcion_tela' => $detalleData['descripcion_tela'] ?? null,
            'total_tela_final' => $detalleData['total_tela_final'] ?? null,
            'total_tergal' => $detalleData['total_tergal'] ?? null,
            'precio_m2_tergal' => $detalleData['precio_m2_tergal'] ?? null,
            'descripcion_tergal' => $detalleData['descripcion_tergal'] ?? null,
            'total_tergal_final' => $detalleData['total_tergal_final'] ?? null,
            'total_forro' => $detalleData['total_forro'] ?? null,
            'precio_m2_forro' => $detalleData['precio_m2_forro'] ?? null,
            'descripcion_forro' => $detalleData['descripcion_forro'] ?? null,
            'total_final_forro' => $detalleData['total_final_forro'] ?? null,
            'costo_total_tela_tergal_forro' => $detalleData['costo_total_tela_tergal_forro'] ?? null,
            'm2_1' => $detalleData['m2_1'] ?? null,
            'costo_mano_obra_1' => $detalleData['costo_mano_obra_1'] ?? null,
            'total_mano_obra_1' => $detalleData['total_mano_obra_1'] ?? null,
            'm2_2' => $detalleData['m2_2'] ?? null,
            'costo_mano_obra_2' => $detalleData['costo_mano_obra_2'] ?? null,
            'total_mano_obra_2' => $detalleData['total_mano_obra_2'] ?? null,
            'costo_total_mano_obra' => $detalleData['costo_total_mano_obra'] ?? null,
            'decorador_porcentaje' => $totales['decorador_porcentaje'] ?? null,
            'descuento' => $detalleData['descuento'] ?? null,
            'cortinero_id' => $detalleData['cortinero_id'] ?? null,
            'cortinero_cantidad' => $detalleData['cortinero_cantidad'] ?? null,
            'cortinero_precio' => $detalleData['cortinero_precio'] ?? null,
            'cortinero_tergal_id' => $detalleData['cortinero_tergal_id'] ?? null,
            'cortinero_tergal_cantidad' => $detalleData['cortinero_tergal_cantidad'] ?? null,
            'cortinero_tergal_precio' => $detalleData['cortinero_tergal_precio'] ?? null,
            'materiales_varios' => $this->materialesVariosDesdeDetalleBloque($detalleData),
        ];

        $cotizacion->detallesCotizacion()->create($dataDetalle);

        $insumosParaSincronizar = [];
        foreach ($detalleData['insumos'] ?? [] as $insumoRow) {
            $insumoId = $insumoRow['id'] ?? null;
            $cantidad = (float) ($insumoRow['cantidad'] ?? 0);
            $precio = (float) ($insumoRow['precio'] ?? 0);
            if ($insumoId && $cantidad > 0) {
                $insumosParaSincronizar[$insumoId] = [
                    'cantidad' => $cantidad,
                    'precio_unitario' => $precio,
                    'subtotal' => $cantidad * $precio,
                ];
            }
        }

        if (!empty($insumosParaSincronizar)) {
            $cotizacion->insumos()->syncWithoutDetaching($insumosParaSincronizar);
        }

        $productosParaSincronizar = [];
        foreach ($detalleData['productos'] ?? [] as $productoRow) {
            $productoId = $productoRow['id'] ?? null;
            [$ancho, $largo, $cantidad] = $this->medidasFilaProducto($productoRow);
            $precio = (float) ($productoRow['precio'] ?? 0);
            if ($productoId && $cantidad > 0) {
                $productosParaSincronizar[$productoId] = [
                    'cantidad' => $cantidad,
                    'ancho' => $ancho,
                    'largo' => $largo,
                    'precio_unitario' => $precio,
                    'subtotal' => $cantidad * $precio,
                ];
            }
        }

        if (!empty($productosParaSincronizar)) {
            $cotizacion->productos()->syncWithoutDetaching($productosParaSincronizar);
        }
    }

    public function destroy($id) {}

    public function cambiarEstatus(Request $request, Cotizacion $cotizacion)
    {
        $request->validate([
            'estatus' => 'required|in:solicitada,aceptada,rechazada,completada,cancelada',
        ]);

        $estatusAnterior = $cotizacion->estatus;
        $estatusNuevo = $request->estatus;

        if ($estatusNuevo === $estatusAnterior) {
            return redirect()->back()->with('success', 'Estatus actualizado correctamente.');
        }

        if ($estatusNuevo === 'completada' && $estatusAnterior !== 'aceptada') {
            return redirect()->back()->with('error', 'Solo se puede completar una cotizaciÃ³n que estÃ© aceptada.');
        }

        if ($estatusNuevo === 'cancelada' && $estatusAnterior !== 'aceptada') {
            return redirect()->back()->with('error', 'Solo se puede cancelar una cotizaciÃ³n que estÃ© aceptada.');
        }

        $inventarioService = app(CotizacionInventarioService::class);
        $advertenciaFaltantes = null;

        try {
            DB::transaction(function () use ($cotizacion, $estatusAnterior, $estatusNuevo, $inventarioService, &$advertenciaFaltantes) {
                if ($estatusNuevo === 'completada' && $estatusAnterior !== 'completada') {
                    $errorInventario = $inventarioService->procesarCompletado($cotizacion);
                    if ($errorInventario !== null) {
                        throw new RuntimeException($errorInventario);
                    }
                }

                $cotizacion->estatus = $estatusNuevo;
                $cotizacion->save();

                if ($estatusNuevo === 'aceptada' && $estatusAnterior !== 'aceptada') {
                    $faltantes = $inventarioService->listarFaltantes($cotizacion);
                    if (!empty($faltantes)) {
                        $advertenciaFaltantes = $inventarioService->mensajeAceptadaConFaltantes($faltantes);
                    }
                }
            });
        } catch (RuntimeException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        $redirect = redirect()->back()->with('success', $this->mensajeExitoEstatus($estatusNuevo));

        if ($advertenciaFaltantes !== null) {
            $redirect->with('warning', $advertenciaFaltantes);
        }

        return $redirect;
    }

    public function ordenTaller($id)
    {
        $cotizacion = $this->cargarCotizacionOrdenTaller($id);

        if ($redirect = $this->redireccionSiOrdenTallerNoDisponible($cotizacion)) {
            return $redirect;
        }

        $detalles = $this->detallesOrdenTaller($cotizacion);
        if ($detalles->isEmpty()) {
            return redirect()
                ->route('admin.cotizaciones.show', $cotizacion->id)
                ->with('error', 'Esta cotizaciÃ³n no tiene cortinas ni tergales para la orden de taller.');
        }

        $bastonesPorDetalle = $this->bastonesPorDetalle($detalles);
        $correderas = $this->insumosCorredera($detalles);
        $cintas = $this->insumosCinta($detalles);
        $bastillas = $this->bastillasOrdenTaller($detalles);

        return view('admin.cotizaciones.orden-taller', compact(
            'cotizacion',
            'detalles',
            'bastonesPorDetalle',
            'correderas',
            'cintas',
            'bastillas'
        ));
    }

    public function guardarOrdenTaller(Request $request, $id)
    {
        $cotizacion = $this->cargarCotizacionOrdenTaller($id);

        if ($redirect = $this->redireccionSiOrdenTallerNoDisponible($cotizacion)) {
            return $redirect;
        }

        $detalles = $this->detallesOrdenTaller($cotizacion);
        if ($detalles->isEmpty()) {
            return redirect()
                ->route('admin.cotizaciones.show', $cotizacion->id)
                ->with('error', 'Esta cotizaciÃ³n no tiene cortinas ni tergales para la orden de taller.');
        }

        $idsPermitidos = $detalles->pluck('id')->map(fn ($detalleId) => (int) $detalleId)->all();
        $idsCorrederas = $this->insumosCorredera($detalles)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $idsCintas = $this->insumosCinta($detalles)->pluck('id')->map(fn ($id) => (int) $id)->all();

        $request->validate([
            'partidas' => 'required|array',
            'partidas.*.id' => ['required', 'integer', Rule::in($idsPermitidos)],
            'partidas.*.techo_muro' => 'nullable|in:Piso Techo,Muro',
            'partidas.*.confeccion' => 'nullable|string|max:255',
            'partidas.*.confeccion_tergal' => 'nullable|string|max:255',
            'partidas.*.apertura' => 'nullable|in:Central,Izquierdo,Derecho,JalÃ³n izquierdo,JalÃ³n derecho,HÃ­brido',
            'partidas.*.apertura_tergal' => 'nullable|in:Central,Izquierdo,Derecho,JalÃ³n izquierdo,JalÃ³n derecho,HÃ­brido',
            'partidas.*.espacio' => 'nullable|numeric|min:0',
            'partidas.*.espacio_tergal' => 'nullable|numeric|min:0',
            'partidas.*.corredera_id' => ['nullable', 'integer', Rule::in($idsCorrederas)],
            'partidas.*.corredera_tergal_id' => ['nullable', 'integer', Rule::in($idsCorrederas)],
            'partidas.*.cinta_id' => ['nullable', 'integer', Rule::in($idsCintas)],
            'partidas.*.cinta_tergal_id' => ['nullable', 'integer', Rule::in($idsCintas)],
            'partidas.*.altura_izq' => 'nullable|numeric|min:0',
            'partidas.*.altura_centro' => 'nullable|numeric|min:0',
            'partidas.*.altura_der' => 'nullable|numeric|min:0',
            'partidas.*.control' => 'nullable|string|max:100',
            'partidas.*.bastilla_taller' => 'nullable|numeric|min:0',
            'partidas.*.bastilla_taller_tergal' => 'nullable|numeric|min:0',
            'partidas.*.vuelta_lateral' => 'nullable|numeric|min:0',
            'partidas.*.observacion_taller' => 'nullable|string|max:2000',
        ], [
            'partidas.required' => 'No hay partidas para guardar.',
            'partidas.*.id.in' => 'Hay una partida que no pertenece a esta cotizaciÃ³n.',
            'numeric' => 'Las medidas deben ser nÃºmeros.',
            'min' => 'Las medidas no pueden ser negativas.',
            'in' => 'Hay una opciÃ³n no vÃ¡lida en techo/muro o apertura.',
            'max' => 'Hay un texto demasiado largo.',
        ]);

        $partidas = collect($request->input('partidas', []))->keyBy(fn ($partida) => (int) ($partida['id'] ?? 0));

        DB::transaction(function () use ($detalles, $partidas) {
            foreach ($detalles as $detalle) {
                $partida = $partidas->get((int) $detalle->id);
                if (!$partida) {
                    continue;
                }

                $detalle->update([
                    'techo_muro' => $partida['techo_muro'] ?? null,
                    'confeccion' => $detalle->lleva_cortina
                        ? $this->textoOrdenTaller($partida['confeccion'] ?? null)
                        : $detalle->confeccion,
                    'confeccion_tergal' => $detalle->lleva_tergal
                        ? $this->textoOrdenTaller($partida['confeccion_tergal'] ?? null)
                        : $detalle->confeccion_tergal,
                    'apertura' => $detalle->lleva_cortina
                        ? ($partida['apertura'] ?? null)
                        : $detalle->apertura,
                    'apertura_tergal' => $detalle->lleva_tergal
                        ? ($partida['apertura_tergal'] ?? null)
                        : $detalle->apertura_tergal,
                    'espacio' => $detalle->lleva_cortina
                        ? $this->numeroOrdenTaller($partida['espacio'] ?? null)
                        : $detalle->espacio,
                    'espacio_tergal' => $detalle->lleva_tergal
                        ? $this->numeroOrdenTaller($partida['espacio_tergal'] ?? null)
                        : $detalle->espacio_tergal,
                    'corredera_id' => $detalle->lleva_cortina
                        ? $this->idOrdenTaller($partida['corredera_id'] ?? null)
                        : $detalle->corredera_id,
                    'corredera_tergal_id' => $detalle->lleva_tergal
                        ? $this->idOrdenTaller($partida['corredera_tergal_id'] ?? null)
                        : $detalle->corredera_tergal_id,
                    'cinta_id' => $detalle->lleva_cortina
                        ? $this->idOrdenTaller($partida['cinta_id'] ?? null)
                        : $detalle->cinta_id,
                    'cinta_tergal_id' => $detalle->lleva_tergal
                        ? $this->idOrdenTaller($partida['cinta_tergal_id'] ?? null)
                        : $detalle->cinta_tergal_id,
                    'altura_izq' => $this->numeroOrdenTaller($partida['altura_izq'] ?? null),
                    'altura_centro' => $this->numeroOrdenTaller($partida['altura_centro'] ?? null),
                    'altura_der' => $this->numeroOrdenTaller($partida['altura_der'] ?? null),
                    'control' => $this->textoOrdenTaller($partida['control'] ?? null),
                    'bastilla_taller' => $this->numeroOrdenTaller($partida['bastilla_taller'] ?? null),
                    'bastilla_taller_tergal' => $detalle->lleva_tergal
                        ? $this->numeroOrdenTaller($partida['bastilla_taller_tergal'] ?? null)
                        : $detalle->bastilla_taller_tergal,
                    'vuelta_lateral' => $this->numeroOrdenTaller($partida['vuelta_lateral'] ?? null),
                    'observacion_taller' => $this->textoOrdenTaller($partida['observacion_taller'] ?? null),
                ]);
            }
        });

        if ($request->input('despues') === 'pdf') {
            return redirect()->route('admin.cotizaciones.orden-taller.pdf', $cotizacion->id);
        }

        return redirect()
            ->route('admin.cotizaciones.orden-taller', $cotizacion->id)
            ->with('success', 'Datos de la orden de taller guardados.');
    }

    public function pdfOrdenTaller($id)
    {
        $cotizacion = $this->cargarCotizacionOrdenTaller($id);

        if ($redirect = $this->redireccionSiOrdenTallerNoDisponible($cotizacion)) {
            return $redirect;
        }

        $detalles = $this->detallesOrdenTaller($cotizacion);
        if ($detalles->isEmpty()) {
            return redirect()
                ->route('admin.cotizaciones.show', $cotizacion->id)
                ->with('error', 'Esta cotizaciÃ³n no tiene cortinas ni tergales para la orden de taller.');
        }

        if ($cotizacion->orden_taller_fecha === null) {
            $cotizacion->orden_taller_fecha = now()->toDateString();
            $cotizacion->save();
        }

        $bastonesPorDetalle = $this->bastonesPorDetalle($detalles);
        $numeroCorrederas = $this->textosNumeroCorrederas($detalles);
        $bastillas = $this->bastillasOrdenTaller($detalles);
        $hojas = $this->hojasOrdenTaller($detalles);

        $pdf = Pdf::loadView('admin.cotizaciones.pdf-orden-taller', compact('cotizacion', 'detalles', 'bastonesPorDetalle', 'numeroCorrederas', 'bastillas', 'hojas'))
            ->setPaper('letter', 'portrait');

        return $pdf->stream('orden_taller_' . $cotizacion->id . '.pdf');
    }

    private function redireccionSiCotizacionNoEditable(Cotizacion $cotizacion)
    {
        if (!in_array($cotizacion->estatus, ['aceptada', 'completada'], true)) {
            return null;
        }

        return redirect()
            ->route('admin.cotizaciones.show', $cotizacion->id)
            ->with('error', 'No se puede editar una cotizaciÃ³n aceptada o completada.');
    }

    private function tiposInsumoParaCotizacion()
    {
        return TipoInsumo::orderBy('nombre')->get();
    }

    private function insumosTelasParaCotizacion()
    {
        return Insumo::with('tipoInsumo')
            ->where('id_tipo_insumo', Insumo::idTipoTelas())
            ->where('borrado', 0)
            ->orderBy('nombre')
            ->get();
    }

    private function insumosTergalesParaCotizacion()
    {
        $telas = $this->insumosTelasParaCotizacion();
        $clavesTela = $telas->map(fn (Insumo $tela) => $tela->claveEquivalenciaTextil())->all();

        $tergalesPropios = Insumo::with('tipoInsumo')
            ->where('id_tipo_insumo', Insumo::idTipoTergal())
            ->where('borrado', 0)
            ->orderBy('nombre')
            ->get()
            ->filter(fn (Insumo $tergal) => ! in_array($tergal->claveEquivalenciaTextil(), $clavesTela, true));

        return $telas->concat($tergalesPropios)->unique('id')->values();
    }

    private function incluirInsumosUsadosEnDetalles($insumos, $detalles, string $campo)
    {
        $idsUsados = $detalles->pluck($campo)->filter()->unique()->values();

        $faltantes = Insumo::with('tipoInsumo')
            ->whereIn('id', $idsUsados)
            ->whereNotIn('id', $insumos->pluck('id'))
            ->get();

        if ($faltantes->isEmpty()) {
            return $insumos;
        }

        return $insumos->concat($faltantes)->unique('id')->values();
    }

    private function insumosParaTabCotizacion()
    {
        return Insumo::with('tipoInsumo')
            ->where('borrado', 0)
            ->orderBy('nombre')
            ->get()
            ->each(function ($insumo) {
                $insumo->etiqueta = $insumo->etiquetaCotizacion();
            });
    }

    /** @var list<string> */
    private const TIPOS_INSUMO_EXCLUIDOS_MATERIALES_VARIOS = ['Mano de Obra', 'Telas', 'Tergal', 'Forro'];

    private function insumosParaMaterialesVarios()
    {
        $tipoIds = TipoInsumo::whereNotIn('nombre', self::TIPOS_INSUMO_EXCLUIDOS_MATERIALES_VARIOS)->pluck('id');

        return Insumo::with('tipoInsumo')
            ->whereIn('id_tipo_insumo', $tipoIds)
            ->where('borrado', 0)
            ->orderBy('nombre')
            ->get()
            ->map(function ($insumo) {
                return [
                    'id' => $insumo->id,
                    'nombre' => $insumo->nombre,
                    'clave' => $insumo->clave,
                    'color' => $insumo->color,
                    'etiqueta' => $insumo->etiquetaCotizacion(),
                    'costo' => $insumo->costo,
                    'id_tipo_insumo' => $insumo->id_tipo_insumo,
                ];
            })
            ->values();
    }

    private function sumarMaterialesOtros(array $detalleBloque): float
    {
        $sum = 0.0;
        foreach ($this->extraerOtrosInsumosDesdeDetalle($detalleBloque) as $fila) {
            $sum += $fila['cantidad'] * $fila['precio'];
        }

        return $sum;
    }

    /**
     * @return list<array{id: int, cantidad: float, precio: float}>
     */
    private function extraerOtrosInsumosDesdeDetalle(array $detalleBloque): array
    {
        $filas = [];
        foreach ($detalleBloque as $key => $value) {
            if (! preg_match('/^otros(\d+)_nombre$/', (string) $key, $matches)) {
                continue;
            }
            $idx = $matches[1];
            $insumoRaw = $value;
            if ($insumoRaw === null || $insumoRaw === '') {
                continue;
            }
            $insumoId = is_string($insumoRaw) && Str::startsWith($insumoRaw, 'cortinero_')
                ? (int) Str::after($insumoRaw, 'cortinero_')
                : (int) $insumoRaw;
            $cantidad = (float) ($detalleBloque["otros{$idx}_cantidad"] ?? 0);
            $precio = (float) ($detalleBloque["otros{$idx}_precio"] ?? 0);
            if ($insumoId > 0 && $cantidad > 0 && $precio > 0) {
                $filas[] = [
                    'id' => $insumoId,
                    'cantidad' => $cantidad,
                    'precio' => $precio,
                ];
            }
        }

        return $filas;
    }

    /**
     * @return list<array{insumo_id: int, cantidad: float, precio_unitario: float, subtotal: float}>|null
     */
    private function materialesVariosDesdeDetalleBloque(array $detalleBloque): ?array
    {
        $filas = $this->extraerOtrosInsumosDesdeDetalle($detalleBloque);
        if ($filas === []) {
            return null;
        }

        return array_values(array_map(function (array $fila) {
            $subtotal = round($fila['cantidad'] * $fila['precio'], 2);

            return [
                'insumo_id' => (int) $fila['id'],
                'cantidad' => (float) $fila['cantidad'],
                'precio_unitario' => (float) $fila['precio'],
                'subtotal' => $subtotal,
            ];
        }, $filas));
    }

    private function mensajeExitoEstatus(string $estatus): string
    {
        return match ($estatus) {
            'aceptada' => 'CotizaciÃ³n aceptada correctamente.',
            'completada' => 'CotizaciÃ³n completada e inventario descontado correctamente.',
            'rechazada' => 'CotizaciÃ³n rechazada correctamente.',
            'cancelada' => 'CotizaciÃ³n cancelada correctamente.',
            default => 'Estatus actualizado correctamente.',
        };
    }

    public function generarPdf($id)
    {
        [$cotizacion, $detalles, $output, $fileName] = $this->buildPdfCliente((int) $id);

        return response($output, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $fileName . '"',
        ]);
    }

    public function compartirPdf(Cotizacion $cotizacion, string $token)
    {
        if (! hash_equals($cotizacion->shareToken(), $token)) {
            abort(404);
        }

        [, , $output, $fileName] = $this->buildPdfCliente($cotizacion->id);

        return response($output, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $fileName . '"',
        ]);
    }

    private function buildPdfCliente(int $id): array
    {
        $cotizacion = Cotizacion::with([
            'cliente',
            'creadoPor',
            'detallesCotizacion.tela',
            'detallesCotizacion.tergal',
            'detallesCotizacion.forro',
            'insumos.tipoInsumo',
            'productos.tipoProducto',
        ])->findOrFail($id);

        $detalles = $cotizacion->detallesCotizacion;
        if ($detalles->isEmpty() && $cotizacion->detalleCotizacion) {
            $detalles = collect([$cotizacion->detalleCotizacion]);
        }

        $output = Pdf::loadView('admin.cotizaciones.pdf', compact('cotizacion', 'detalles'))->output();
        $fileName = 'cotizacion_' . $cotizacion->id . '.pdf';
        Storage::disk('public')->put('pdfs/' . $fileName, $output);

        return [$cotizacion, $detalles, $output, $fileName];
    }

    public function pdfDecorador(Cotizacion $cotizacion)
    {
        $cotizacion->load([
            'cliente',
            'creadoPor',
            'detallesCotizacion.tela',
            'detallesCotizacion.tergal',
            'detallesCotizacion.forro',
            'insumos.tipoInsumo',
            'productos.tipoProducto',
        ]);

        $detalles = $cotizacion->detallesCotizacion;
        if ($detalles->isEmpty() && $cotizacion->detalleCotizacion) {
            $detalles = collect([$cotizacion->detalleCotizacion]);
        }

        $pdf = Pdf::loadView('admin.cotizaciones.pdfdecorador', compact('cotizacion', 'detalles'));
        return $pdf->stream('decorador_'.$cotizacion->id.'.pdf');
    }

    private function tiposProductoParaCotizacion()
    {
        return TipoProducto::orderBy('nombre')
            ->get()
            ->map(function ($tipo) {
                return [
                    'id' => $tipo->id,
                    'nombre' => $tipo->nombre,
                    'es_persiana' => $tipo->esPersiana(),
                ];
            })
            ->values();
    }

    private function mapProductosParaCotizacion()
    {
        return Producto::with(['tipoProducto', 'insumos.proveedor'])
            ->where('borrado', 0)
            ->orderBy('nombre')
            ->get()
            ->map(function ($producto) {
                $tipoNombre = strtolower($producto->tipoProducto->nombre ?? '');
                $esCortinero = (int) $producto->id_tipo_producto === 1 || $tipoNombre === 'cortinero';

                return [
                    'id' => $producto->id,
                    'nombre' => $producto->nombre,
                    'clave' => $producto->clave,
                    'etiqueta' => $producto->etiquetaCotizacion(),
                    'precio' => $producto->precio,
                    'precio_publico' => $producto->precio_publico ?? $producto->precio,
                    'id_tipo_producto' => $producto->id_tipo_producto,
                    'tipo_nombre' => $producto->tipoProducto->nombre ?? '',
                    'es_cortinero' => $esCortinero,
                    'es_persiana' => (bool) $producto->tipoProducto?->esPersiana(),
                    'insumos' => $esCortinero
                        ? $producto->insumos->map(function ($insumo) {
                            return [
                                'nombre' => $insumo->etiquetaClaveNombre(),
                                'cantidad' => (float) ($insumo->pivot->cantidad ?? 0),
                            ];
                        })->values()->all()
                        : [],
                ];
            })
            ->values();
    }

    private function cargarCotizacionOrdenTaller($id): Cotizacion
    {
        return Cotizacion::with([
            'cliente',
            'creadoPor',
            'detallesCotizacion.tela',
            'detallesCotizacion.tergal',
            'detallesCotizacion.cortinero',
            'detallesCotizacion.cortineroTergal',
            'detallesCotizacion.corredera.tipoInsumo',
            'detallesCotizacion.cinta.tipoInsumo',
            'detallesCotizacion.correderaTergal.tipoInsumo',
            'detallesCotizacion.cintaTergal.tipoInsumo',
            'detalleCotizacion.tela',
            'detalleCotizacion.tergal',
            'detalleCotizacion.cortinero',
            'detalleCotizacion.cortineroTergal',
            'detalleCotizacion.corredera.tipoInsumo',
            'detalleCotizacion.cinta.tipoInsumo',
            'detalleCotizacion.correderaTergal.tipoInsumo',
            'detalleCotizacion.cintaTergal.tipoInsumo',
        ])->findOrFail($id);
    }

    private function detallesOrdenTaller(Cotizacion $cotizacion)
    {
        $detalles = $cotizacion->detallesCotizacion;
        if ($detalles->isEmpty() && $cotizacion->detalleCotizacion) {
            $detalles = collect([$cotizacion->detalleCotizacion]);
        }

        return $detalles
            ->filter(fn ($detalle) => $detalle->lleva_cortina || $detalle->lleva_tergal)
            ->values();
    }

    private function hojasOrdenTaller($detalles): array
    {
        $hojas = [];
        $partida = 0;

        foreach ($detalles as $detalle) {
            $partida++;
            if ($detalle->lleva_cortina && $detalle->lleva_tergal) {
                $titulo = 'Cortina y tergal';
            } elseif ($detalle->lleva_tergal) {
                $titulo = 'Tergal';
            } else {
                $titulo = 'Cortina';
            }

            $hojas[] = [
                'titulo' => $titulo,
                'detalle' => $detalle,
                'partida' => $partida,
            ];
        }

        return $hojas;
    }

    private function redireccionSiOrdenTallerNoDisponible(Cotizacion $cotizacion)
    {
        if (!auth()->user()?->esAdministrador()) {
            abort(403, 'No tienes permiso para acceder a esta secciÃ³n.');
        }

        if (in_array($cotizacion->estatus, ['aceptada', 'completada'], true)) {
            return null;
        }

        return redirect()
            ->route('admin.cotizaciones.show', $cotizacion->id)
            ->with('error', 'La orden de taller solo estÃ¡ disponible cuando la cotizaciÃ³n estÃ¡ aceptada o completada.');
    }

    private function bastonesPorDetalle($detalles): array
    {
        $ids = [];
        foreach ($detalles as $detalle) {
            foreach ($detalle->materiales_varios ?? [] as $fila) {
                if (!empty($fila['insumo_id'])) {
                    $ids[] = (int) $fila['insumo_id'];
                }
            }
        }

        $insumos = Insumo::with('tipoInsumo')
            ->whereIn('id', array_unique($ids))
            ->get()
            ->keyBy('id');

        $resultado = [];
        foreach ($detalles as $detalle) {
            $numeros = [];
            $medidas = [];
            foreach ($detalle->materiales_varios ?? [] as $fila) {
                $insumo = $insumos->get((int) ($fila['insumo_id'] ?? 0));
                $tipo = $insumo?->tipoInsumo?->nombre ?? '';
                if (!$insumo || strcasecmp($tipo, 'Baston') !== 0) {
                    continue;
                }

                $cantidad = (float) ($fila['cantidad'] ?? 0);
                $numeros[] = rtrim(rtrim(number_format($cantidad, 2, '.', ''), '0'), '.');
                $medida = trim($insumo->primeraMedidaMostrar());
                if ($medida !== '') {
                    $medidas[] = $medida;
                }
            }

            $resultado[$detalle->id] = [
                'numero' => $numeros === [] ? null : implode(', ', $numeros),
                'medida' => $medidas === [] ? null : implode(', ', array_unique($medidas)),
            ];
        }

        return $resultado;
    }

    private function insumosCorredera($detalles)
    {
        $correderas = Insumo::with('tipoInsumo')
            ->where('borrado', 0)
            ->whereHas('tipoInsumo', function ($query) {
                $query->whereRaw('LOWER(nombre) like ?', ['%corredera%']);
            })
            ->orderBy('nombre')
            ->get();

        $ids = $correderas->pluck('id');
        $seleccionadas = collect($detalles)
            ->flatMap(fn ($detalle) => [$detalle->corredera_id, $detalle->corredera_tergal_id])
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique();
        $faltantes = $seleccionadas->diff($ids);
        if ($faltantes->isEmpty()) {
            return $correderas;
        }

        return $correderas
            ->concat(Insumo::with('tipoInsumo')->whereIn('id', $faltantes)->get())
            ->sortBy('nombre')
            ->values();
    }

    private function insumosCinta($detalles)
    {
        $cintas = Insumo::with('tipoInsumo')
            ->where('borrado', 0)
            ->whereHas('tipoInsumo', function ($query) {
                $query->whereRaw('LOWER(nombre) like ?', ['cinta%']);
            })
            ->orderBy('nombre')
            ->get();

        $ids = $cintas->pluck('id');
        $seleccionadas = collect($detalles)
            ->flatMap(fn ($detalle) => [$detalle->cinta_id, $detalle->cinta_tergal_id])
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique();
        $faltantes = $seleccionadas->diff($ids);
        if ($faltantes->isEmpty()) {
            return $cintas;
        }

        return $cintas
            ->concat(Insumo::with('tipoInsumo')->whereIn('id', $faltantes)->get())
            ->sortBy('nombre')
            ->values();
    }

    private function textosNumeroCorrederas($detalles): array
    {
        $textos = [];
        foreach ($detalles as $detalle) {
            $textos[$detalle->id] = [
                'cortina' => $this->textoConteoTaller(
                    $detalle->confeccion,
                    $detalle->descripcion_tela,
                    $detalle->apertura,
                    $detalle->ancho,
                    $detalle->corredera?->primeraMedidaMostrar(),
                    $detalle->espacio
                ),
                'tergal' => $this->textoConteoTaller(
                    $detalle->confeccion_tergal,
                    $detalle->descripcion_tergal,
                    $detalle->apertura_tergal,
                    $detalle->ancho_tergal_real,
                    $detalle->correderaTergal?->primeraMedidaMostrar(),
                    $detalle->espacio_tergal
                ),
            ];
        }

        return $textos;
    }

    private function textoConteoTaller($confeccion, $descripcion, $apertura, $ancho, $medidaCorredera, $espacio): array
    {
        if ($this->confeccionEsPatol($confeccion, $descripcion)) {
            return [
                'etiqueta' => 'ESPACIOS',
                'texto' => $this->textoEspaciosPatol($ancho, $espacio),
            ];
        }

        return [
            'etiqueta' => 'PINES',
            'texto' => $this->textoNumeroCorrederas($apertura, $ancho, $medidaCorredera),
        ];
    }

    private function confeccionEsPatol($confeccion, $descripcion): bool
    {
        $texto = trim((string) ($confeccion ?? ''));
        if ($texto === '') {
            $texto = trim((string) ($descripcion ?? ''));
        }

        $texto = mb_strtolower($texto);
        $texto = str_replace(['Ã¡', 'Ã©', 'Ã­', 'Ã³', 'Ãº'], ['a', 'e', 'i', 'o', 'u'], $texto);

        return preg_match('/\bpatol\b/u', $texto) === 1;
    }

    private function textoEspaciosPatol($ancho, $espacio): ?string
    {
        $anchoCm = $this->anchoCortinaEnCm($ancho);
        if ($anchoCm === null) {
            return null;
        }

        $espacioCm = (float) str_replace(',', '.', trim((string) ($espacio ?? '')));
        if ($espacioCm <= 0) {
            $espacioCm = 10;
        }

        $espacios = (int) floor(($anchoCm / $espacioCm) + 0.0001) + 2;

        return $espacios . ' ESPACIOS';
    }

    private function textoNumeroCorrederas($apertura, $ancho, $medidaCorredera): ?string
    {
        $medida = (float) str_replace(',', '.', (string) $medidaCorredera);
        $anchoCm = $this->anchoCortinaEnCm($ancho);
        if ($medida <= 0 || $anchoCm === null) {
            return null;
        }

        $medidaTexto = rtrim(rtrim(number_format($medida, 3, '.', ''), '0'), '.');
        $tipo = $this->normalizarApertura($apertura);
        if ($tipo === 'central') {
            $piezas = $this->redondearCorrederas(($anchoCm / 2) / $medida, true);

            return $piezas . ' PIN CADA LADO ' . $medidaTexto . ' CM';
        }

        if ($tipo === 'jalon') {
            $piezas = $this->redondearCorrederas($anchoCm / $medida, true);

            return $piezas . ' PIN ' . $medidaTexto . ' CM';
        }

        return null;
    }

    private function anchoCortinaEnCm($ancho): ?float
    {
        if ($ancho === null || $ancho === '') {
            return null;
        }

        $valor = (float) str_replace(',', '.', (string) $ancho);
        if ($valor <= 0) {
            return null;
        }

        return $valor <= 10 ? $valor * 100 : $valor;
    }

    private function normalizarApertura($apertura): ?string
    {
        $texto = mb_strtolower(trim((string) $apertura));
        $texto = str_replace(['Ã¡', 'Ã©', 'Ã­', 'Ã³', 'Ãº'], ['a', 'e', 'i', 'o', 'u'], $texto);

        if ($texto === 'central' || $texto === 'hibrido') {
            return 'central';
        }

        if (in_array($texto, ['izquierdo', 'derecho', 'jalon izquierdo', 'jalon derecho'], true)) {
            return 'jalon';
        }

        return null;
    }

    private function redondearCorrederas(float $valor, bool $par): int
    {
        $redondeado = (int) ceil($valor - 0.0000001);
        if ($redondeado < 1) {
            $redondeado = 1;
        }

        if ($par && $redondeado % 2 !== 0) {
            $redondeado++;
        }

        return $redondeado;
    }

    /** Descuento de bastilla en cm, segÃºn el cÃ³digo del cortinero. */
    private const BASTILLA_CM = [
        'FLOSTRACKH' => ['cortina' => 5.5, 'tergal' => 5.0],
        'FLOSTRACK' => ['cortina' => 5.5, 'tergal' => 5.0],
        'CRTM' => ['cortina' => 4.5, 'tergal' => 4.0],
        'CRTH' => ['cortina' => 1.5, 'tergal' => 1.0],
        'CRT' => ['cortina' => 4.0, 'tergal' => 3.5],
        'RMH' => ['cortina' => 1.5, 'tergal' => 5.0],
        'RM' => ['cortina' => 1.5, 'tergal' => 4.5],
    ];

    private function bastillasOrdenTaller($detalles): array
    {
        $resultado = [];
        foreach ($detalles as $detalle) {
            $sugerida = $this->bastillaPorCortinero($detalle->cortinero, 'cortina');
            $guardada = $detalle->bastilla_taller;
            $efectiva = ($guardada !== null && $guardada !== '')
                ? (float) $guardada
                : $sugerida['cm'];

            $sugeridaTergal = $this->bastillaPorCortinero($detalle->cortineroTergal, 'tergal');
            $guardadaTergal = $detalle->bastilla_taller_tergal;
            $efectivaTergal = ($guardadaTergal !== null && $guardadaTergal !== '')
                ? (float) $guardadaTergal
                : $sugeridaTergal['cm'];

            $resultado[$detalle->id] = [
                'codigo' => $sugerida['codigo'],
                'sugerida' => $sugerida['cm'],
                'efectiva' => $efectiva,
                'tergal' => [
                    'codigo' => $sugeridaTergal['codigo'],
                    'sugerida' => $sugeridaTergal['cm'],
                    'efectiva' => $efectivaTergal,
                ],
            ];
        }

        return $resultado;
    }

    private function bastillaPorCortinero($cortinero, string $tipo): array
    {
        $clave = strtoupper(preg_replace('/\s+/', '', (string) ($cortinero?->clave ?? '')));
        $codigos = array_keys(self::BASTILLA_CM);
        usort($codigos, fn ($a, $b) => strlen($b) <=> strlen($a));

        foreach ($codigos as $codigo) {
            if ($clave !== '' && str_starts_with($clave, $codigo)) {
                return [
                    'codigo' => $codigo,
                    'cm' => self::BASTILLA_CM[$codigo][$tipo],
                ];
            }
        }

        return ['codigo' => null, 'cm' => null];
    }

    private function idOrdenTaller($value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }

    private function numeroOrdenTaller($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return number_format((float) $value, 3, '.', '');
    }

    private function textoOrdenTaller($value): ?string
    {
        $texto = trim((string) ($value ?? ''));

        return $texto === '' ? null : $texto;
    }
}
