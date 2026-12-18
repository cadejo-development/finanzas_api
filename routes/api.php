<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\Finanzas\AdminCoreController;
use App\Http\Controllers\Api\Operaciones\MermaBarrilController;
use App\Http\Controllers\Api\Finanzas\AprobacionController;
use App\Http\Controllers\Api\Finanzas\ReglaAprobacionController;
use App\Http\Controllers\Api\Finanzas\CatalogosFinanzasController;
use App\Http\Controllers\Api\Finanzas\DashboardSolicitudesPagoController;
use App\Http\Controllers\Api\Finanzas\SolicitudPagoController;
use App\Http\Controllers\Api\Finanzas\SolicitudPagoDetalleController;
use App\Http\Controllers\Api\Finanzas\SolicitudPagoAdjuntoController;
use App\Http\Controllers\Api\Finanzas\PresupuestoUnidadController;
use App\Http\Controllers\Api\Finanzas\ReportesContaController;
use App\Http\Controllers\Api\Compras\VentasController;
use App\Http\Controllers\Api\Compras\ProductosController;
use App\Http\Controllers\Api\Compras\TipoCambioController;
use App\Http\Controllers\Api\Compras\PedidosController;
use App\Http\Controllers\Api\Compras\RecetasController;
use App\Http\Controllers\Api\Compras\RecetaCategoriasController;
use App\Http\Controllers\Api\Compras\AuditoriaRecetasController;
use App\Http\Controllers\Api\Compras\AuditoriaConteoController;
use App\Http\Controllers\Api\Compras\InventarioController;
use App\Http\Controllers\Api\Compras\InventarioReporteController;
use App\Http\Controllers\Api\Compras\ExportBriloController;
use App\Http\Controllers\Api\Compras\ComparadorBriloController;
use App\Http\Controllers\Api\Compras\SolicitudCargaRecetasController;
use App\Http\Controllers\Api\Compras\BrewRecetasController;
use App\Http\Controllers\Api\Compras\BrewLotesController;
use App\Http\Controllers\Api\Compras\BrewCatalogosController;
use App\Http\Controllers\Api\Compras\BrewLevaduraLotesController;
use App\Http\Controllers\Api\Compras\BrewMedicionesController;
use App\Http\Controllers\Api\Compras\BrewTastingController;
use App\Http\Controllers\Api\Compras\BrewAuditoriasController;
use App\Http\Controllers\Api\Compras\BrewKpiController;
use App\Http\Controllers\Api\PortalController;
use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\RRHH\CatalogosRRHHController;
use App\Http\Controllers\Api\RRHH\DashboardRRHHController;
use App\Http\Controllers\Api\RRHH\PermisosController;
use App\Http\Controllers\Api\RRHH\VacacionesController;
use App\Http\Controllers\Api\RRHH\IncapacidadesController;
use App\Http\Controllers\Api\RRHH\AmonestacionesController;
use App\Http\Controllers\Api\RRHH\DesvinculacionesController;
use App\Http\Controllers\Api\RRHH\RetractacionesController;
use App\Http\Controllers\Api\RRHH\TrasladosController;
use App\Http\Controllers\Api\RRHH\PeriodosPruebaTrasladoController;
use App\Http\Controllers\Api\RRHH\CambiosSalarialesController;
use App\Http\Controllers\Api\RRHH\DepartamentosController;
use App\Http\Controllers\Api\RRHH\ExpedienteController;
use App\Http\Controllers\Api\RRHH\CalendarioController;
use App\Http\Controllers\Api\RRHH\HistorialController;
use App\Http\Controllers\Api\RRHH\AusenciasController;
use App\Http\Controllers\Api\RRHH\ReportesRRHHController;
use App\Http\Controllers\Api\RRHH\HorariosController;
use App\Http\Controllers\Api\RRHH\PlantillasTurnoController;
use App\Http\Controllers\Api\RRHH\PlanillasController;
use App\Http\Controllers\Api\RRHH\MantenimientoPlanillaController;
use App\Http\Controllers\Api\RRHH\TipoPlanillaController;
use App\Http\Controllers\Api\GeoController;
use App\Http\Controllers\Api\Compras\MenuPublicoController;
use App\Http\Controllers\Api\RRHH\IngresoQRController;
use App\Http\Controllers\Api\RRHH\IngresoPersonalController;
use App\Http\Controllers\Api\RRHH\TipoContratoController;
use App\Http\Controllers\Api\RRHH\PlantillaContratoController;
use App\Http\Controllers\Api\RRHH\ContratoEmpleadoController;
use App\Http\Controllers\Api\RRHH\PropinasController;
use App\Http\Controllers\Api\RRHH\PropinasMantenimientoController;
use App\Http\Controllers\Api\RRHH\AsuetosController;
use App\Http\Controllers\Api\RRHH\HorasExtrasController;

// ─── Geo catálogos El Salvador (público, sin auth) ────────────────────────
Route::prefix('geo')->group(function () {
    Route::get('departamentos',                    [GeoController::class, 'departamentos']);
    Route::get('departamentos/{id}/distritos',     [GeoController::class, 'distritos']);
    Route::get('departamentos/{id}/municipios',   [GeoController::class, 'municipiosPorDepartamento']);
    Route::get('distritos/{id}/municipios',        [GeoController::class, 'municipios']);
    Route::get('municipios/{id}/ubicacion',        [GeoController::class, 'ubicacionMunicipio']);
});

// ─── Menú público (para sistema de reservas, sin auth) ────────────────────
Route::prefix('public')->group(function () {
    Route::get('menu', [MenuPublicoController::class, 'porSucursal']);

    // Formulario público de ingreso de empleado vía QR
    Route::get('ingreso/{token}',  [IngresoQRController::class, 'validar']);
    Route::post('ingreso/{token}', [IngresoQRController::class, 'registrar']);

    // Revisión de nivelación salarial por email (sin auth, validado por token)
    Route::get('nivelacion-revision/{token}',  [CambiosSalarialesController::class, 'mostrarRevision']);
    Route::post('nivelacion-revision/{token}', [CambiosSalarialesController::class, 'procesarRevision']);

    // Portal de empleo — sucursales activas (sin auth)
    Route::get('sucursales-activas', function () {
        $sucursales = \App\Models\Sucursal::where(fn($q) => $q->where('activa', true)->orWhereNull('activa'))
            ->orderBy('nombre')
            ->get(['id', 'nombre', 'codigo']);
        return response()->json(['data' => $sucursales]);
    });
});

// ─── Portal SSO (protegido con Sanctum) ──────────────────────────────────
Route::prefix('portal')->middleware('auth:sanctum')->group(function () {
    Route::get('sistemas', [PortalController::class, 'sistemas']);
});

// ─── Health check (público, sin auth) ─────────────────────────────────────
Route::get('ping', function () {
    $checks = [];

    foreach (['pgsql' => 'core', 'compras' => 'compras', 'pagos' => 'pagos', 'rrhh' => 'rrhh'] as $connection => $label) {
        try {
            \Illuminate\Support\Facades\DB::connection($connection)->getPdo();
            $checks[$label] = 'ok';
        } catch (\Throwable $e) {
            $checks[$label] = 'error: ' . $e->getMessage();
        }
    }

    $allOk = collect($checks)->every(fn ($v) => $v === 'ok');

    return response()->json([
        'status'    => $allOk ? 'ok' : 'degraded',
        'timestamp' => now()->toIso8601String(),
        'databases' => $checks,
    ], $allOk ? 200 : 503);
});

// ─── Autenticación (pública) ───────────────────────────────────────────────
Route::prefix('auth')->group(function () {
    Route::post('login',             [AuthController::class, 'login']);
    Route::post('password/request',  [AuthController::class, 'requestPasswordReset']);
    Route::post('password/verify',   [AuthController::class, 'verifyResetCode']);
    Route::post('password/reset',    [AuthController::class, 'resetPassword']);

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('logout',           [AuthController::class, 'logout']);
        Route::get('me',                [AuthController::class, 'me']);
        Route::post('password/change',  [AuthController::class, 'changePassword']);
    });
});

// ─── Pagos (protegido con Sanctum) ────────────────────────────────────────
Route::prefix('pagos')->middleware('auth:sanctum')->group(function () {
    Route::post('solicitudes-pago/preview', [SolicitudPagoController::class, 'preview']);
    Route::get('dashboard-solicitudes-pago', [DashboardSolicitudesPagoController::class, 'resumen']);
    Route::get('contribuyentes', [CatalogosFinanzasController::class, 'contribuyentes']);
    Route::get('formas-pago', [CatalogosFinanzasController::class, 'formasPago']);
    Route::get('proveedores',  [CatalogosFinanzasController::class, 'proveedores']);
    Route::post('proveedores', [CatalogosFinanzasController::class, 'storeProveedor']);

    // Catálogos generales (sucursales, centros de costo, estados)
    Route::get('catalogos', [CatalogosFinanzasController::class, 'index']);

    // Solicitud de Pago
    Route::apiResource('solicitudes-pago', SolicitudPagoController::class);
    Route::apiResource('solicitudes-pago.detalles', SolicitudPagoDetalleController::class);
    Route::apiResource('solicitudes-pago.adjuntos', SolicitudPagoAdjuntoController::class);

    // Subir adjunto (multipart)
    Route::post('solicitudes-pago/{solicitudId}/subir-adjunto', [SolicitudPagoAdjuntoController::class, 'subir']);

    // Flujo de aprobación
    Route::post('solicitudes-pago/{id}/enviar',        [SolicitudPagoController::class, 'enviar']);
    Route::post('solicitudes-pago/{id}/marcar-pagada', [SolicitudPagoController::class, 'marcarPagada']);
    Route::get('solicitudes-pago/{id}/aprobaciones',   [AprobacionController::class, 'cadena']);
    Route::post('solicitudes-pago/{id}/aprobar',       [AprobacionController::class, 'aprobar']);
    Route::post('solicitudes-pago/{id}/rechazar',      [AprobacionController::class, 'rechazar']);
    Route::post('solicitudes-pago/{id}/observar',      [AprobacionController::class, 'observar']);
    Route::get('mis-aprobaciones',                [AprobacionController::class, 'misAprobaciones']);
    Route::get('reglas-aprobacion',               [ReglaAprobacionController::class, 'index']);

    // Reportes Conta
    Route::get('reportes/conta/catalogos', [ReportesContaController::class, 'catalogos']);
    Route::get('reportes/conta/facturas',  [ReportesContaController::class, 'facturas']);

    // Presupuesto Unidad
    Route::get('mi-presupuesto', [PresupuestoUnidadController::class, 'miPresupuesto']);
    Route::apiResource('presupuestos-unidad', PresupuestoUnidadController::class);

    // ── Administración Core (solo admin) ──────────────────────────────────
    Route::prefix('admin')->group(function () {
        Route::get('sucursales',           [AdminCoreController::class, 'sucursalesIndex']);
        Route::post('sucursales',          [AdminCoreController::class, 'sucursalesStore']);
        Route::put('sucursales/{id}',      [AdminCoreController::class, 'sucursalesUpdate']);
        Route::delete('sucursales/{id}',   [AdminCoreController::class, 'sucursalesDestroy']);

        Route::get('centros-costo',        [AdminCoreController::class, 'centrosCostoIndex']);
        Route::post('centros-costo',       [AdminCoreController::class, 'centrosCostoStore']);
        Route::put('centros-costo/{id}',   [AdminCoreController::class, 'centrosCostoUpdate']);
        Route::delete('centros-costo/{id}',[AdminCoreController::class, 'centrosCostoDestroy']);

        Route::get('cargos',               [AdminCoreController::class, 'cargosIndex']);
        Route::post('cargos',              [AdminCoreController::class, 'cargosStore']);
        Route::put('cargos/{id}',          [AdminCoreController::class, 'cargosUpdate']);
        Route::delete('cargos/{id}',       [AdminCoreController::class, 'cargosDestroy']);

        Route::get('empleados',            [AdminCoreController::class, 'empleadosIndex']);
        Route::post('empleados',           [AdminCoreController::class, 'empleadosStore']);
        Route::put('empleados/{id}',       [AdminCoreController::class, 'empleadosUpdate']);
        Route::delete('empleados/{id}',    [AdminCoreController::class, 'empleadosDestroy']);

        Route::get('jefaturas',            [AdminCoreController::class, 'jefaturasIndex']);
        Route::post('jefaturas',           [AdminCoreController::class, 'jefaturasStore']);
        Route::put('jefaturas/{id}',       [AdminCoreController::class, 'jefaturasUpdate']);
        Route::delete('jefaturas/{id}',    [AdminCoreController::class, 'jefaturasDestroy']);

        Route::get('tipos-jefatura',       [AdminCoreController::class, 'tiposJefaturaIndex']);
        Route::get('tipos-sucursal',       [AdminCoreController::class, 'tiposSucursalIndex']);
    });
});

