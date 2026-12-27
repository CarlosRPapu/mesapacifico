<?php

use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\Admin\BillingAdminController;
use App\Http\Controllers\Admin\BusinessAdminController;
use App\Http\Controllers\Admin\PlanAdminController;
use App\Http\Controllers\Admin\PlanRequestAdminController;
use App\Http\Controllers\Admin\TenantAdminController;
use App\Http\Controllers\Admin\TrialAdminController;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\Public\DeliveryLocationController;
use App\Http\Controllers\Public\LandingController;
use App\Http\Controllers\Public\LegalController;
use App\Http\Controllers\Public\MenuController;
use App\Http\Controllers\Public\OrderFlowController;
use App\Http\Controllers\Public\PlanOnboardingController;
use App\Http\Controllers\Public\QrController;
use App\Http\Controllers\Public\SmartLinkController;
use App\Http\Controllers\Public\TableOrderController;
use App\Http\Controllers\Restaurant\ClosingController;
use App\Http\Controllers\Restaurant\ComandaController;
use App\Http\Controllers\Restaurant\ComboController;
use App\Http\Controllers\Restaurant\DashboardController;
use App\Http\Controllers\Restaurant\KdsController;
use App\Http\Controllers\Restaurant\MoreController;
use App\Http\Controllers\Restaurant\MenuImportController;
use App\Http\Controllers\Restaurant\MenuPhotoController;
use App\Http\Controllers\Restaurant\OrderController;
use App\Http\Controllers\Restaurant\PaymentValidatorController;
use App\Http\Controllers\Restaurant\PlanController as RestaurantPlanController;
use App\Http\Controllers\Restaurant\ProductController;
use App\Http\Controllers\Restaurant\PromotionController;
use App\Http\Controllers\Restaurant\PushController;
use App\Http\Controllers\Restaurant\SalesController;
use App\Http\Controllers\Restaurant\SetupController;
use App\Http\Controllers\Restaurant\ZoneController;
use App\Http\Controllers\Webhook\WhatsAppWebhookController;
use App\Http\Controllers\Webhooks\EvolutionWebhookController;
use App\Http\Middleware\VerifyWhatsAppWebhook;
use App\Models\Order;
use App\Models\Restaurant;
use App\Services\OrderInventoryService;
use App\Services\OrderStatusTransitionService;
use App\Services\PublicMenuCache;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/', LandingController::class)->name('landing');

// Selección de planes y prueba gratis (sin obligar a iniciar sesión).
Route::get('/solicitar', [PlanOnboardingController::class, 'show'])->name('planes.solicitar');
Route::post('/solicitar', [PlanOnboardingController::class, 'store'])->middleware('throttle:20,1')->name('planes.solicitar.store');
Route::get('/prueba-gratis', function () {
    return redirect()->route('planes.solicitar', ['plan' => 'piloto', 'trial' => 1]);
})->name('planes.prueba');

Route::get('/login', function () {
    if (! auth()->check()) {
        return redirect()->route('login');
    }
    if (auth()->user()->role === 'superadmin') {
        return redirect()->route('admin.dashboard');
    }

    return session('pin_verified') ? redirect()->route('restaurant.dashboard') : redirect()->route('pin.show');
});

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1')->name('login.store');

    Route::get('/forgot-password', [PasswordResetController::class, 'showForgot'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'sendResetLink'])->middleware('throttle:5,1')->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'showReset'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:10,1')->name('password.store');
});
Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth')->name('logout');
Route::post('/lock', [AuthController::class, 'lock'])->middleware('auth')->name('lock');

// Experiencia pública: no requiere cuenta ni instalación.
Route::get('/l/{code}', [SmartLinkController::class, 'open'])->name('smart.open');
Route::get('/qr/{code}.svg', QrController::class)->name('smart.qr');

