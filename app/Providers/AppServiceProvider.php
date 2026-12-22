<?php

namespace App\Providers;

use App\Services\PaymentValidationNotifier;
use App\Services\WhatsAppNotificationService;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        WhatsAppNotificationService::register();
        app(PaymentValidationNotifier::class)->register();

        Blade::directive('assetv', function (string $expression): string {
            return "<?php echo e(\\App\\Support\\AssetVersion::url({$expression})); ?>";
        });
    }
}