// ─── Compras (protegido con Sanctum) ──────────────────────────────────────
Route::prefix('compras')->middleware(['auth:sanctum', 'view-as'])->group(function () {
    // Catálogo de productos (paginado)
    Route::get('tipo-cambio',                    [TipoCambioController::class, 'index']);
    Route::get('catalogos',                      [ProductosController::class, 'catalogos']);
    Route::get('unidades',                       [ProductosController::class, 'unidades']);
    Route::get('sucursales',                     [ProductosController::class, 'sucursales']);
    Route::get('productos/siguiente-codigo',     [ProductosController::class, 'siguienteCodigo']);
    Route::get('productos',                      [ProductosController::class, 'index']);
    Route::get('productos/{id}/usos',            [ProductosController::class, 'usos']);
    Route::post('productos',          [ProductosController::class, 'store']);
    Route::put('productos/{id}',      [ProductosController::class, 'update']);
    Route::delete('productos/{id}',   [ProductosController::class, 'destroy']);

    // Pedidos (bandeja y consolidado)
    Route::get('pedidos/semanas',       [PedidosController::class, 'semanas']);
    Route::get('pedidos/consolidado',   [PedidosController::class, 'consolidado']);
    Route::get('pedidos/exportar-odc',  [PedidosController::class, 'exportarOdc']);
    Route::get('pedidos/mi-borrador',   [PedidosController::class, 'miBorrador']);
    Route::put('pedidos/{id}/items',    [PedidosController::class, 'guardarItems']);
    Route::post('pedidos/{id}/enviar',  [PedidosController::class, 'enviar']);
    Route::get('pedidos/{id}',          [PedidosController::class, 'show']);
    Route::get('pedidos',               [PedidosController::class, 'index']);

    // Recetas (CRUD + calculo de ingredientes + platos por sucursal + upload fotos)
    Route::post('recetas/calcular',                    [RecetasController::class, 'calcular']);
    Route::post('recetas/simular',                     [RecetasController::class, 'simular']);
    Route::get('recetas/dashboard',                    [RecetasController::class, 'dashboard']);
    Route::get('recetas/costos',                       [RecetasController::class, 'costos']);
    Route::get('recetas/tipos',                        [RecetasController::class, 'tipos']);
    Route::get('recetas/estados',                      [RecetasController::class, 'estados']);
    Route::get('recetas/para-filtro',                  [RecetasController::class, 'paraFiltro']);
    Route::get('recetas/reporte-ingredientes',         [RecetasController::class, 'reporteIngredientes']);
    Route::get('recetas/reporte-extras',               [RecetasController::class, 'reporteExtras']);
    Route::post('recetas/autorizar-masivo',            [RecetasController::class, 'autorizarMasivo']);
    Route::post('recetas/{id}/pdf',                    [RecetasController::class, 'pdf']);
    Route::patch('recetas/{id}/autorizar',             [RecetasController::class, 'autorizar']);
    Route::patch('recetas/{id}/platos-sucursal',       [RecetasController::class, 'setPlatosSucursal']);
    Route::get('upload/presign',                       [RecetasController::class, 'presignUpload']);
    Route::post('upload',                              [RecetasController::class, 'uploadFoto']);
    Route::apiResource('recetas',            RecetasController::class)->only(['index', 'show', 'store', 'update', 'destroy'])->whereNumber('receta');
    // Catálogo de categorías de recetas
    Route::apiResource('receta-categorias',  RecetaCategoriasController::class)->only(['index', 'store', 'update', 'destroy']);

    // Auditorías de recetas
    Route::get('auditorias/dashboard',       [AuditoriaRecetasController::class, 'dashboard']);
    Route::get('auditorias/catalogos',       [AuditoriaRecetasController::class, 'catalogos']);
    Route::get('auditorias/criterios',       [AuditoriaRecetasController::class, 'criterios']);
    Route::get('auditorias',                 [AuditoriaRecetasController::class, 'index']);
    Route::post('auditorias',                [AuditoriaRecetasController::class, 'store']);
    Route::get('auditorias/{id}',            [AuditoriaRecetasController::class, 'show']);
    Route::delete('auditorias/{id}',         [AuditoriaRecetasController::class, 'destroy']);
    Route::get('auditorias/{id}/items',      [AuditoriaRecetasController::class, 'itemsShow']);
    Route::post('auditorias/{id}/items',     [AuditoriaRecetasController::class, 'itemsSave']);
    Route::post('auditorias/{id}/responder', [AuditoriaRecetasController::class, 'responder']);
    Route::post('auditorias/{id}/cerrar',    [AuditoriaRecetasController::class, 'cerrar']);
    Route::post('auditorias/{id}/reabrir',   [AuditoriaRecetasController::class, 'reabrir']);
    Route::post('auditorias/{id}/pdf',       [AuditoriaRecetasController::class, 'pdf']);
    // Multi-receta
    Route::post('auditorias/{id}/recetas',                           [AuditoriaRecetasController::class, 'recetasStore']);
    Route::put('auditorias/{id}/recetas/{itemId}',                   [AuditoriaRecetasController::class, 'recetasUpdate']);
    Route::delete('auditorias/{id}/recetas/{itemId}',                [AuditoriaRecetasController::class, 'recetasDestroy']);
    Route::get('auditorias/{id}/recetas/{itemId}/items',             [AuditoriaRecetasController::class, 'recetaItemsShow']);
    Route::post('auditorias/{id}/recetas/{itemId}/items',            [AuditoriaRecetasController::class, 'recetaItemsSave']);

    // Ventas semanales
    Route::get('ventas',              [VentasController::class, 'index']);
    Route::get('ventas/sugerencia',   [VentasController::class, 'sugerencia']);
    Route::get('ventas/pivot',          [VentasController::class, 'pivot']);
    Route::get('ventas/consumo-receta',        [VentasController::class, 'consumoReceta']);
    Route::get('ventas/consumo-ingredientes',  [VentasController::class, 'consumoIngredientes']);
    Route::get('ventas/proyeccion',                       [VentasController::class, 'proyeccion']);
    Route::get('ventas/proyeccion-ingredientes',          [VentasController::class, 'proyeccionIngredientes']);
    Route::get('ventas/proyeccion-ingrediente-detalle',   [VentasController::class, 'proyeccionIngredienteDetalle']);
    Route::get('ventas/consumo-brilo',                    [VentasController::class, 'consumoBrilo']);
    Route::get('ventas/{id}',                  [VentasController::class, 'show']);
    Route::post('ventas/import',      [VentasController::class, 'import']);

    // Comparador Brilo ↔ Sistema
    Route::get('comparador-brilo',                          [ComparadorBriloController::class, 'index']);
    Route::get('comparador-brilo/{codigo}/detalle',         [ComparadorBriloController::class, 'detalle']);
    Route::get('comparador-brilo/{codigo}/historial',       [ComparadorBriloController::class, 'historial']);
    Route::get('comparador-brilo/{codigo}/precios-sucursal', [ComparadorBriloController::class, 'preciosSucursal']);

    // Exportación BRILO — recetas/productos
    Route::get('export/brilo/materiales-x-producto',  [ExportBriloController::class, 'materialesXProducto']);
    Route::get('export/brilo/productos',               [ExportBriloController::class, 'productos']);
    Route::get('export/brilo/recetas-ven',             [ExportBriloController::class, 'recetasVen']);
    Route::post('export/brilo/resetear-modificados',   [ExportBriloController::class, 'resetearModificados']);

    // Exportación BRILO — conteo físico mensual
    Route::get('export/conteo/estado',              [\App\Http\Controllers\Api\Compras\ExportConteoController::class, 'estado']);
    Route::get('export/conteo/config',              [\App\Http\Controllers\Api\Compras\ExportConteoController::class, 'config']);
    Route::put('export/conteo/config/{sucursal_id}',[\App\Http\Controllers\Api\Compras\ExportConteoController::class, 'guardarConfig']);
    Route::get('export/conteo/csv/{auditoria_id}',  [\App\Http\Controllers\Api\Compras\ExportConteoController::class, 'generarCsv']);

    // Solicitudes de carga a BRILO
    Route::get('solicitudes-carga',        [SolicitudCargaRecetasController::class, 'index']);
    Route::post('solicitudes-carga',       [SolicitudCargaRecetasController::class, 'store']);
    Route::patch('solicitudes-carga/{id}', [SolicitudCargaRecetasController::class, 'update']);

    // Inventario
    Route::get('inventario/estadisticas',       [InventarioController::class, 'estadisticas']);
    Route::get('inventario/prod-seg',           [InventarioController::class, 'prodSegStats']);
    Route::get('inventario/prod-seg-historico', [InventarioController::class, 'prodSegHistorico']);
    Route::get('inventario/fechas-conteo',      [InventarioController::class, 'fechasConteo']);
    Route::get('inventario/reporte-conteo',     [InventarioReporteController::class, 'generar']);
    Route::get('inventario/pedido-sugerido',    [InventarioController::class, 'pedidoSugerido']);
    Route::get('inventario/consumo',            [InventarioController::class, 'consumo']);
    Route::get('inventario/movimientos',        [InventarioController::class, 'movimientos']);
    Route::get('inventario',                    [InventarioController::class, 'index']);
    Route::post('inventario/cargar',            [InventarioController::class, 'cargar']);
    Route::post('inventario/ajuste',            [InventarioController::class, 'ajuste']);
    Route::post('inventario/aplicar-consumo',   [InventarioController::class, 'aplicarConsumo']);
    Route::post('inventario/agregar-al-pedido', [InventarioController::class, 'agregarAlPedido']);
    Route::post('inventario/aplicar-conteo',        [InventarioController::class, 'aplicarConteo']);
    Route::post('inventario/secciones-masivas',     [InventarioController::class, 'asignarSeccionesMasivas']);
    Route::put('inventario/{id}/stock-minimo',  [InventarioController::class, 'actualizarStockMinimo']);
    Route::patch('inventario/{id}/seccion',     [InventarioController::class, 'actualizarSeccion']);
    Route::patch('inventario/toggle-activo-producto', [InventarioController::class, 'toggleActivoPorProducto']);
    Route::patch('inventario/{id}/activo',      [InventarioController::class, 'toggleActivo']);
    Route::get('inventario/borradores-activos', [InventarioController::class, 'borradoresActivos']);
    Route::get('inventario/borrador',           [InventarioController::class, 'getBorrador']);
    Route::put('inventario/borrador',           [InventarioController::class, 'saveBorrador']);
    Route::delete('inventario/borrador',        [InventarioController::class, 'deleteBorrador']);
    Route::patch('inventario/borrador/aplicado',[InventarioController::class, 'marcarBorradorAplicado']);
    Route::get('inventario/conteo-hoy',         [InventarioController::class, 'conteoHoy']);
    Route::get('inventario/brilo-historico',    [InventarioController::class, 'briloHistorico']);
    Route::post('inventario/reabrir-conteo',    [InventarioController::class, 'reabrirConteo']);
    Route::get('inventario/solicitudes-correccion',                      [InventarioController::class, 'getSolicitudesCorreccion']);
    Route::post('inventario/solicitar-correccion',                       [InventarioController::class, 'solicitarCorreccion']);
    Route::post('inventario/solicitudes-correccion/{id}/aprobar',        [InventarioController::class, 'aprobarCorreccion']);
    Route::post('inventario/solicitudes-correccion/{id}/rechazar',       [InventarioController::class, 'rechazarCorreccion']);

    // Auditoría de conteo mensual
    Route::get('inventario/auditoria-conteo',                            [AuditoriaConteoController::class, 'getAuditoria']);
    Route::post('inventario/auditoria-conteo/iniciar',                   [AuditoriaConteoController::class, 'iniciar']);
    Route::get('inventario/auditoria-conteo/fechas',                     [AuditoriaConteoController::class, 'fechas']);
    Route::get('inventario/auditoria-conteo/estadisticas-directas',      [AuditoriaConteoController::class, 'getEstadisticasDirectas']);
    Route::put('inventario/auditoria-conteo/{id}/item/{productoId}',     [AuditoriaConteoController::class, 'actualizarItem']);
    Route::get('inventario/auditoria-conteo/{id}/borrador',              [AuditoriaConteoController::class, 'getBorrador']);
    Route::put('inventario/auditoria-conteo/{id}/borrador',              [AuditoriaConteoController::class, 'saveBorrador']);
    Route::get('inventario/auditoria-conteo/{id}/estadisticas',          [AuditoriaConteoController::class, 'getEstadisticas']);
    Route::put('inventario/auditoria-conteo/{id}/justificar/{pid}',             [AuditoriaConteoController::class, 'guardarJustificacion']);
    Route::post('inventario/auditoria-conteo/{id}/justificar/{pid}/imagen',     [AuditoriaConteoController::class, 'subirImagenJustificacion']);
    Route::put('inventario/auditoria-conteo/justificar-directa',                [AuditoriaConteoController::class, 'guardarJustificacionDirecta']);
    Route::post('inventario/auditoria-conteo/justificar-directa/imagen',        [AuditoriaConteoController::class, 'subirImagenJustificacionDirecta']);
    Route::post('inventario/auditoria-conteo/enviar-justificaciones',           [AuditoriaConteoController::class, 'enviarJustificaciones']);
    Route::post('inventario/auditoria-conteo/{id}/cerrar',               [AuditoriaConteoController::class, 'cerrar']);
    Route::post('inventario/auditoria-conteo/{id}/reabrir',              [AuditoriaConteoController::class, 'reabrir']);
    Route::post('inventario/auditoria-conteo/{id}/responder',            [AuditoriaConteoController::class, 'responder']);

    // ─── Producción Cervecera ────────────────────────────────────────────────
    Route::prefix('brew')->group(function () {
        // Recetas de producción
        Route::get('recetas',                        [BrewRecetasController::class, 'index']);
        Route::get('recetas/{id}',                   [BrewRecetasController::class, 'show']);
        Route::post('recetas',                       [BrewRecetasController::class, 'store']);
        Route::put('recetas/{id}',                   [BrewRecetasController::class, 'update']);
        Route::delete('recetas/{id}',                [BrewRecetasController::class, 'destroy']);
        Route::get('recetas/{id}/dias-objetivo',     [BrewRecetasController::class, 'diasObjetivo']);
        Route::put('recetas/{id}/dias-objetivo',     [BrewRecetasController::class, 'guardarDiasObjetivo']);

        // Lotes — rutas fijas primero para evitar que {id} las capture
        Route::get('lotes/siguiente-codigo',   [BrewLotesController::class, 'siguienteCodigo']);
        Route::get('lotes',                    [BrewLotesController::class, 'index']);
        Route::post('lotes',                   [BrewLotesController::class, 'store']);
        Route::get('lotes/{id}',               [BrewLotesController::class, 'show']);
        Route::patch('lotes/{id}',             [BrewLotesController::class, 'update']);
        Route::get('lotes/{id}/reporte',       [BrewLotesController::class, 'reporte']);

        // Etapas del wizard
        Route::patch('lotes/{id}/num-cocciones', [BrewLotesController::class, 'cambiarNumCocciones']);
        Route::put('lotes/{id}/coccion',       [BrewLotesController::class, 'guardarCoccion']);
        Route::put('lotes/{id}/filtracion',    [BrewLotesController::class, 'guardarFiltracion']);
        Route::put('lotes/{id}/fermentacion',  [BrewLotesController::class, 'guardarFermentacion']);
        Route::put('lotes/{id}/seguimiento',   [BrewLotesController::class, 'guardarSeguimiento']);
        Route::put('lotes/{id}/llenado',       [BrewLotesController::class, 'guardarLlenado']);
        Route::patch('lotes/{id}/ingredientes/{ingId}', [BrewLotesController::class, 'updateIngrediente']);
        Route::post('lotes/{id}/ingredientes',           [BrewLotesController::class, 'createIngrediente']);
        Route::post('lotes/{id}/fermentacion/pitches-adicionales',          [BrewLotesController::class, 'storeAdicionLevadura']);
        Route::delete('lotes/{id}/fermentacion/pitches-adicionales/{pid}',  [BrewLotesController::class, 'destroyAdicionLevadura']);

        // Utilidades
        Route::get('empleados-planta',         [BrewLotesController::class, 'empleadosPlanta']);
        Route::get('estadisticas',             [BrewLotesController::class, 'estadisticas']);

        // Inventario de levaduras
        Route::get('levadura-lotes',                       [BrewLevaduraLotesController::class, 'index']);
        Route::post('levadura-lotes',                      [BrewLevaduraLotesController::class, 'store']);
        Route::get('levadura-lotes/{id}',                  [BrewLevaduraLotesController::class, 'show']);
        Route::put('levadura-lotes/{id}',                  [BrewLevaduraLotesController::class, 'update']);
        Route::delete('levadura-lotes/{id}',               [BrewLevaduraLotesController::class, 'destroy']);
        Route::post('levadura-lotes/{id}/pitches',         [BrewLevaduraLotesController::class, 'storePitch']);
        Route::delete('levadura-lotes/{id}/pitches/{pid}', [BrewLevaduraLotesController::class, 'destroyPitch']);

        // Mediciones diarias
        Route::get('mediciones',                   [BrewMedicionesController::class, 'index']);
        Route::post('mediciones',                  [BrewMedicionesController::class, 'store']);
        Route::delete('mediciones/{fecha}',        [BrewMedicionesController::class, 'destroy']);

        // Tasting Botella
        Route::get('tasting/lotes',                [BrewTastingController::class, 'lotesDisponibles']);
        Route::get('tasting',                      [BrewTastingController::class, 'index']);
        Route::post('tasting',                     [BrewTastingController::class, 'store']);
        Route::get('tasting/{id}',                 [BrewTastingController::class, 'show']);
        Route::delete('tasting/{id}',              [BrewTastingController::class, 'destroy']);
        Route::get('tasting/lotes/{loteId}/hitos', [BrewTastingController::class, 'hitosLote']);

        // Auditorías RTCA BPM
        Route::get('auditorias',                        [BrewAuditoriasController::class, 'index']);
        Route::post('auditorias',                       [BrewAuditoriasController::class, 'store']);
        Route::get('auditorias/{id}',                   [BrewAuditoriasController::class, 'show']);
        Route::put('auditorias/{id}',                   [BrewAuditoriasController::class, 'update']);
        Route::delete('auditorias/{id}',                [BrewAuditoriasController::class, 'destroy']);
        Route::put('auditorias/{id}/scores',            [BrewAuditoriasController::class, 'saveScores']);
        Route::put('auditorias/{id}/findings',          [BrewAuditoriasController::class, 'saveFindings']);
        Route::post('auditorias/{id}/seguimientos',     [BrewAuditoriasController::class, 'storeSeguimiento']);

        // KPI Perfil de Cerveza
        Route::get('kpi/catalog',                       [BrewKpiController::class, 'catalogIndex']);
        Route::post('kpi/catalog',                      [BrewKpiController::class, 'catalogStore']);
        Route::put('kpi/catalog/{id}',                  [BrewKpiController::class, 'catalogUpdate']);
        Route::delete('kpi/catalog/{id}',               [BrewKpiController::class, 'catalogDestroy']);
        Route::get('kpi/records',                       [BrewKpiController::class, 'index']);
        Route::post('kpi/records',                      [BrewKpiController::class, 'store']);
        Route::post('kpi/records/bulk',                 [BrewKpiController::class, 'bulkStore']);
        Route::put('kpi/records/{id}',                  [BrewKpiController::class, 'update']);
        Route::delete('kpi/records/{id}',               [BrewKpiController::class, 'destroy']);

        // Catálogos (Brilo + local)
        Route::prefix('catalogos')->group(function () {
            Route::get('maltas',         [BrewCatalogosController::class, 'maltas']);
            Route::get('lupulos',        [BrewCatalogosController::class, 'lupulos']);
            Route::get('cervezas',       [BrewCatalogosController::class, 'cervezas']);
            Route::get('levaduras',       [BrewCatalogosController::class, 'levaduras']);
            Route::get('minerales',       [BrewCatalogosController::class, 'minerales']);
            Route::get('materias-primas',    [BrewCatalogosController::class, 'materiasPrimas']);
            Route::get('ingredientes-boil',  [BrewCatalogosController::class, 'ingredientesBoil']);
        });
    });

    // ── Merma de Barril ────────────────────────────────────────────────────
    Route::prefix('merma-barril')->group(function () {
        // Catálogos
        Route::get('config',                    [MermaBarrilController::class, 'config']);
        Route::put('config',                    [MermaBarrilController::class, 'updateConfig']);
        Route::get('presentaciones',            [MermaBarrilController::class, 'presentaciones']);
        Route::get('cervezas',                  [MermaBarrilController::class, 'cervezas']);
        Route::get('cervezas/todas',            [MermaBarrilController::class, 'cervezasAll']);
        Route::post('cervezas',                 [MermaBarrilController::class, 'storeCerveza']);
        Route::put('cervezas/{id}',             [MermaBarrilController::class, 'updateCerveza']);

        // Inventario
        Route::get('inventarios/hoy',           [MermaBarrilController::class, 'inventarioHoy']);
        Route::get('inventarios/historial',     [MermaBarrilController::class, 'historial']);
        Route::post('inventarios',              [MermaBarrilController::class, 'store']);
        Route::get('inventarios/{id}',          [MermaBarrilController::class, 'show']);
        Route::post('inventarios/{id}/cerrar',  [MermaBarrilController::class, 'cerrar']);
        Route::post('inventarios/{id}/sync-items', [MermaBarrilController::class, 'syncItems']);
        Route::post('inventarios/{id}/aprobar', [MermaBarrilController::class, 'aprobar']);

        // Items por cerveza
        Route::put('inventarios/{invId}/items/{itemId}', [MermaBarrilController::class, 'updateItem']);

        // Barriles conectados
        Route::post('inventarios/{invId}/items/{itemId}/kegs',          [MermaBarrilController::class, 'storeKeg']);
        Route::put('inventarios/{invId}/items/{itemId}/kegs/{kegId}',   [MermaBarrilController::class, 'updateKeg']);
        Route::delete('inventarios/{invId}/items/{itemId}/kegs/{kegId}',[MermaBarrilController::class, 'destroyKeg']);

        // Entradas
        Route::post('inventarios/{invId}/entradas',          [MermaBarrilController::class, 'storeEntrada']);
        Route::delete('inventarios/{invId}/entradas/{id}',   [MermaBarrilController::class, 'destroyEntrada']);

        // Merma física
        Route::put('inventarios/{invId}/merma-fisica',       [MermaBarrilController::class, 'updateFisica']);

        // Cocina
        Route::post('inventarios/{invId}/cocina',            [MermaBarrilController::class, 'storeCocina']);
        Route::delete('inventarios/{invId}/cocina/{id}',     [MermaBarrilController::class, 'destroyCocina']);

        // Otros usos
        Route::post('inventarios/{invId}/otros-usos',        [MermaBarrilController::class, 'storeOtroUso']);
        Route::delete('inventarios/{invId}/otros-usos/{id}', [MermaBarrilController::class, 'destroyOtroUso']);

        // Ventas Brilo (solo lectura)
        Route::get('inventarios/{invId}/ventas',             [MermaBarrilController::class, 'ventasBrilo']);

        // Audit log
        Route::get('inventarios/{invId}/audit',              [MermaBarrilController::class, 'auditLog']);

        // Dashboard gerencial
        Route::get('dashboard',                              [MermaBarrilController::class, 'dashboard']);

        // Estadísticas multi-sucursal (admin / cervecero)
        Route::get('estadisticas',                           [MermaBarrilController::class, 'estadisticas']);
    });
});