// Páginas legales públicas (Términos y Privacidad, Ley 1581 de 2012).
Route::get('/terminos', [LegalController::class, 'terms'])->name('legal.terms');
Route::get('/privacidad', [LegalController::class, 'privacy'])->name('legal.privacy');

Route::get('/menu/{slug}', [MenuController::class, 'show'])->name('public.menu');
Route::get('/menu/{slug}/catalogo', [MenuController::class, 'catalog'])->middleware('throttle:60,1')->name('public.menu.catalog');
Route::post('/menu/{slug}/pedido', [MenuController::class, 'storeOrder'])->middleware('throttle:20,1')->name('public.order.store');
Route::get('/pedido/{token}', function (string $token) {
    $restaurantId = request('restaurant_id') ?? request('restaurant');
    $restaurantId = $restaurantId !== null ? (int) $restaurantId : null;

    $order = Order::query()
        ->with(['restaurant.business', 'table', 'zone', 'items', 'histories'])
        ->where(function ($query) use ($token) {
            $query->where('tracking_token', $token)
                ->orWhere('order_number', $token)
                ->orWhere('order_number', strtoupper($token));
        })
        ->when($restaurantId !== null, fn ($query) => $query->where('restaurant_id', $restaurantId))
        ->firstOrFail();

    return view('public.order_track', ['order' => $order]);
})->middleware('throttle:30,1')->name('public.order.track');
Route::get('/pedido/{token}/status', [MenuController::class, 'status'])->middleware('throttle:30,1')->name('public.order.status');

// Mini mapa para confirmar la ubicación exacta de un domicilio (enlace firmado).
Route::get('/ubicacion/{restaurant}', [DeliveryLocationController::class, 'show'])
    ->middleware(['signed', 'throttle:30,1'])
    ->name('public.order.location.show');
Route::post('/ubicacion/{restaurant}', [DeliveryLocationController::class, 'store'])
    ->middleware(['signed', 'throttle:30,1'])
    ->name('public.order.location.store');

// Enlace corto para el mini mapa (oculta la URL firmada larga en el chat).
Route::get('/u/{code}', [DeliveryLocationController::class, 'shortShow'])
    ->middleware(['throttle:30,1'])
    ->name('public.order.location.short.show');
Route::post('/u/{code}', [DeliveryLocationController::class, 'shortStore'])
    ->middleware(['throttle:30,1'])
    ->name('public.order.location.short.store');

Route::post('/webhooks/whatsapp/{provider}/instance/{instance}', [WhatsAppWebhookController::class, 'byInstance'])
    ->withoutMiddleware(VerifyCsrfToken::class)
    ->middleware([VerifyWhatsAppWebhook::class, 'throttle:120,1'])
    ->name('webhooks.whatsapp.instance');

Route::post('/webhooks/whatsapp/{provider}/{restaurant}', WhatsAppWebhookController::class)
    ->withoutMiddleware(VerifyCsrfToken::class)
    ->middleware([VerifyWhatsAppWebhook::class, 'throttle:120,1'])
    ->name('webhooks.whatsapp');

Route::post('/webhooks/evolution/{instance}', EvolutionWebhookController::class)
    ->withoutMiddleware(VerifyCsrfToken::class)
    ->middleware([VerifyWhatsAppWebhook::class, 'throttle:120,1'])
    ->name('webhooks.evolution');

Route::post('/pedidos/dine_in/{token}', [OrderFlowController::class, 'dineIn'])->middleware('throttle:20,1')->name('order.flow.dine_in');
Route::post('/pedidos/dine_in/{token}/rondas', [TableOrderController::class, 'storeByTableToken'])->middleware('throttle:30,1')->name('order.flow.dine_in.rounds');
Route::get('/pedidos/dine_in/{token}/resumen', [TableOrderController::class, 'summaryByTableToken'])->middleware('throttle:60,1')->name('order.flow.dine_in.summary');
Route::post('/pedidos/delivery', [OrderFlowController::class, 'delivery'])->middleware('throttle:20,1')->name('order.flow.delivery');