// ─── Admin Portal (protegido con Sanctum + portal_admin) ────────────────
Route::prefix('admin')->middleware('auth:sanctum')->group(function () {
    // Usuarios / Empleados
    Route::get('usuarios',                              [AdminController::class, 'usuarios']);
    Route::get('users-list',                            [AdminController::class, 'usersList']);
    Route::get('catalogos',                             [AdminController::class, 'catalogos']);
    Route::post('empleados',                                     [AdminController::class, 'storeEmpleado']);
    Route::post('usuarios/{empleadoId}/crear-usuario',           [AdminController::class, 'crearUsuario']);
    Route::post('empleados/{empleadoId}/vincular/{userId}',      [AdminController::class, 'vincularUsuario']);
    Route::delete('empleados/{empleadoId}/vincular',             [AdminController::class, 'desvincularUsuario']);
    Route::patch('empleados/{id}',                      [AdminController::class, 'updateEmpleado']);
    Route::post('empleados/{id}/inactivar-duplicado',   [AdminController::class, 'inactivarDuplicado']);
    Route::patch('users/{userId}/toggle',               [AdminController::class, 'toggleUser']);
    Route::patch('users/{userId}/password',             [AdminController::class, 'cambiarPassword']);
    Route::patch('users/{userId}',                      [AdminController::class, 'updateUser']);

    // Roles
    Route::get('roles',               [AdminController::class, 'roles']);
    Route::post('roles',              [AdminController::class, 'storeRol']);
    Route::patch('roles/{id}',        [AdminController::class, 'updateRol']);
    Route::delete('roles/{id}',       [AdminController::class, 'deleteRol']);

    // Asignación roles ↔ usuarios
    Route::get('users/{userId}/roles',              [AdminController::class, 'rolesDeUsuario']);
    Route::post('users/{userId}/roles/{roleId}',    [AdminController::class, 'asignarRol']);
    Route::delete('users/{userId}/roles/{roleId}',  [AdminController::class, 'quitarRol']);

    // Permisos directos por usuario
    Route::get('users/{userId}/permisos',            [AdminController::class, 'getPermisosUsuario']);
    Route::post('users/{userId}/permisos/{permId}',  [AdminController::class, 'asignarPermiso']);
    Route::delete('users/{userId}/permisos/{permId}',[AdminController::class, 'quitarPermiso']);

    // Listar permisos disponibles por sistema
    Route::get('permisos',                           [AdminController::class, 'permisos']);

    // Sucursales adicionales (multi-sucursal)
    Route::get('users/{userId}/sucursales',          [AdminController::class, 'getSucursalesUsuario']);
    Route::put('users/{userId}/sucursales',          [AdminController::class, 'setSucursalesUsuario']);

    // Asignaciones inventario por rol (contador_inv / auditor_inv)
    Route::get('users/{userId}/inventario-sucursales', [AdminController::class, 'getInventarioSucursales']);
    Route::put('users/{userId}/inventario-sucursales', [AdminController::class, 'setInventarioSucursales']);

    // Sistemas
    Route::get('sistemas',              [AdminController::class, 'sistemas']);
    Route::patch('sistemas/{id}',       [AdminController::class, 'updateSistema']);
});

// ─── RRHH (protegido con Sanctum + rol jefatura o admin o empleado o gerencia_ops o analistas) ─
Route::prefix('rrhh')->middleware(['auth:sanctum', 'role:jefatura,portal_admin,rrhh_admin,empleado,gerencia_ops,rrhh_analista,rrhh_analista_jr,tecnico_planillas', 'view-as'])->group(function () {

    // Catálogos + equipo a cargo
    Route::get('catalogos', [CatalogosRRHHController::class, 'index']);

    // Dashboard KPIs
    Route::get('dashboard',                  [DashboardRRHHController::class, 'resumen']);
    Route::get('dashboard/demograficos',     [DashboardRRHHController::class, 'demograficos']);
    Route::get('dashboard/charts',           [DashboardRRHHController::class, 'charts']);
    Route::get('dashboard/indicadores',      [\App\Http\Controllers\Api\RRHH\DashboardIndicadoresController::class, 'index'])
        ->middleware('role:rrhh_admin,tecnico_planillas,portal_admin,rrhh_analista,rrhh_analista_jr,direccion');
    Route::get('pendientes-revision',        [DashboardRRHHController::class, 'pendientesRevision']);
    Route::get('mi-equipo',                  [\App\Http\Controllers\Api\RRHH\MiEquipoController::class, 'index']);
    Route::post('mi-equipo/evaluacion-prueba/{periodoId}', [\App\Http\Controllers\Api\RRHH\MiEquipoController::class, 'evaluarPrueba']);

    // Calendario de equipo
    Route::get('calendario', [CalendarioController::class, 'index']);

    // Asuetos — lectura para todos los roles RRHH
    Route::get('asuetos',       [AsuetosController::class, 'index']);
    Route::get('asuetos/rango', [AsuetosController::class, 'porSucursalRango']);

    // Historial unificado
    Route::get('historial', [HistorialController::class, 'index']);

    // Permisos
    Route::get('permisos/saldos',         [PermisosController::class, 'saldos']);
    Route::get('permisos/saldos-cadejo',  [PermisosController::class, 'saldosCadejo']);
    Route::get('permisos',                [PermisosController::class, 'index']);
    Route::post('permisos',               [PermisosController::class, 'store']);
    Route::get('permisos/{id}',           [PermisosController::class, 'show']);
    Route::put('permisos/{id}',           [PermisosController::class, 'update']);
    Route::delete('permisos/{id}',        [PermisosController::class, 'destroy']);
    Route::get('permisos/{id}/descargar', [PermisosController::class, 'descargar']);

    // Vacaciones
    Route::get('vacaciones/saldos',     [VacacionesController::class, 'saldos']);
    Route::get('vacaciones',            [VacacionesController::class, 'index']);
    Route::post('vacaciones',           [VacacionesController::class, 'store']);
    Route::get('vacaciones/{id}',       [VacacionesController::class, 'show']);
    Route::put('vacaciones/{id}',       [VacacionesController::class, 'update']);
    Route::delete('vacaciones/{id}',    [VacacionesController::class, 'destroy']);

    // Incapacidades
    Route::get('incapacidades',                      [IncapacidadesController::class, 'index']);
    Route::post('incapacidades',                     [IncapacidadesController::class, 'store']);
    Route::get('incapacidades/{id}',                 [IncapacidadesController::class, 'show']);
    Route::put('incapacidades/{id}',                 [IncapacidadesController::class, 'update']);
    Route::delete('incapacidades/{id}',              [IncapacidadesController::class, 'destroy']);
    Route::patch('incapacidades/{id}/homologar',     [IncapacidadesController::class, 'homologar']);
    Route::get('incapacidades/{id}/archivo',         [IncapacidadesController::class, 'archivo']);

    // Amonestaciones
    Route::get('amonestaciones',                    [AmonestacionesController::class, 'index']);
    Route::post('amonestaciones',                   [AmonestacionesController::class, 'store']);
    Route::get('amonestaciones/{id}',               [AmonestacionesController::class, 'show']);
    Route::put('amonestaciones/{id}',               [AmonestacionesController::class, 'update']);
    Route::delete('amonestaciones/{id}',            [AmonestacionesController::class, 'destroy']);
    Route::get('amonestaciones/{id}/descargar',     [AmonestacionesController::class, 'descargar']);
    Route::get('amonestaciones/{id}/pdf',           [AmonestacionesController::class, 'pdf']);
    Route::patch('amonestaciones/{id}/invalidar',   [AmonestacionesController::class, 'invalidar']);
    Route::post('amonestaciones/{id}/aprobar',      [AmonestacionesController::class, 'aprobar']);
    Route::post('amonestaciones/{id}/rechazar',     [AmonestacionesController::class, 'rechazar']);

    // Ingreso de Personal y Período de Prueba
    Route::get('ingresos/criterios-evaluacion',             [IngresoPersonalController::class, 'criteriosEvaluacion']);
    Route::get('ingresos',                                  [IngresoPersonalController::class, 'index']);
    Route::post('ingresos',                                 [IngresoPersonalController::class, 'store']);
    Route::get('ingresos/{id}',                             [IngresoPersonalController::class, 'show']);
    Route::delete('ingresos/{id}',                          [IngresoPersonalController::class, 'destroy']);
    Route::patch('ingresos/{id}/confirmacion',              [IngresoPersonalController::class, 'confirmar']);
    Route::patch('ingresos/{id}/periodo-prueba',            [IngresoPersonalController::class, 'actualizarPeriodoPrueba']);
    Route::patch('periodos-prueba/empleado/{empleadoId}/inicio-salarios', [IngresoPersonalController::class, 'inicioSalarios'])
        ->middleware('role:rrhh_admin,tecnico_planillas');

    // Contratos por empleado (desde expediente, sin ingreso)
    Route::get('empleados/{empleadoId}/validar-contrato',   [ContratoEmpleadoController::class, 'validarDatos']);
    Route::get('empleados/{empleadoId}/contratos',          [ContratoEmpleadoController::class, 'porEmpleado']);
    Route::post('empleados/{empleadoId}/contratos',         [ContratoEmpleadoController::class, 'storeParaEmpleado']);

    // Suspensiones de contrato
    Route::get('empleados/{empleadoId}/suspensiones',               [\App\Http\Controllers\Api\RRHH\SuspensionEmpleadoController::class, 'index']);
    Route::post('empleados/{empleadoId}/suspensiones',              [\App\Http\Controllers\Api\RRHH\SuspensionEmpleadoController::class, 'store']);
    Route::delete('empleados/{empleadoId}/suspensiones/{id}',       [\App\Http\Controllers\Api\RRHH\SuspensionEmpleadoController::class, 'destroy']);
    Route::post('suspensiones/vencer-expiradas',                    [\App\Http\Controllers\Api\RRHH\SuspensionEmpleadoController::class, 'vencerExpiradas']);

    // Aprobación de horas extras antes del cierre de planilla
    Route::get('aprobaciones-horas-extras',              [\App\Http\Controllers\Api\RRHH\AprobacionHorasExtrasController::class, 'index']);
    Route::post('aprobaciones-horas-extras',             [\App\Http\Controllers\Api\RRHH\AprobacionHorasExtrasController::class, 'store']);
    Route::post('aprobaciones-horas-extras/bulk',        [\App\Http\Controllers\Api\RRHH\AprobacionHorasExtrasController::class, 'bulk']);

    // Contratos por ingreso
    Route::get('ingresos/{ingresoId}/contratos',            [ContratoEmpleadoController::class, 'porIngreso']);
    Route::post('ingresos/{ingresoId}/contratos',           [ContratoEmpleadoController::class, 'store']);

    // Contratos — acciones individuales
    Route::patch('contratos/{id}/estado',                   [ContratoEmpleadoController::class, 'actualizarEstado']);
    Route::get('contratos/{id}/preview',                    [ContratoEmpleadoController::class, 'preview']);
    Route::get('contratos/{id}/pdf',                        [ContratoEmpleadoController::class, 'pdf']);

    // Desvinculaciones (despidos + renuncias, filtrar por ?tipo=despido|renuncia)
    Route::get('desvinculaciones',                  [DesvinculacionesController::class, 'index']);
    Route::post('desvinculaciones',                 [DesvinculacionesController::class, 'store']);
    Route::get('desvinculaciones/{id}',             [DesvinculacionesController::class, 'show']);
    Route::put('desvinculaciones/{id}',             [DesvinculacionesController::class, 'update']);
    Route::patch('desvinculaciones/{id}/resolver',  [DesvinculacionesController::class, 'resolver']);
    Route::delete('desvinculaciones/{id}',          [DesvinculacionesController::class, 'destroy']);
    Route::get('desvinculaciones/{id}/descargar',   [DesvinculacionesController::class, 'descargar']);
    // Liquidación al retiro: solo nómina (admin RRHH y técnico de planillas)
    Route::get('desvinculaciones/{id}/liquidacion', [DesvinculacionesController::class, 'liquidacion'])
        ->middleware('role:rrhh_admin,tecnico_planillas');
    Route::put('desvinculaciones/{id}/liquidacion', [DesvinculacionesController::class, 'guardarLiquidacion'])
        ->middleware('role:rrhh_admin,tecnico_planillas');
    Route::get('desvinculaciones/{id}/finiquito', [DesvinculacionesController::class, 'finiquito'])
        ->middleware('role:rrhh_admin,tecnico_planillas');

    // Retractaciones de renuncia
    Route::get ('retractaciones',                    [RetractacionesController::class, 'index']);
    Route::post ('retractaciones',                   [RetractacionesController::class, 'store']);
    Route::post ('retractaciones/directa',           [RetractacionesController::class, 'directa']);
    Route::post ('retractaciones/{id}/aprobar',      [RetractacionesController::class, 'aprobar']);
    Route::post ('retractaciones/{id}/rechazar',     [RetractacionesController::class, 'rechazar']);

    // Traslados
    Route::get('traslados',         [TrasladosController::class, 'index']);
    Route::post('traslados',        [TrasladosController::class, 'store']);
    Route::get('traslados/{id}',    [TrasladosController::class, 'show']);
    Route::put('traslados/{id}',    [TrasladosController::class, 'update']);
    Route::delete('traslados/{id}', [TrasladosController::class, 'destroy']);

    // Períodos de Prueba (traslados)
    Route::get('periodos-prueba/cargos-sucursal',          [PeriodosPruebaTrasladoController::class, 'cargosPorSucursal']);
    Route::get('periodos-prueba',                          [PeriodosPruebaTrasladoController::class, 'index']);
    Route::post('periodos-prueba',                         [PeriodosPruebaTrasladoController::class, 'store']);
    Route::patch('periodos-prueba/{id}/decision',          [PeriodosPruebaTrasladoController::class, 'decision']);
    Route::patch('periodos-prueba/{id}/cancelar',          [PeriodosPruebaTrasladoController::class, 'cancelar']);

    // Plazas vacantes (necesario para jefatura al registrar cambio de plaza)
    Route::get('plazas/disponibles-sucursal', [\App\Http\Controllers\Api\RRHH\PlazasController::class, 'disponiblesSucursal']);

    // Cambios salariales (aumentos + nivelaciones, filtrar por ?tipo_aumento_id=X)
    Route::get('cambios-salariales',                         [CambiosSalarialesController::class, 'index']);
    Route::post('cambios-salariales',                        [CambiosSalarialesController::class, 'store']);
    Route::get('cambios-salariales/{id}',                    [CambiosSalarialesController::class, 'show']);
    Route::put('cambios-salariales/{id}',                    [CambiosSalarialesController::class, 'update']);
    Route::delete('cambios-salariales/{id}',                 [CambiosSalarialesController::class, 'destroy']);
    Route::get('cambios-salariales/{id}/presign',            [CambiosSalarialesController::class, 'presignDocumento']);
    Route::patch('cambios-salariales/{id}/documento',        [CambiosSalarialesController::class, 'confirmarDocumento']);
    Route::delete('cambios-salariales/{id}/documento',       [CambiosSalarialesController::class, 'eliminarDocumento']);

    // Ausencias Injustificadas
    Route::get('ausencias/resumen-mes',  [AusenciasController::class, 'resumenMes']);
    Route::get('ausencias',              [AusenciasController::class, 'index']);
    Route::post('ausencias',             [AusenciasController::class, 'store']);
    Route::delete('ausencias/{id}',          [AusenciasController::class, 'destroy']);
    Route::patch('ausencias/{id}/regularizar',[AusenciasController::class, 'regularizar']);

    // Reportes quincenales
    Route::get('reportes/quincena',           [ReportesRRHHController::class, 'quincena']);
    Route::get('reportes/horas-quincena',     [ReportesRRHHController::class, 'horasQuincena']);
    Route::get('reportes/asistencias',        [ReportesRRHHController::class, 'asistencia']);
    Route::get('reportes/unidades',           [ReportesRRHHController::class, 'unidades']);
    Route::get('reportes/maestro-empleados',  [ReportesRRHHController::class, 'maestroEmpleados'])
        ->middleware('role:rrhh_admin,tecnico_planillas,rrhh_analista,rrhh_analista_jr');

    // Horarios semanales
    Route::get('horarios/mi-horario',             [HorariosController::class, 'miHorario']);
    Route::get('horarios/mi-resumen',             [HorariosController::class, 'miResumen']);
    Route::get('horarios/empleado/{empleadoId}',  [HorariosController::class, 'empleadoSemana']);
    Route::get('horarios',                        [HorariosController::class, 'index']);
    Route::get('horarios/resumen-quincena',       [HorariosController::class, 'resumenQuincena']);
    Route::post('horarios/compensatorios',        [HorariosController::class, 'crearCompensatorio']);
    Route::delete('horarios/compensatorios/{id}', [HorariosController::class, 'anularCompensatorio']);
    Route::post('horarios/extras-aprobacion',     [HorariosController::class, 'aprobarExtras']);
    Route::post('horarios/bulk',                  [HorariosController::class, 'bulk']);
    Route::post('horarios/swap',                  [HorariosController::class, 'swap']);
    Route::delete('horarios/{empleadoId}/{fecha}/{parte}', [HorariosController::class, 'destroy']);
    Route::get('horarios/plantillas',             [PlantillasTurnoController::class, 'index']);
    Route::post('horarios/plantillas',            [PlantillasTurnoController::class, 'store']);
    Route::delete('horarios/plantillas/{id}',     [PlantillasTurnoController::class, 'destroy']);

    // ── Órdenes de descuento (empleado ve las suyas) ──────────────────────────
    Route::get('ordenes-descuento/mis-ordenes', [\App\Http\Controllers\Api\RRHH\OrdenesDescuentoController::class, 'misOrdenes']);

    // ── Bonificaciones (jefe solicita; empleado ve las suyas) ─────────────────
    Route::get('bonificaciones/mis-bonificaciones', [\App\Http\Controllers\Api\RRHH\BonificacionesController::class, 'misBonificaciones']);
    // Solo RRHH registra bonificaciones
    Route::post('bonificaciones',                   [\App\Http\Controllers\Api\RRHH\BonificacionesController::class, 'store'])
        ->middleware('role:portal_admin,rrhh_admin,rrhh_analista,rrhh_analista_jr,tecnico_planillas');
    Route::get('bonificaciones/tipos',              [\App\Http\Controllers\Api\RRHH\BonificacionesController::class, 'tipos']);
});