Route::get('/mesa/{sessionToken}', [TableOrderController::class, 'showBySessionToken'])->middleware('throttle:60,1')->name('public.table_session.show');
Route::post('/mesa/{sessionToken}/rondas', [TableOrderController::class, 'storeBySessionToken'])->middleware('throttle:30,1')->name('public.table_session.rounds');

Route::get('/pedidos/dine_in/{token}', [TableOrderController::class, 'showByTableToken'])->name('order.flow.dine_in.show');

Route::get('/pedidos/delivery/{restaurant}', function (string $restaurant) {
    $restaurant = Restaurant::findOrFail($restaurant);

    $products = PublicMenuCache::products($restaurant);
    $zones = PublicMenuCache::zones($restaurant);
    $combos = PublicMenuCache::combos($restaurant);

    return view('public.delivery', [
        'restaurant' => $restaurant,
        'products' => $products,
        'zones' => $zones,
        'combos' => $combos,
        'serviceActive' => $restaurant->isServiceActive(),
    ]);
})->name('order.flow.delivery.show');

Route::middleware('auth')->group(function () {
    Route::get('/cuenta', [AccountController::class, 'edit'])->name('account.edit');
    Route::put('/cuenta/correo', [AccountController::class, 'updateEmail'])->name('account.email.update');
    Route::put('/cuenta/contrasena', [AccountController::class, 'updatePassword'])->name('account.password.update');

    Route::post('/impersonar/salir', [TenantAdminController::class, 'leaveImpersonation'])->name('admin.impersonate.leave');

    Route::get('/pin', [AuthController::class, 'showPin'])->name('pin.show');
    Route::post('/pin', [AuthController::class, 'verifyPin'])->middleware('throttle:10,1')->name('pin.verify');

    // Página controlada para planes vencidos o suspendidos (no usa el
    // middleware 'service' para evitar un bucle de redirección).
    Route::get('/plan-expirado', function (Request $request) {
        $restaurant = $request->user()->business?->restaurant;

        return view('restaurant.expired', ['restaurant' => $restaurant]);
    })->name('restaurant.expired');

    Route::prefix('app')->middleware(['pin', 'role:owner,cashier,waiter,kitchen,delivery', 'service'])->group(function () {
        Route::get('/', DashboardController::class)->name('restaurant.dashboard');
        Route::get('/pedidos', fn () => redirect()->route('restaurant.operations.orders'))->name('restaurant.orders');
        Route::get('/pedidos/poll', [OrderController::class, 'poll'])->name('restaurant.orders.poll');
        Route::patch('/pedidos/{order}', [OrderController::class, 'update'])->name('restaurant.orders.update');
        Route::get('/push/public-key', [PushController::class, 'publicKey'])->name('push.key');
        Route::get('/push/status', [PushController::class, 'status'])->name('push.status');
        Route::post('/push/subscription', [PushController::class, 'store'])->name('push.store');
        Route::delete('/push/subscription', [PushController::class, 'destroy'])->name('push.destroy');
        Route::post('/push/test', [PushController::class, 'test'])->middleware('throttle:6,1')->name('push.test');
    });

    // Menú de solo lectura para el mesero; el dueño y el cajero operan la
    // carta. Crear/editar platos y precios queda reservado al dueño.
    Route::prefix('app')->middleware(['pin', 'role:owner,cashier,waiter', 'service'])->group(function () {
        Route::get('/menu', [ProductController::class, 'index'])->name('restaurant.products');
        Route::post('/comanda', [ComandaController::class, 'store'])->name('restaurant.comanda.store');
    });

    Route::prefix('app')->middleware(['pin', 'role:owner,cashier', 'service'])->group(function () {
        Route::patch('/pedidos-pausa', [SetupController::class, 'ordersPause'])->name('restaurant.orders_pause');
        Route::get('/cierre', [ClosingController::class, 'index'])->name('restaurant.closing');

        // "Agotado hoy": disponibilidad y stock. El cajero puede marcarlos,
        // pero no crear/editar platos ni precios.
        Route::patch('/menu/{product}/disponibilidad', [ProductController::class, 'availability'])->name('restaurant.products.availability');
        Route::patch('/menu/{product}/stock', [ProductController::class, 'stock'])->name('restaurant.products.stock');
        Route::patch('/menu/restaurar-disponibilidad', [ProductController::class, 'restoreAvailability'])->name('restaurant.products.restore');
        Route::patch('/menu/reactivar-agotados', [ProductController::class, 'reactivateSoldOut'])->name('restaurant.products.reactivate');
    });

    // Cambio/solicitud de plan accesible incluso si el servicio está vencido.
    Route::prefix('app')->middleware(['pin', 'role:owner'])->group(function () {
        Route::get('/plan', [RestaurantPlanController::class, 'index'])->name('restaurant.plan');
    });

    Route::prefix('app')->middleware(['pin', 'role:owner', 'service'])->group(function () {
        Route::post('/menu', [ProductController::class, 'store'])->name('restaurant.products.store');
        Route::put('/menu/{product}', [ProductController::class, 'update'])->name('restaurant.products.update');

        // Importador de carta desde texto (solo dueño). La vista previa puede
        // consultar la IA de texto, por eso lleva throttling.
        Route::get('/menu/importar', [MenuImportController::class, 'create'])->name('restaurant.products.import');
        Route::post('/menu/importar/preview', [MenuImportController::class, 'preview'])
            ->middleware('throttle:10,1')
            ->name('restaurant.products.import.preview');
        Route::post('/menu/importar', [MenuImportController::class, 'store'])->name('restaurant.products.import.store');

        // "Foto rápida": galería de presets y asignación de foto a un plato.
        Route::get('/menu/fotos', [MenuPhotoController::class, 'presets'])->name('restaurant.products.photos');
        Route::patch('/menu/{product}/foto', [MenuPhotoController::class, 'update'])->name('restaurant.products.photo');

        Route::get('/promociones', [PromotionController::class, 'index'])->name('restaurant.promotions');
        Route::post('/promociones', [PromotionController::class, 'store'])->name('restaurant.promotions.store');
        Route::put('/promociones/{promotion}', [PromotionController::class, 'update'])->name('restaurant.promotions.update');
        Route::patch('/promociones/{promotion}/estado', [PromotionController::class, 'toggle'])->name('restaurant.promotions.toggle');
        Route::delete('/promociones/{promotion}', [PromotionController::class, 'destroy'])->name('restaurant.promotions.destroy');

        Route::get('/combos', [ComboController::class, 'index'])->name('restaurant.combos');
        Route::post('/combos', [ComboController::class, 'store'])->name('restaurant.combos.store');
        Route::post('/combos/sugerir-ia', [ComboController::class, 'suggest'])
            ->middleware('throttle:6,1')
            ->name('restaurant.combos.suggest');
        Route::put('/combos/{combo}', [ComboController::class, 'update'])->name('restaurant.combos.update');
        Route::patch('/combos/{combo}/estado', [ComboController::class, 'toggle'])->name('restaurant.combos.toggle');
        Route::delete('/combos/{combo}', [ComboController::class, 'destroy'])->name('restaurant.combos.destroy');

        Route::get('/ventas', [SalesController::class, 'index'])->name('restaurant.sales');
        Route::get('/ventas/exportar/pdf', [SalesController::class, 'exportPdf'])->name('restaurant.sales.export.pdf');
        Route::get('/ventas/exportar/excel', [SalesController::class, 'exportCsv'])->name('restaurant.sales.export.excel');
        Route::get('/mas', MoreController::class)->name('restaurant.more');
        Route::post('/categorias', [SetupController::class, 'category'])->name('restaurant.categories.store');
        Route::post('/mesas', [SetupController::class, 'table'])->name('restaurant.tables.store');
        Route::post('/zonas', [ZoneController::class, 'store'])->name('restaurant.zones.store');
        Route::put('/zonas/{zone}', [ZoneController::class, 'update'])->name('restaurant.zones.update');
        Route::delete('/zonas/{zone}', [ZoneController::class, 'destroy'])->name('restaurant.zones.destroy');
        Route::put('/perfil', [SetupController::class, 'profile'])->name('restaurant.profile.update');
        Route::put('/comandas', [SetupController::class, 'commandSettings'])->name('restaurant.commands.update');
        Route::put('/apariencia', [SetupController::class, 'appearance'])->name('restaurant.appearance.update');
        Route::put('/horario', [SetupController::class, 'schedule'])->name('restaurant.schedule.update');
        Route::put('/whatsapp', [SetupController::class, 'whatsapp'])->name('restaurant.whatsapp.update');
        Route::put('/medios-pago', [SetupController::class, 'paymentMethods'])->name('restaurant.payment_methods.update');
        Route::post('/whatsapp/prueba', [SetupController::class, 'whatsappTest'])->name('restaurant.whatsapp.test');
        Route::post('/personal', [SetupController::class, 'staff'])->name('restaurant.staff.store');
        Route::put('/personal/{user}', [SetupController::class, 'staffUpdate'])->name('restaurant.staff.update');
        Route::delete('/personal/{user}', [SetupController::class, 'staffDestroy'])->name('restaurant.staff.destroy');

        Route::post('/validadores-pago', [PaymentValidatorController::class, 'store'])->name('restaurant.payment_validators.store');
        Route::patch('/validadores-pago/{validator}', [PaymentValidatorController::class, 'update'])->name('restaurant.payment_validators.update');
        Route::delete('/validadores-pago/{validator}', [PaymentValidatorController::class, 'destroy'])->name('restaurant.payment_validators.destroy');
    });

    Route::prefix('app')->middleware(['auth', 'pin', 'role:owner,cashier,waiter,kitchen,delivery', 'service'])->group(function () {
        Route::get('/operacion/pedidos', [OrderController::class, 'operations'])->name('restaurant.operations.orders');
        Route::patch('/operacion/pedidos/{order}/pago', [OrderController::class, 'payment'])->middleware('role:owner,cashier')->name('restaurant.operations.orders.payment');

        Route::get('/operacion/pedidos/{order}', function (Request $request, string $order) {
            $restaurant = $request->user()->business?->restaurant;
            abort_unless($restaurant, 404);

            $order = Order::query()
                ->with(['restaurant.business', 'table', 'zone', 'items', 'histories'])
                ->where('restaurant_id', $restaurant->id)
                ->whereIn('order_type', ['dine_in', 'delivery'])
                ->findOrFail($order);

            // El mesero solo puede ver pedidos de mesa; domicilio/WhatsApp queda
            // restringido a dueño y cajero.
            abort_unless($request->user()->canOperateOrderType($order->order_type), 403);

            return view('restaurant.operations.order', [
                'restaurant' => $restaurant,
                'order' => $order,
                'zones' => $restaurant->zones()->where('active', true)->orderBy('name')->get(),
                'products' => $restaurant->products()->where('is_available', true)->where('is_sold_out', false)->orderBy('name')->get(),
            ]);
        })->name('restaurant.operations.orders.show');

        Route::get('/operacion/pedidos/{order}/comprobante', [OrderController::class, 'paymentProof'])->middleware('role:owner,cashier')->name('restaurant.operations.orders.proof');

        Route::patch('/operacion/pedidos/{order}/editar', [OrderController::class, 'updateDetails'])->middleware('role:owner,cashier,waiter')->name('restaurant.operations.orders.update_details');

        Route::patch('/operacion/pedidos/{order}/estado', function (Request $request, string $order) {
            $restaurant = $request->user()->business?->restaurant;
            abort_unless($restaurant, 404);

            $order = Order::query()
                ->with(['restaurant', 'table', 'zone'])
                ->where('restaurant_id', $restaurant->id)
                ->whereIn('order_type', ['dine_in', 'delivery'])
                ->findOrFail($order);

            // El mesero no gestiona pedidos de domicilio/WhatsApp.
            abort_unless($request->user()->canOperateOrderType($order->order_type), 403);

            $data = $request->validate([
                'status' => ['required', 'string', 'in:'.implode(',', OrderStatusTransitionService::requestableStatuses())],
                'note' => ['nullable', 'string', 'max:500'],
                'cancellation_reason' => ['required_if:status,cancelled', 'nullable', 'string', 'max:500'],
            ], [
                'cancellation_reason.required_if' => 'Indica el motivo de cancelación del pedido.',
            ]);

            $role = $request->user()->role;

            abort_unless(OrderStatusTransitionService::isAllowedForRole($role, $data['status']), 403);

            if ($data['status'] === $order->status) {
                return redirect()
                    ->back(302, [], route('restaurant.operations.orders'))
                    ->with('ok', 'El pedido ya está en ese estado.');
            }

            abort_unless(OrderStatusTransitionService::canTransition($order->status, $data['status']), 422, 'Ese cambio de estado no es válido.');

            $restaurantId = $restaurant->id;
            $orderId = $order->id;
            $userId = $request->user()->id;

            $order = DB::transaction(function () use ($orderId, $restaurantId, $data, $userId) {
                $order = Order::query()
                    ->with(['restaurant', 'table', 'zone'])
                    ->where('restaurant_id', $restaurantId)
                    ->whereIn('order_type', ['dine_in', 'delivery'])
                    ->lockForUpdate()
                    ->findOrFail($orderId);

                $previousStatus = $order->status;

                if ($previousStatus === $data['status']) {
                    return $order;
                }

                abort_unless(OrderStatusTransitionService::canTransition($previousStatus, $data['status']), 422, 'Ese cambio de estado no es válido.');

                OrderStatusTransitionService::apply($order, $data['status']);

                if ($data['status'] === 'cancelled') {
                    $order->update([
                        'cancellation_reason' => trim((string) $data['cancellation_reason']),
                        'cancelled_by' => $userId,
                    ]);
                }

                $order->histories()->create([
                    'user_id' => $userId,
                    'status' => $data['status'],
                    'note' => $data['note'] ?? null,
                ]);

                if ($data['status'] === 'cancelled' && $previousStatus !== 'cancelled') {
                    app(OrderInventoryService::class)->restore($order);
                }

                return $order;
            });

            $order->refresh()->loadMissing(['restaurant', 'zone', 'table', 'items']);

            return redirect()
                ->back(302, [], route('restaurant.operations.orders'))
                ->with('ok', 'Estado del pedido actualizado.');
        })->name('restaurant.operations.orders.status');
    });

    Route::prefix('app')->middleware(['pin', 'role:owner,cashier,waiter,kitchen', 'service'])->group(function () {
        Route::get('/kds', [KdsController::class, 'index'])->name('restaurant.kds.index');
        Route::get('/kds/poll', [KdsController::class, 'poll'])->middleware('throttle:120,1')->name('restaurant.kds.poll');
        Route::get('/kds/rondas/{round}/ticket', [KdsController::class, 'ticket'])->name('restaurant.kds.ticket');
        Route::post('/kds/rondas/{round}/print', [KdsController::class, 'printTicket'])->name('restaurant.kds.print');
        Route::post('/kds/rondas/{round}/confirm', [KdsController::class, 'confirm'])->middleware('role:owner,cashier,waiter')->name('restaurant.kds.confirm');
        Route::post('/kds/rondas/{round}/preparing', [KdsController::class, 'markPreparing'])->name('restaurant.kds.preparing');
        Route::post('/kds/rondas/{round}/ready', [KdsController::class, 'markReady'])->name('restaurant.kds.ready');
        Route::post('/kds/rondas/{round}/served', [KdsController::class, 'markServed'])->name('restaurant.kds.served');
        Route::post('/kds/rondas/{round}/cancel', [KdsController::class, 'cancel'])->middleware('role:owner,cashier')->name('restaurant.kds.cancel');
        Route::get('/kds/mesas/{table}', [KdsController::class, 'tableAccount'])->name('restaurant.kds.table');
    });

    Route::prefix('admin')->middleware('role:superadmin')->group(function () {
        Route::get('/', [AdminController::class, 'dashboard'])->name('admin.dashboard');

        Route::get('/negocios', [BusinessAdminController::class, 'index'])->name('admin.tenants.index');
        Route::get('/negocios/crear', [BusinessAdminController::class, 'create'])->name('admin.businesses.create');
        Route::put('/negocios/{business}', [BusinessAdminController::class, 'update'])->name('admin.businesses.update');
        Route::delete('/negocios/{business}', [BusinessAdminController::class, 'destroy'])->name('admin.businesses.destroy');
        Route::post('/negocios/{business}/propietario', [BusinessAdminController::class, 'resetOwner'])->name('admin.businesses.owner');
        Route::post('/negocios/{business}/resenas', [BusinessAdminController::class, 'updateReview'])->name('admin.businesses.review');

        Route::post('/restaurantes', [TenantAdminController::class, 'store'])->name('admin.tenants.store');
        Route::post('/restaurantes/{restaurant}/renovar', [TenantAdminController::class, 'renew'])->name('admin.tenants.renew');
        Route::post('/restaurantes/{restaurant}/plan', [TenantAdminController::class, 'updatePlan'])->name('admin.tenants.plan');
        Route::post('/restaurantes/{restaurant}/suspender', [TenantAdminController::class, 'suspend'])->name('admin.tenants.suspend');
        Route::post('/restaurantes/{restaurant}/activar', [TenantAdminController::class, 'activate'])->name('admin.tenants.activate');
        Route::post('/restaurantes/{restaurant}/impersonar', [TenantAdminController::class, 'impersonate'])->name('admin.tenants.impersonate');
        Route::post('/restaurantes/{restaurant}/whatsapp/qr', [TenantAdminController::class, 'whatsappQr'])->name('admin.tenants.whatsapp.qr');
        Route::post('/restaurantes/{restaurant}/whatsapp/reconectar', [TenantAdminController::class, 'whatsappReconnect'])->name('admin.tenants.whatsapp.reconnect');
        Route::post('/restaurantes/{restaurant}/whatsapp/probar', [TenantAdminController::class, 'whatsappTest'])->name('admin.tenants.whatsapp.test');
        Route::post('/restaurantes/{restaurant}/whatsapp/webhook', [TenantAdminController::class, 'whatsappWebhook'])->name('admin.tenants.whatsapp.webhook');

        Route::get('/planes', [PlanAdminController::class, 'index'])->name('admin.plans.index');
        Route::put('/planes/{plan}', [PlanAdminController::class, 'update'])->name('admin.plans.update');

        Route::get('/solicitudes', [PlanRequestAdminController::class, 'index'])->name('admin.plan_requests.index');
        Route::patch('/solicitudes/{planRequest}', [PlanRequestAdminController::class, 'update'])->name('admin.plan_requests.update');

        Route::post('/negocios',[AdminController::class, 'storeBusiness'])->name('admin.business.store');
        Route::post('/negocios/{business}/suscripcion',[BillingAdminController::class, 'store'])->name('admin.subscription.store');
        Route::post('/negocios/{business}/prueba',TrialAdminController::class)->name('admin.trial.store');
    });
});