// ─── RRHH Expediente Digital ────────────────────────────────────────────────
Route::get('rrhh/expediente/stats', [\App\Http\Controllers\Api\RRHH\ExpedienteController::class, 'stats'])
    ->middleware(['auth:sanctum', 'role:rrhh_admin']);

// Empleados solo pueden leer su propio expediente (GET); el resto requiere jefatura+
Route::prefix('rrhh/expediente')->middleware(['auth:sanctum', 'role:jefatura,portal_admin,rrhh_admin,empleado,gerencia_ops,rrhh_analista,rrhh_analista_jr', 'view-as'])->group(function () {
    // Cabecera + secciones (empleado puede ver solo el suyo — validado en autorizarAcceso)
    Route::get('{empleadoId}',                           [ExpedienteController::class, 'show']);
    Route::get('{empleadoId}/acciones',                  [ExpedienteController::class, 'acciones']);

    // Datos personales (upsert)
    Route::put('{empleadoId}/datos-personales',          [ExpedienteController::class, 'upsertDatosPersonales']);

    // Contactos
    Route::post('{empleadoId}/contactos',                [ExpedienteController::class, 'storeContacto']);
    Route::put('{empleadoId}/contactos/{contactoId}',    [ExpedienteController::class, 'updateContacto']);
    Route::delete('{empleadoId}/contactos/{contactoId}', [ExpedienteController::class, 'destroyContacto']);

    // Direcciones
    Route::post('{empleadoId}/direcciones',              [ExpedienteController::class, 'storeDireccion']);
    Route::put('{empleadoId}/direcciones/{dirId}',       [ExpedienteController::class, 'updateDireccion']);
    Route::delete('{empleadoId}/direcciones/{dirId}',    [ExpedienteController::class, 'destroyDireccion']);

    // Documentos
    Route::post('{empleadoId}/documentos',               [ExpedienteController::class, 'storeDocumento']);
    Route::put('{empleadoId}/documentos/{docId}',        [ExpedienteController::class, 'updateDocumento']);
    Route::delete('{empleadoId}/documentos/{docId}',     [ExpedienteController::class, 'destroyDocumento']);

    // Estudios
    Route::post('{empleadoId}/estudios',                              [ExpedienteController::class, 'storeEstudio']);
    Route::put('{empleadoId}/estudios/{estudioId}',                   [ExpedienteController::class, 'updateEstudio']);
    Route::delete('{empleadoId}/estudios/{estudioId}',                [ExpedienteController::class, 'destroyEstudio']);
    Route::get('{empleadoId}/estudios/{estudioId}/atestado/presign',  [ExpedienteController::class, 'presignAtestadoEstudio']);
    Route::post('{empleadoId}/estudios/{estudioId}/atestado',         [ExpedienteController::class, 'subirAtestadoEstudio']);
    Route::get('{empleadoId}/estudios/{estudioId}/atestado',          [ExpedienteController::class, 'verAtestadoEstudio']);

    // Archivos
    Route::get('{empleadoId}/archivos',                               [ExpedienteController::class, 'listArchivos']);
    Route::get('{empleadoId}/archivos/presign',                       [ExpedienteController::class, 'presignArchivo']);
    Route::post('{empleadoId}/archivos',                              [ExpedienteController::class, 'uploadArchivo']);
    Route::get('{empleadoId}/archivos/{archivoId}/descargar',         [ExpedienteController::class, 'descargarArchivo']);
    Route::delete('{empleadoId}/archivos/{archivoId}',                [ExpedienteController::class, 'destroyArchivo']);

    // Fotos de documentos (frente / reverso)
    Route::get('{empleadoId}/documentos/{docId}/foto/{campo}/presign',    [ExpedienteController::class, 'presignFotoDocumento']);
    Route::patch('{empleadoId}/documentos/{docId}/foto/{campo}',          [ExpedienteController::class, 'subirFotoDocumento']);
    Route::get('{empleadoId}/documentos/{docId}/foto/{campo}',            [ExpedienteController::class, 'verFotoDocumento']);

    // Idiomas
    Route::post('{empleadoId}/idiomas',                           [ExpedienteController::class, 'storeIdioma']);
    Route::put('{empleadoId}/idiomas/{idiomaId}',                 [ExpedienteController::class, 'updateIdioma']);
    Route::delete('{empleadoId}/idiomas/{idiomaId}',              [ExpedienteController::class, 'destroyIdioma']);
    Route::post('{empleadoId}/idiomas/{idiomaId}/atestado',       [ExpedienteController::class, 'subirAtestadoIdioma']);
    Route::get('{empleadoId}/idiomas/{idiomaId}/atestado/presign',[ExpedienteController::class, 'presignAtestadoIdioma']);
    Route::get('{empleadoId}/idiomas/{idiomaId}/atestado',        [ExpedienteController::class, 'verAtestadoIdioma']);

    // Experiencia Laboral
    Route::post('{empleadoId}/experiencia',                       [ExpedienteController::class, 'storeExperiencia']);
    Route::put('{empleadoId}/experiencia/{expId}',                [ExpedienteController::class, 'updateExperiencia']);
    Route::delete('{empleadoId}/experiencia/{expId}',             [ExpedienteController::class, 'destroyExperiencia']);

    // Cuentas Bancarias
    Route::post('{empleadoId}/cuentas-banco',                     [ExpedienteController::class, 'storeCuentaBanco']);
    Route::put('{empleadoId}/cuentas-banco/{cuentaId}',           [ExpedienteController::class, 'updateCuentaBanco']);
    Route::delete('{empleadoId}/cuentas-banco/{cuentaId}',        [ExpedienteController::class, 'destroyCuentaBanco']);

    // Fecha de ingreso (solo rrhh_admin)
    Route::patch('{empleadoId}/fecha-ingreso',                    [ExpedienteController::class, 'updateFechaIngreso']);

    // Salario directo (solo rrhh_admin — protegido contra sync Brilo)
    Route::put('{empleadoId}/salario',                            [ExpedienteController::class, 'updateSalario']);
});

// ─── RRHH Tipo Planilla ───────────────────────────────────────────────────────
Route::middleware(['auth:sanctum', 'role:rrhh_admin'])->group(function () {
    Route::get('rrhh/tipo-planilla',                              [TipoPlanillaController::class, 'index']);
    Route::get('rrhh/tipo-planilla/empleados',                   [TipoPlanillaController::class, 'empleados']);
    Route::get('rrhh/empleados/{id}/tipo-planilla',              [TipoPlanillaController::class, 'getEmpleado']);
    Route::put('rrhh/empleados/{id}/tipo-planilla',              [TipoPlanillaController::class, 'syncEmpleado']);
    Route::get('rrhh/tipo-planilla/datos-faltantes',             [TipoPlanillaController::class, 'datosFaltantes']);
    Route::get('rrhh/empleados/{id}/condiciones-pago',           [TipoPlanillaController::class, 'condiciones']);
    Route::put('rrhh/empleados/{id}/propina',                    [TipoPlanillaController::class, 'guardarPropina']);
});

// ─── RRHH Planillas (solo rrhh_admin) ────────────────────────────────────────
Route::prefix('rrhh/planillas')->middleware(['auth:sanctum', 'role:rrhh_admin,contador', 'lectura-contador'])->group(function () {

    // IMPORTANTE: rutas estáticas ANTES de {id} para evitar conflictos de orden
    Route::get('mantenimiento/config',              [MantenimientoPlanillaController::class, 'getConfig']);
    Route::put('mantenimiento/config',              [MantenimientoPlanillaController::class, 'updateConfig']);
    Route::get('mantenimiento/renta',               [MantenimientoPlanillaController::class, 'getTablaRenta']);
    Route::put('mantenimiento/renta',               [MantenimientoPlanillaController::class, 'updateTablaRenta']);
    Route::get('mantenimiento/acreedores',          [MantenimientoPlanillaController::class, 'getAcreedores']);
    Route::post('mantenimiento/acreedores',         [MantenimientoPlanillaController::class, 'storeAcreedor']);
    Route::put('mantenimiento/acreedores/{id}',     [MantenimientoPlanillaController::class, 'updateAcreedor']);
    Route::patch('mantenimiento/acreedores/{id}/toggle', [MantenimientoPlanillaController::class, 'toggleAcreedor']);
    Route::get('mantenimiento/ordenes',             [MantenimientoPlanillaController::class, 'getOrdenes']);
    Route::post('mantenimiento/ordenes',            [MantenimientoPlanillaController::class, 'storeOrden']);
    Route::put('mantenimiento/ordenes/{id}',        [MantenimientoPlanillaController::class, 'updateOrden']);
    Route::delete('mantenimiento/ordenes/{id}',     [MantenimientoPlanillaController::class, 'deleteOrden']);

    // Tipos de contrato
    Route::get('mantenimiento/contratos/tipos',             [TipoContratoController::class, 'index']);
    Route::post('mantenimiento/contratos/tipos',            [TipoContratoController::class, 'store']);
    Route::put('mantenimiento/contratos/tipos/{id}',        [TipoContratoController::class, 'update']);
    Route::patch('mantenimiento/contratos/tipos/{id}/toggle',[TipoContratoController::class, 'toggle']);
    Route::delete('mantenimiento/contratos/tipos/{id}',     [TipoContratoController::class, 'destroy']);

    // Plantillas de contrato
    Route::get('mantenimiento/contratos/plantillas',             [PlantillaContratoController::class, 'index']);
    Route::post('mantenimiento/contratos/plantillas',            [PlantillaContratoController::class, 'store']);
    Route::get('mantenimiento/contratos/plantillas/{id}',        [PlantillaContratoController::class, 'show']);
    Route::put('mantenimiento/contratos/plantillas/{id}',        [PlantillaContratoController::class, 'update']);
    Route::patch('mantenimiento/contratos/plantillas/{id}/toggle',[PlantillaContratoController::class, 'toggle']);
    Route::delete('mantenimiento/contratos/plantillas/{id}',     [PlantillaContratoController::class, 'destroy']);

    // Generar ANTES de {id} para evitar que "generar" sea interpretado como {id}
    Route::post('generar',                          [PlanillasController::class, 'generar']);

    // CRUD planillas
    Route::get('',                                  [PlanillasController::class, 'index']);
    Route::get('{id}',                              [PlanillasController::class, 'show']);
    Route::put('{id}/aprobar',                      [PlanillasController::class, 'aprobar']);
    Route::put('{id}/cerrar',                       [PlanillasController::class, 'cerrar']);
    Route::post('{id}/recalcular',                  [PlanillasController::class, 'recalcular']);
    Route::get('{id}/movimientos',                              [PlanillasController::class, 'movimientos']);
    Route::post('{id}/movimientos',                            [PlanillasController::class, 'crearMovimiento']);
    Route::put('{id}/movimientos/{movId}',                     [PlanillasController::class, 'updateMovimiento']);
    Route::put('{id}/movimientos/{movId}/anular',              [PlanillasController::class, 'anularMovimiento']);
    Route::put('{id}/movimientos/{movId}/reactivar',           [PlanillasController::class, 'reactivarMovimiento']);
    Route::post('{id}/empleados',                              [PlanillasController::class, 'addEmpleado']);
    Route::delete('{id}/empleados/{empleadoId}',               [PlanillasController::class, 'removeEmpleado']);
    Route::patch('{id}/empleados/{empleadoId}/restaurar',      [PlanillasController::class, 'restaurarEmpleado']);
    Route::patch('{id}/empleados/{empleadoId}/horas',          [PlanillasController::class, 'updateHorasOverride']);
    Route::post('{id}/horas-brilo',                            [PlanillasController::class, 'horasBrilo']);
    Route::get('{id}/exportar',                     [PlanillasController::class, 'exportar']);
    Route::get('{id}/bancos',                       [PlanillasController::class, 'bancos']);
    Route::get('{id}/acciones',                     [PlanillasController::class, 'acciones']);
    Route::get('{id}/boleta/{empleadoId}',          [PlanillasController::class, 'boletaPdf']);
});

// ─── RRHH Planillas SP — Servicios Profesionales (solo rrhh_admin) ───────────
// Centro de Reportes (salarios, honorarios, propinas)
//   Nómina (montos): solo administrador de RRHH y técnico de planillas.
//   Personal (altas, bajas, activos, cumpleaños, aniversarios): además analistas de RRHH.
Route::prefix('rrhh/reportes')->middleware(['auth:sanctum', 'role:rrhh_admin,tecnico_planillas,contador', 'lectura-contador'])->group(function () {
    Route::get('centro/resumen',      [\App\Http\Controllers\Api\RRHH\CentroReportesController::class, 'resumen']);
    Route::get('consolidada',         [\App\Http\Controllers\Api\RRHH\CentroReportesController::class, 'consolidada']);
    Route::get('costo-patronal',      [\App\Http\Controllers\Api\RRHH\CentroReportesController::class, 'costoPatronal']);
    Route::get('descuentos-acreedor', [\App\Http\Controllers\Api\RRHH\CentroReportesController::class, 'descuentosAcreedor']);
    Route::get('spu',                 [\App\Http\Controllers\Api\RRHH\CentroReportesController::class, 'spu']);
    Route::get('remesa-banco',        [\App\Http\Controllers\Api\RRHH\CentroReportesController::class, 'remesaBanco']);
    Route::get('remesa-banco/prn',    [\App\Http\Controllers\Api\RRHH\CentroReportesController::class, 'remesaBancoPrn']);
    Route::get('remesa-banco/brilo',  [\App\Http\Controllers\Api\RRHH\CentroReportesController::class, 'remesaBancoBrilo']);
});

// Constancias de salario con QR (emisión: nómina; verificación pública por token)
Route::prefix('rrhh/constancias')->middleware(['auth:sanctum', 'role:rrhh_admin,tecnico_planillas'])->group(function () {
    Route::get('renta',         [\App\Http\Controllers\Api\RRHH\ConstanciaRentaController::class, 'pdf']);
    Route::post('',             [\App\Http\Controllers\Api\RRHH\ConstanciaSalarioController::class, 'emitir']);
    Route::post('{token}/pdf',  [\App\Http\Controllers\Api\RRHH\ConstanciaSalarioController::class, 'pdf']);
});
// Planilla de liquidación (finiquitos por quincena): nómina; la partida también la ve el contador
Route::prefix('rrhh/planillas-liquidacion')->middleware(['auth:sanctum', 'role:rrhh_admin,tecnico_planillas'])->group(function () {
    Route::get('',         [\App\Http\Controllers\Api\RRHH\PlanillaLiquidacionController::class, 'show']);
    Route::post('aprobar', [\App\Http\Controllers\Api\RRHH\PlanillaLiquidacionController::class, 'aprobar']);
    Route::post('reabrir', [\App\Http\Controllers\Api\RRHH\PlanillaLiquidacionController::class, 'reabrir'])->middleware('role:rrhh_admin');
    Route::get('bancos',   [\App\Http\Controllers\Api\RRHH\PlanillaLiquidacionController::class, 'bancos']);
});
Route::prefix('rrhh/planillas-liquidacion')->middleware(['auth:sanctum', 'role:rrhh_admin,tecnico_planillas,contador', 'lectura-contador'])->group(function () {
    Route::get('partida',     [\App\Http\Controllers\Api\RRHH\PlanillaLiquidacionController::class, 'partida']);
    Route::get('partida/csv', [\App\Http\Controllers\Api\RRHH\PlanillaLiquidacionController::class, 'partidaCsv']);
});
Route::get('public/constancias/{token}', [\App\Http\Controllers\Api\RRHH\ConstanciaSalarioController::class, 'verificar']);
Route::get('rrhh/propinas-proporcion', [\App\Http\Controllers\Api\RRHH\PropinaProporcionController::class, 'index'])
    ->middleware(['auth:sanctum', 'role:portal_admin,rrhh_admin,tecnico_planillas,contador']);
Route::prefix('rrhh')->middleware(['auth:sanctum', 'role:rrhh_admin,tecnico_planillas,contador', 'lectura-contador'])->group(function () {
    Route::get('planillas/{id}/partida',     [\App\Http\Controllers\Api\RRHH\PartidaContableController::class, 'show']);
    Route::get('planillas/{id}/partida/csv', [\App\Http\Controllers\Api\RRHH\PartidaContableController::class, 'csv']);
    Route::get('contabilidad/config',        [\App\Http\Controllers\Api\RRHH\PartidaContableController::class, 'config']);
    Route::get('contabilidad/partida',       [\App\Http\Controllers\Api\RRHH\PartidaContableController::class, 'otra']);
    Route::get('contabilidad/partida/csv',   [\App\Http\Controllers\Api\RRHH\PartidaContableController::class, 'otraCsv']);
    Route::put('contabilidad/config',        [\App\Http\Controllers\Api\RRHH\PartidaContableController::class, 'guardar']);
});
Route::prefix('rrhh/contabilidad')->middleware(['auth:sanctum', 'role:portal_admin,rrhh_admin,tecnico_planillas,contador', 'lectura-contador'])->group(function () {
    Route::get('centros-costo',            [\App\Http\Controllers\Api\RRHH\CentrosCostoController::class, 'index']);
    Route::post('centros-costo/importar',  [\App\Http\Controllers\Api\RRHH\CentrosCostoController::class, 'importar']);
    Route::put('unidades/{id}/ceco',       [\App\Http\Controllers\Api\RRHH\CentrosCostoController::class, 'asignar']);
});
Route::prefix('rrhh/reportes')->middleware(['auth:sanctum', 'role:rrhh_admin,tecnico_planillas,rrhh_analista,rrhh_analista_jr,contador', 'lectura-contador'])->group(function () {
    Route::get('personal',            [\App\Http\Controllers\Api\RRHH\CentroReportesController::class, 'personal']);
});

Route::prefix('rrhh/planillas-sp')->middleware(['auth:sanctum', 'role:rrhh_admin,contador', 'lectura-contador'])->group(function () {
    Route::get('',                                  [\App\Http\Controllers\Api\RRHH\PlanillaSPController::class, 'index']);
    Route::post('',                                 [\App\Http\Controllers\Api\RRHH\PlanillaSPController::class, 'store']);
    Route::get('{id}',                              [\App\Http\Controllers\Api\RRHH\PlanillaSPController::class, 'show']);
    Route::delete('{id}',                           [\App\Http\Controllers\Api\RRHH\PlanillaSPController::class, 'destroy']);
    Route::put('{id}/cerrar',                       [\App\Http\Controllers\Api\RRHH\PlanillaSPController::class, 'cerrar']);
    Route::get('{id}/exportar',                     [\App\Http\Controllers\Api\RRHH\PlanillaSPController::class, 'exportar']);
    Route::post('{id}/recalcular',                  [\App\Http\Controllers\Api\RRHH\PlanillaSPController::class, 'recalcular']);
    Route::post('{id}/horas-brilo',                 [\App\Http\Controllers\Api\RRHH\PlanillaSPController::class, 'horasBrilo']);
    Route::post('{id}/cargar-nuevo-ingreso',        [\App\Http\Controllers\Api\RRHH\PlanillaSPController::class, 'cargarNuevoIngreso']);
    Route::post('{id}/cargar-honorarios',           [\App\Http\Controllers\Api\RRHH\PlanillaSPController::class, 'cargarHonorarios']);
    Route::post('{id}/lineas',                      [\App\Http\Controllers\Api\RRHH\PlanillaSPController::class, 'storeLinea']);
    Route::put('{id}/lineas/{lineaId}',             [\App\Http\Controllers\Api\RRHH\PlanillaSPController::class, 'updateLinea']);
    Route::delete('{id}/lineas/{lineaId}',          [\App\Http\Controllers\Api\RRHH\PlanillaSPController::class, 'destroyLinea']);
});

// ─── RRHH Planilla Aguinaldo (solo rrhh_admin) ───────────────────────────────
Route::prefix('rrhh/planillas-aguinaldo')->middleware(['auth:sanctum', 'role:rrhh_admin,contador', 'lectura-contador'])->group(function () {
    Route::get('',                          [\App\Http\Controllers\Api\RRHH\PlanillaAguinaldoController::class, 'index']);
    Route::post('generar',                  [\App\Http\Controllers\Api\RRHH\PlanillaAguinaldoController::class, 'generar']);
    Route::get('{id}',                      [\App\Http\Controllers\Api\RRHH\PlanillaAguinaldoController::class, 'show']);
    Route::post('{id}/recalcular',          [\App\Http\Controllers\Api\RRHH\PlanillaAguinaldoController::class, 'recalcular']);
    Route::put('{id}/cerrar',               [\App\Http\Controllers\Api\RRHH\PlanillaAguinaldoController::class, 'cerrar']);
    Route::get('{id}/exportar',             [\App\Http\Controllers\Api\RRHH\PlanillaAguinaldoController::class, 'exportar']);
    Route::put('{id}/lineas/{lineaId}',     [\App\Http\Controllers\Api\RRHH\PlanillaAguinaldoController::class, 'updateLinea']);
    Route::post('{id}/lineas',              [\App\Http\Controllers\Api\RRHH\PlanillaAguinaldoController::class, 'storeLinea']);
});

// ─── RRHH Propinas (solo rrhh_admin) ─────────────────────────────────────────
Route::prefix('rrhh/propinas')->middleware(['auth:sanctum', 'role:rrhh_admin,contador', 'lectura-contador'])->group(function () {
    // Mantenimiento
    Route::get('mantenimiento/config-sucursales',          [PropinasMantenimientoController::class, 'getConfigSucursales']);
    Route::post('mantenimiento/config-sucursales',         [PropinasMantenimientoController::class, 'storeConfigSucursal']);
    Route::put('mantenimiento/config-sucursales/{id}',     [PropinasMantenimientoController::class, 'updateConfigSucursal']);
    Route::get('mantenimiento/puntos-cargo',               [PropinasMantenimientoController::class, 'getPuntosCargo']);
    Route::post('mantenimiento/puntos-cargo',              [PropinasMantenimientoController::class, 'upsertPuntosCargo']);
    Route::get('mantenimiento/puntos-empleado',            [PropinasMantenimientoController::class, 'getPuntosEmpleado']);
    Route::post('mantenimiento/puntos-empleado',           [PropinasMantenimientoController::class, 'storePuntosEmpleado']);
    Route::put('mantenimiento/puntos-empleado/{id}',       [PropinasMantenimientoController::class, 'updatePuntosEmpleado']);
    Route::delete('mantenimiento/puntos-empleado/{id}',    [PropinasMantenimientoController::class, 'destroyPuntosEmpleado']);
    Route::get('mantenimiento/adicionales',                [PropinasMantenimientoController::class, 'getAdicionales']);
    Route::post('mantenimiento/adicionales',               [PropinasMantenimientoController::class, 'storeAdicional']);
    Route::put('mantenimiento/adicionales/{id}',           [PropinasMantenimientoController::class, 'updateAdicional']);
    Route::delete('mantenimiento/adicionales/{id}',        [PropinasMantenimientoController::class, 'destroyAdicional']);
    Route::get('mantenimiento/fijas',                      [PropinasMantenimientoController::class, 'getFijas']);
    Route::post('mantenimiento/fijas',                     [PropinasMantenimientoController::class, 'storeFija']);
    Route::put('mantenimiento/fijas/{id}',                 [PropinasMantenimientoController::class, 'updateFija']);
    Route::delete('mantenimiento/fijas/{id}',              [PropinasMantenimientoController::class, 'destroyFija']);
    Route::get('mantenimiento/flujos',                     [PropinasMantenimientoController::class, 'getFlujos']);
    Route::post('mantenimiento/flujos',                    [PropinasMantenimientoController::class, 'storeFlujo']);
    Route::delete('mantenimiento/flujos/{id}',             [PropinasMantenimientoController::class, 'destroyFlujo']);

    // Períodos operativos
    Route::get('sobrantes',                                [PropinasController::class, 'getSobrantes']);
    Route::get('',                                         [PropinasController::class, 'index']);
    Route::post('bulk',                                    [PropinasController::class, 'storeBulk']);
    Route::get('ventas',                                   [PropinasController::class, 'ventasQuincena']);
    Route::post('ventas',                                  [PropinasController::class, 'guardarVentasQuincena']);
    Route::get('adicionales',                              [PropinasController::class, 'adicionalesQuincena']);
    Route::get('adicionales/plantilla',                    [PropinasController::class, 'plantillaAdicionales']);
    Route::post('adicionales/cargar',                      [PropinasController::class, 'cargarAdicionales']);
    Route::delete('adicionales/{adicionalId}',             [PropinasController::class, 'eliminarAdicional']);
    Route::post('',                                        [PropinasController::class, 'store']);
    Route::get('{id}',                                     [PropinasController::class, 'show']);
    Route::post('{id}/calcular',                           [PropinasController::class, 'calcular']);
    Route::put('{id}/detalles/{detalleId}',                [PropinasController::class, 'updateDetalle']);
    Route::post('{id}/aprobar',                            [PropinasController::class, 'aprobar']);
    Route::post('{id}/integrar-planilla',                  [PropinasController::class, 'integrarAPlanilla']);
});

// ─── RRHH Horas Extras (todos los roles RRHH) ────────────────────────────────
Route::prefix('rrhh/horas-extras')->middleware(['auth:sanctum', 'role:jefatura,portal_admin,rrhh_admin,empleado,gerencia_ops,rrhh_analista,rrhh_analista_jr', 'view-as'])->group(function () {
    // IMPORTANTE: rutas estáticas antes de {id}
    Route::get('pendientes',        [HorasExtrasController::class, 'pendientes']);
    Route::get('config',            [HorasExtrasController::class, 'configIndex']);
    Route::get('',                  [HorasExtrasController::class, 'index']);
    Route::post('',                 [HorasExtrasController::class, 'store']);
    Route::get('{id}',              [HorasExtrasController::class, 'show']);
    Route::post('{id}/aprobar',     [HorasExtrasController::class, 'aprobar']);
    Route::post('{id}/rechazar',    [HorasExtrasController::class, 'rechazar']);
    // Config update (solo rrhh_admin, pero en el mismo prefix para compartir middleware base)
    Route::put('config/{deptId}',   [HorasExtrasController::class, 'configUpdate'])
        ->middleware('role:rrhh_admin');
});

// ─── RRHH Asuetos — gestión (solo rrhh_admin) ────────────────────────────────
Route::prefix('rrhh/asuetos')->middleware(['auth:sanctum', 'role:rrhh_admin'])->group(function () {
    Route::post('',        [AsuetosController::class, 'store']);
    Route::put('{id}',     [AsuetosController::class, 'update']);
    Route::delete('{id}',  [AsuetosController::class, 'destroy']);
});

// ─── Compras Admin — ViewAs ───────────────────────────────────────────────────
Route::prefix('compras/admin')->middleware(['auth:sanctum', 'role:admin_compras,gerencia_financiera,dir_comercial'])->group(function () {
    Route::get('view-as/{identifier}', [\App\Http\Controllers\Api\Compras\ViewAsController::class, 'lookup']);
});

// ─── RRHH Admin — Departamentos (portal_admin, rrhh_admin, rrhh_analista, rrhh_analista_jr) ────
// ── Contratación (Nuevo Colaborador): RRHH admin, analistas y técnico de planillas.
//    Los datos se registran antes del primer día; el ingreso queda "pendiente" hasta que la jefatura confirma que se presentó.
Route::prefix('rrhh/admin')->middleware(['auth:sanctum', 'role:portal_admin,rrhh_admin,rrhh_analista,rrhh_analista_jr,tecnico_planillas'])->group(function () {
    Route::get('sucursales',                                 [\App\Http\Controllers\Api\RRHH\NuevoColaboradorController::class, 'sucursales']);
    Route::get('tipos-contrato',                             [\App\Http\Controllers\Api\RRHH\NuevoColaboradorController::class, 'tiposContrato']);
    Route::get('tipos-planilla',                             [\App\Http\Controllers\Api\RRHH\NuevoColaboradorController::class, 'tiposPlanilla']);
    Route::get('departamentos-select',                       [\App\Http\Controllers\Api\RRHH\NuevoColaboradorController::class, 'departamentosSelect']);
    Route::get('cargos',                                     [\App\Http\Controllers\Api\RRHH\NuevoColaboradorController::class, 'cargos']);
    // Dirección propia: 'cargos' la reemplaza más abajo el catálogo de puestos (CargosController)
    Route::get('cargos-catalogo',                            [\App\Http\Controllers\Api\RRHH\NuevoColaboradorController::class, 'cargos']);
    Route::get('check-codigo',                               [\App\Http\Controllers\Api\RRHH\NuevoColaboradorController::class, 'checkCodigo']);
    Route::get('siguiente-codigo',                           [\App\Http\Controllers\Api\RRHH\NuevoColaboradorController::class, 'siguienteCodigo']);
    Route::get('plazas-disponibles',                         [\App\Http\Controllers\Api\RRHH\NuevoColaboradorController::class, 'plazasDisponibles']);
    Route::put('empleados/{empleadoId}/pago-cheque',          [\App\Http\Controllers\Api\RRHH\ExpedienteController::class, 'pagoCheque'])
        ->middleware('role:rrhh_admin,rrhh_analista,rrhh_analista_jr,tecnico_planillas');
    Route::get('contrataciones-mes',                         [\App\Http\Controllers\Api\RRHH\NuevoColaboradorController::class, 'contratacionesMes']);
    Route::post('nuevo-colaborador',                       [\App\Http\Controllers\Api\RRHH\NuevoColaboradorController::class, 'store'])
        ->middleware('role:rrhh_admin,rrhh_analista,rrhh_analista_jr,tecnico_planillas');
});

// Colaboradores dados de baja (para consultar su expediente e historial): RRHH y técnico de planillas
Route::get('rrhh/empleados-inactivos', [DepartamentosController::class, 'empleadosInactivos'])
    ->middleware(['auth:sanctum', 'role:portal_admin,rrhh_admin,rrhh_analista,rrhh_analista_jr,tecnico_planillas']);

Route::prefix('rrhh/admin')->middleware(['auth:sanctum', 'role:portal_admin,rrhh_admin,rrhh_analista,rrhh_analista_jr'])->group(function () {
    Route::get('view-as/{identifier}',                       [\App\Http\Controllers\Api\RRHH\ViewAsController::class, 'lookup']);
    Route::get('departamentos',                              [DepartamentosController::class, 'index']);
    Route::post('departamentos',                             [DepartamentosController::class, 'store']);
    Route::put('departamentos/{id}',                         [DepartamentosController::class, 'update']);
    Route::delete('departamentos/{id}',                      [DepartamentosController::class, 'destroy']);
    Route::get('departamentos/{id}/empleados',               [DepartamentosController::class, 'empleados']);
    Route::post('departamentos/{id}/empleados/{empId}',      [DepartamentosController::class, 'asignarEmpleado']);
    Route::delete('departamentos/{id}/empleados/{empId}',    [DepartamentosController::class, 'quitarEmpleado']);
    Route::patch('departamentos/{id}/jefe/{empId}',          [DepartamentosController::class, 'asignarJefe']);
    Route::delete('departamentos/{id}/jefe',                 [DepartamentosController::class, 'quitarJefe']);
    Route::get('empleados',                                  [DepartamentosController::class, 'todosEmpleados']);
    Route::get('empleados/inactivos',                        [DepartamentosController::class, 'empleadosInactivos']);
    // ── Beneficiarios (personas con código BRILO que no son empleados) ──
    Route::get('beneficiarios',                 [\App\Http\Controllers\Api\RRHH\BeneficiariosController::class, 'index']);
    Route::get('beneficiarios/movimientos',     [\App\Http\Controllers\Api\RRHH\BeneficiariosController::class, 'movimientos']);
    Route::post('beneficiarios',                [\App\Http\Controllers\Api\RRHH\BeneficiariosController::class, 'store'])->middleware('role:rrhh_admin,rrhh_analista');
    Route::post('beneficiarios/reclasificar',   [\App\Http\Controllers\Api\RRHH\BeneficiariosController::class, 'reclasificar'])->middleware('role:rrhh_admin,rrhh_analista');
    Route::put('beneficiarios/{id}',            [\App\Http\Controllers\Api\RRHH\BeneficiariosController::class, 'update'])->middleware('role:rrhh_admin,rrhh_analista');
    Route::post('beneficiarios/{id}/baja',      [\App\Http\Controllers\Api\RRHH\BeneficiariosController::class, 'baja'])->middleware('role:rrhh_admin,rrhh_analista');
    Route::post('beneficiarios/{id}/reactivar', [\App\Http\Controllers\Api\RRHH\BeneficiariosController::class, 'reactivar'])->middleware('role:rrhh_admin,rrhh_analista');

    // ── Error logs (visible solo para GEN_INF en el frontend) ────────────
    Route::get('error-logs',                                 [\App\Http\Controllers\Api\RRHH\ErrorLogsController::class, 'index']);
    Route::get('error-logs/stats',                           [\App\Http\Controllers\Api\RRHH\ErrorLogsController::class, 'stats']);
    Route::patch('error-logs/resolver-todos',                [\App\Http\Controllers\Api\RRHH\ErrorLogsController::class, 'resolverTodos']);
    Route::patch('error-logs/{id}/resolver',                 [\App\Http\Controllers\Api\RRHH\ErrorLogsController::class, 'resolver']);
    Route::delete('error-logs/{id}',                         [\App\Http\Controllers\Api\RRHH\ErrorLogsController::class, 'destroy']);
    Route::delete('error-logs',                              [\App\Http\Controllers\Api\RRHH\ErrorLogsController::class, 'clear']);

    // ── Ingreso QR (generación de tokens y pre-registros, solo rrhh_admin) ──
    Route::post('ingreso-qr/generar',   [IngresoQRController::class, 'generar']);
    Route::get('ingreso-qr/tokens',     [IngresoQRController::class, 'listar']);
    Route::get('ingreso-qr/registros',  [IngresoQRController::class, 'registros']);

    // ── Catálogo de puestos (cargos) ─────────────────────────────────────────
    Route::get('cargos',                [\App\Http\Controllers\Api\RRHH\CargosController::class, 'index']);
    Route::post('cargos',               [\App\Http\Controllers\Api\RRHH\CargosController::class, 'store']);
    Route::put('cargos/{id}',           [\App\Http\Controllers\Api\RRHH\CargosController::class, 'update']);
    Route::patch('cargos/{id}/toggle',  [\App\Http\Controllers\Api\RRHH\CargosController::class, 'toggleActivo']);
    Route::get('cargos/{id}/headcount', [\App\Http\Controllers\Api\RRHH\CargosController::class, 'headcount']);
    Route::put('cargos/{id}/headcount', [\App\Http\Controllers\Api\RRHH\CargosController::class, 'updateHeadcount']);

    // ── Catálogo de plazas ────────────────────────────────────────────────────
    Route::get('plazas/stats',                    [\App\Http\Controllers\Api\RRHH\PlazasController::class, 'stats']);
    Route::get('plazas/auditoria',                [\App\Http\Controllers\Api\RRHH\PlazasController::class, 'auditoria']);
    Route::get('plazas/exceso',                   [\App\Http\Controllers\Api\RRHH\PlazasController::class, 'exceso']);
    Route::get('plazas/vacantes-para-asignar',    [\App\Http\Controllers\Api\RRHH\PlazasController::class, 'vacantesParaAsignar']);
    Route::get('plazas/disponibles-sucursal',     [\App\Http\Controllers\Api\RRHH\PlazasController::class, 'disponiblesSucursal']);
    Route::get('plazas',                [\App\Http\Controllers\Api\RRHH\PlazasController::class, 'index']);
    Route::post('plazas',               [\App\Http\Controllers\Api\RRHH\PlazasController::class, 'store']);
    Route::put('plazas/{id}',           [\App\Http\Controllers\Api\RRHH\PlazasController::class, 'update']);
    Route::patch('plazas/{id}/toggle',  [\App\Http\Controllers\Api\RRHH\PlazasController::class, 'toggleActivo']);
    Route::get('plazas/{id}/empleados-sin-plaza', [\App\Http\Controllers\Api\RRHH\PlazasController::class, 'empleadosSinPlaza']);
    Route::patch('plazas/{id}/liberar', [\App\Http\Controllers\Api\RRHH\PlazasController::class, 'liberarEmpleado']);
    Route::post('plazas/{id}/asignar',  [\App\Http\Controllers\Api\RRHH\PlazasController::class, 'asignarEmpleado']);
    Route::get('plazas/{id}/historial', [\App\Http\Controllers\Api\RRHH\PlazasController::class, 'historial']);
    Route::delete('plazas/{id}',        [\App\Http\Controllers\Api\RRHH\PlazasController::class, 'destroy']);

    // ── Tipos de acreedor ─────────────────────────────────────────────────────
    Route::get('tipos-acreedor',               [\App\Http\Controllers\Api\RRHH\AcreedoresController::class, 'tiposIndex']);
    Route::post('tipos-acreedor',              [\App\Http\Controllers\Api\RRHH\AcreedoresController::class, 'tiposStore']);
    Route::put('tipos-acreedor/{id}',          [\App\Http\Controllers\Api\RRHH\AcreedoresController::class, 'tiposUpdate']);
    Route::patch('tipos-acreedor/{id}/toggle', [\App\Http\Controllers\Api\RRHH\AcreedoresController::class, 'tiposToggle']);

    // ── Catálogo de acreedores ────────────────────────────────────────────────
    Route::get('acreedores',               [\App\Http\Controllers\Api\RRHH\AcreedoresController::class, 'index']);
    Route::post('acreedores',              [\App\Http\Controllers\Api\RRHH\AcreedoresController::class, 'store']);
    Route::put('acreedores/{id}',          [\App\Http\Controllers\Api\RRHH\AcreedoresController::class, 'update']);
    Route::patch('acreedores/{id}/toggle', [\App\Http\Controllers\Api\RRHH\AcreedoresController::class, 'toggleActivo']);

    // ── Órdenes de descuento (gestión admin) ──────────────────────────────────
    Route::get('ordenes-descuento/estados',         [\App\Http\Controllers\Api\RRHH\OrdenesDescuentoController::class, 'estados']);
    Route::get('ordenes-descuento',                 [\App\Http\Controllers\Api\RRHH\OrdenesDescuentoController::class, 'index']);
    Route::post('ordenes-descuento',                [\App\Http\Controllers\Api\RRHH\OrdenesDescuentoController::class, 'store']);
    Route::put('ordenes-descuento/{id}',            [\App\Http\Controllers\Api\RRHH\OrdenesDescuentoController::class, 'update']);
    Route::patch('ordenes-descuento/{id}/estado',            [\App\Http\Controllers\Api\RRHH\OrdenesDescuentoController::class, 'cambiarEstado']);
    Route::post('ordenes-descuento/{id}/documento',          [\App\Http\Controllers\Api\RRHH\OrdenesDescuentoController::class, 'subirDocumento']);
    Route::get('ordenes-descuento/{id}/documento',           [\App\Http\Controllers\Api\RRHH\OrdenesDescuentoController::class, 'descargarDocumento']);
    Route::post('ordenes-descuento/{id}/finiquitar',         [\App\Http\Controllers\Api\RRHH\OrdenesDescuentoController::class, 'finiquitar']);
    Route::get('ordenes-descuento/{id}/documento-finiquito', [\App\Http\Controllers\Api\RRHH\OrdenesDescuentoController::class, 'descargarFiniquito']);

    // ── Tipos de bonificación ─────────────────────────────────────────────────
    Route::get('tipos-bonificacion',               [\App\Http\Controllers\Api\RRHH\BonificacionesController::class, 'tipos']);
    Route::post('tipos-bonificacion',              [\App\Http\Controllers\Api\RRHH\BonificacionesController::class, 'tiposStore']);
    Route::put('tipos-bonificacion/{id}',          [\App\Http\Controllers\Api\RRHH\BonificacionesController::class, 'tiposUpdate']);
    Route::patch('tipos-bonificacion/{id}/toggle', [\App\Http\Controllers\Api\RRHH\BonificacionesController::class, 'tiposToggle']);

    // ── Bonificaciones (gestión admin: aprobar / rechazar / aplicar) ──────────
    Route::get('bonificaciones/estados',          [\App\Http\Controllers\Api\RRHH\BonificacionesController::class, 'estados']);
    Route::get('bonificaciones',                  [\App\Http\Controllers\Api\RRHH\BonificacionesController::class, 'index']);
    Route::patch('bonificaciones/{id}/aprobar',   [\App\Http\Controllers\Api\RRHH\BonificacionesController::class, 'aprobar']);
    Route::patch('bonificaciones/{id}/rechazar',  [\App\Http\Controllers\Api\RRHH\BonificacionesController::class, 'rechazar']);
    Route::patch('bonificaciones/{id}/aplicar',   [\App\Http\Controllers\Api\RRHH\BonificacionesController::class, 'aplicar']);

    // KPIs
    Route::get('kpi-plantillas/cargos-disponibles', [\App\Http\Controllers\Api\RRHH\KpiPlantillasController::class, 'cargosDisponibles']);
    Route::get('kpi-plantillas/por-puesto',          [\App\Http\Controllers\Api\RRHH\KpiPlantillasController::class, 'porPuesto']);
    Route::get('kpi-plantillas',                    [\App\Http\Controllers\Api\RRHH\KpiPlantillasController::class, 'index']);
    Route::post('kpi-plantillas',                   [\App\Http\Controllers\Api\RRHH\KpiPlantillasController::class, 'store']);
    Route::get('kpi-plantillas/{id}',               [\App\Http\Controllers\Api\RRHH\KpiPlantillasController::class, 'show']);
    Route::put('kpi-plantillas/{id}',               [\App\Http\Controllers\Api\RRHH\KpiPlantillasController::class, 'update']);
    Route::patch('kpi-plantillas/{id}/toggle',      [\App\Http\Controllers\Api\RRHH\KpiPlantillasController::class, 'toggleActivo']);
    Route::get('kpi-plantillas/{id}/empleados',     [\App\Http\Controllers\Api\RRHH\KpiPlantillasController::class, 'empleadosAfectados']);
    Route::delete('kpi-plantillas/{id}',            [\App\Http\Controllers\Api\RRHH\KpiPlantillasController::class, 'destroy']);
    Route::get('kpi-resultados/resumen',            [\App\Http\Controllers\Api\RRHH\KpiResultadosController::class, 'resumen']);
    Route::get('kpi-resultados/pendientes',         [\App\Http\Controllers\Api\RRHH\KpiTableroController::class, 'pendientes']);
    Route::get('kpi-resultados',                    [\App\Http\Controllers\Api\RRHH\KpiResultadosController::class, 'index']);
    Route::post('kpi-resultados/preview',           [\App\Http\Controllers\Api\RRHH\KpiResultadosController::class, 'preview']);
    Route::post('kpi-resultados/aplicar',           [\App\Http\Controllers\Api\RRHH\KpiResultadosController::class, 'aplicar']);
    Route::get('kpi-tablero',                       [\App\Http\Controllers\Api\RRHH\KpiTableroController::class, 'index']);
    // Bonos ponderados por puesto
    Route::get('kpi-bono-puesto',                   [\App\Http\Controllers\Api\RRHH\KpiBonoPuestoController::class, 'index']);
    Route::post('kpi-bono-puesto',                  [\App\Http\Controllers\Api\RRHH\KpiBonoPuestoController::class, 'store']);
    Route::delete('kpi-bono-puesto/{id}',           [\App\Http\Controllers\Api\RRHH\KpiBonoPuestoController::class, 'destroy']);
});

// ─── CADEJO VENTAS ───────────────────────────────────────────────────────────
Route::prefix('cadejo-ventas')->group(function () {
    // Auth mock (sin Sanctum — prototipo)
    Route::post('auth/login', [\App\Http\Controllers\Api\Ventas\AuthController::class, 'login']);

    // Dashboard
    Route::get('dashboard', [\App\Http\Controllers\Api\Ventas\DashboardController::class, 'index']);

    // Clientes
    Route::get('clientes',        [\App\Http\Controllers\Api\Ventas\ClientesController::class, 'index']);
    Route::post('clientes',       [\App\Http\Controllers\Api\Ventas\ClientesController::class, 'store']);
    Route::get('clientes/{id}',   [\App\Http\Controllers\Api\Ventas\ClientesController::class, 'show']);
    Route::patch('clientes/{id}', [\App\Http\Controllers\Api\Ventas\ClientesController::class, 'update']);

    // Productos
    Route::get('productos', [\App\Http\Controllers\Api\Ventas\ProductosController::class, 'index']);

    // Órdenes
    Route::get('ordenes',                     [\App\Http\Controllers\Api\Ventas\OrdenesController::class, 'index']);
    Route::post('ordenes',                    [\App\Http\Controllers\Api\Ventas\OrdenesController::class, 'store']);
    Route::get('ordenes/{id}',                [\App\Http\Controllers\Api\Ventas\OrdenesController::class, 'show']);
    Route::patch('ordenes/{id}',              [\App\Http\Controllers\Api\Ventas\OrdenesController::class, 'update']);
    Route::patch('ordenes/{id}/despachar',    [\App\Http\Controllers\Api\Ventas\OrdenesController::class, 'marcarDespachada']);
    Route::patch('ordenes/{id}/facturar',     [\App\Http\Controllers\Api\Ventas\OrdenesController::class, 'marcarFacturado']);

    // Pagos de órdenes
    Route::get('ordenes/{id}/pagos',                        [\App\Http\Controllers\Api\Ventas\PagosController::class, 'index']);
    Route::post('ordenes/{id}/pagos',                       [\App\Http\Controllers\Api\Ventas\PagosController::class, 'store']);
    Route::get('ordenes/{id}/pagos/{pid}/comprobante',      [\App\Http\Controllers\Api\Ventas\PagosController::class, 'downloadComprobante']);
    Route::delete('ordenes/{id}/pagos/{pid}',               [\App\Http\Controllers\Api\Ventas\PagosController::class, 'destroy']);

    // Aprobaciones
    Route::get('aprobaciones',               [\App\Http\Controllers\Api\Ventas\AprobacionesController::class, 'index']);
    Route::patch('aprobaciones/{id}/resolver', [\App\Http\Controllers\Api\Ventas\AprobacionesController::class, 'resolver']);

    // Exportación
    Route::get('ordenes/{id}/export/excel',  [\App\Http\Controllers\Api\Ventas\ExportController::class, 'ordenExcel']);
    Route::get('export/brilo-facturas',      [\App\Http\Controllers\Api\Ventas\ExportController::class, 'briloFacturas']);
    Route::get('export/brilo-clientes',      [\App\Http\Controllers\Api\Ventas\ExportController::class, 'briloClientes']);
    Route::get('export/contabilidad-csv',    [\App\Http\Controllers\Api\Ventas\ExportController::class, 'contabilidadCsv']);

    // Devoluciones / Cambios
    Route::get('devoluciones',               [\App\Http\Controllers\Api\Ventas\DevolucionesController::class, 'index']);
    Route::post('devoluciones',              [\App\Http\Controllers\Api\Ventas\DevolucionesController::class, 'store']);
    Route::get('devoluciones/{id}',          [\App\Http\Controllers\Api\Ventas\DevolucionesController::class, 'show']);
    Route::patch('devoluciones/{id}/estado', [\App\Http\Controllers\Api\Ventas\DevolucionesController::class, 'update']);

    // Documentos de clientes
    Route::get('clientes/{id}/documentos',          [\App\Http\Controllers\Api\Ventas\ClienteDocumentosController::class, 'index']);
    Route::post('clientes/{id}/documentos',         [\App\Http\Controllers\Api\Ventas\ClienteDocumentosController::class, 'store']);
    Route::get('clientes/{id}/documentos/{did}',    [\App\Http\Controllers\Api\Ventas\ClienteDocumentosController::class, 'download']);
    Route::delete('clientes/{id}/documentos/{did}', [\App\Http\Controllers\Api\Ventas\ClienteDocumentosController::class, 'destroy']);

    // Catálogos de precios
    Route::get('catalogos-precio',                          [\App\Http\Controllers\Api\Ventas\CatalogosPrecioController::class, 'index']);
    Route::post('catalogos-precio',                         [\App\Http\Controllers\Api\Ventas\CatalogosPrecioController::class, 'store']);
    Route::patch('catalogos-precio/{id}',                   [\App\Http\Controllers\Api\Ventas\CatalogosPrecioController::class, 'update']);
    Route::patch('catalogos-precio/{id}/toggle',            [\App\Http\Controllers\Api\Ventas\CatalogosPrecioController::class, 'toggle']);
    Route::delete('catalogos-precio/{id}',                  [\App\Http\Controllers\Api\Ventas\CatalogosPrecioController::class, 'destroy']);
    Route::get('catalogos-precio/{id}/lineas',              [\App\Http\Controllers\Api\Ventas\CatalogosPrecioController::class, 'lineas']);
    Route::post('catalogos-precio/{id}/lineas',             [\App\Http\Controllers\Api\Ventas\CatalogosPrecioController::class, 'storeLinea']);
    Route::patch('catalogos-precio/{id}/lineas/{lineaId}',  [\App\Http\Controllers\Api\Ventas\CatalogosPrecioController::class, 'updateLinea']);
    Route::delete('catalogos-precio/{id}/lineas/{lineaId}', [\App\Http\Controllers\Api\Ventas\CatalogosPrecioController::class, 'destroyLinea']);
    Route::get('catalogos-precio/{id}/para-orden',          [\App\Http\Controllers\Api\Ventas\CatalogosPrecioController::class, 'paraOrden']);
    Route::post('catalogos-precio/{id}/ajuste-masivo',      [\App\Http\Controllers\Api\Ventas\CatalogosPrecioController::class, 'ajusteMasivo']);
    Route::patch('catalogos-precio/{id}/lineas/batch',      [\App\Http\Controllers\Api\Ventas\CatalogosPrecioController::class, 'batchUpdate']);

    // Promociones de venta
    Route::get('promociones-venta',               [\App\Http\Controllers\Api\Ventas\PromocionesVentaController::class, 'index']);
    Route::get('promociones-venta/activas',        [\App\Http\Controllers\Api\Ventas\PromocionesVentaController::class, 'activas']);
    Route::post('promociones-venta',               [\App\Http\Controllers\Api\Ventas\PromocionesVentaController::class, 'store']);
    Route::patch('promociones-venta/{id}',         [\App\Http\Controllers\Api\Ventas\PromocionesVentaController::class, 'update']);
    Route::patch('promociones-venta/{id}/toggle',  [\App\Http\Controllers\Api\Ventas\PromocionesVentaController::class, 'toggle']);
    Route::delete('promociones-venta/{id}',        [\App\Http\Controllers\Api\Ventas\PromocionesVentaController::class, 'destroy']);
});

// ─── TEMPORAL: test email justificaciones ────────────────────────────────────
Route::get('_test/email-justificaciones', function () {
    \Illuminate\Support\Facades\Mail::to('javiermejia@cervezacadejo.com')
        ->send(new \App\Mail\JustificacionesInventarioMail(
            destinatarioNombre:  'Kristian Gutierres',
            sucursalNombre:      'Paseo Venecia',
            fechaConteo:         '2026-08-31',
            gerenteNombre:       'Javier Mejía',
            item: [
                'codigo'     => 'MR0301005',
                'nombre'     => 'Mayonesa',
                'unidad'     => 'oz',
                'diferencia' => -12.00,
                'dif_pct'    => 3.8,
                'costo_diff' => -1.08,
                'just_label' => 'Error en receta',
                'obs'        => 'Receta Burger Clásica registra 1oz pero en conteo descarga menos de lo que se le coloca',
            ],
            tipoResponsabilidad: 'error_receta',
        ));
    return response()->json(['ok' => true]);
});

// ─── Informática: consulta de correos enviados (solo lectura, solo GEN_INF) ───
Route::prefix('it')->middleware('auth:sanctum')->group(function () {
    Route::get('correos',           [\App\Http\Controllers\Api\IT\EmailLogsController::class, 'index']);
    Route::get('correos/catalogos', [\App\Http\Controllers\Api\IT\EmailLogsController::class, 'catalogos']);
});
