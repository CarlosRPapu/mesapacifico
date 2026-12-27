<?php

namespace App\Models;

use App\Notifications\ResetPasswordNotification;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Hash;
use NotificationChannels\WebPush\HasPushSubscriptions;

class User extends Authenticatable
{
    use HasFactory, Notifiable, HasPushSubscriptions;

    public const ROLE_SUPERADMIN = 'superadmin';

    public const ROLE_OWNER = 'owner';

    public const ROLE_CASHIER = 'cashier';

    public const ROLE_WAITER = 'waiter';

    public const ROLE_KITCHEN = 'kitchen';

    public const ROLE_DELIVERY = 'delivery';

    /** Roles que pueden validar/rechazar pagos y avanzar pedidos. */
    public const PAYMENT_ROLES = [self::ROLE_OWNER, self::ROLE_CASHIER];

    /** Roles que operan la caja y ven los montos del negocio. */
    public const FINANCE_ROLES = [self::ROLE_OWNER, self::ROLE_CASHIER];

    /** Roles que pueden entrar al menú del panel. */
    public const MENU_ROLES = [self::ROLE_OWNER, self::ROLE_CASHIER, self::ROLE_WAITER];

    /** Roles que pueden ajustar disponibilidad/stock ("Agotado hoy"). */
    public const STOCK_ROLES = [self::ROLE_OWNER, self::ROLE_CASHIER];

    /** Roles que administran la configuración completa del restaurante. */
    public const SETTINGS_ROLES = [self::ROLE_OWNER];

    protected $fillable = ['business_id','name','email','password','pin_hash','role','active'];
    protected $hidden = ['password','pin_hash','remember_token'];
    protected function casts(): array { return ['email_verified_at'=>'datetime','password'=>'hashed','active'=>'boolean']; }

    public function business() { return $this->belongsTo(Business::class); }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification((string) $token));
    }
    public function hasRole(...$roles): bool { return in_array($this->role, $roles, true); }
    public function verifyPin(string $pin): bool { return $this->pin_hash && Hash::check($pin, $this->pin_hash); }

    public function isOwner(): bool { return $this->hasRole(self::ROLE_OWNER); }
    public function isCashier(): bool { return $this->hasRole(self::ROLE_CASHIER); }
    public function isWaiter(): bool { return $this->hasRole(self::ROLE_WAITER); }

    public function canValidatePayments(): bool
    {
        return $this->active && $this->hasRole(...self::PAYMENT_ROLES);
    }

    public function canManageSettings(): bool
    {
        return $this->active && $this->hasRole(...self::SETTINGS_ROLES);
    }

    /** Puede disparar una notificación push de prueba a sus dispositivos. */
    public function canSendPushTest(): bool
    {
        if (! $this->active) {
            return false;
        }

        if ($this->hasRole(self::ROLE_SUPERADMIN, self::ROLE_OWNER)) {
            return true;
        }

        return (bool) $this->business?->isDemo();
    }

    public function canManageUsers(): bool
    {
        return $this->active && $this->hasRole(...self::SETTINGS_ROLES);
    }

    /** Puede crear/editar platos y precios (solo el dueño). */
    public function canManageMenu(): bool
    {
        return $this->active && $this->hasRole(...self::SETTINGS_ROLES);
    }

    /** Puede marcar platos como agotados y ajustar stock (dueño y cajero). */
    public function canManageStock(): bool
    {
        return $this->active && $this->hasRole(...self::STOCK_ROLES);
    }

    /** Puede ver métricas, ventas y montos del negocio (dueño y cajero). */
    public function canViewFinance(): bool
    {
        return $this->active && $this->hasRole(...self::FINANCE_ROLES);
    }

    /**
     * El mesero solo opera pedidos de mesa (dine_in); el resto de roles
     * operativos puede gestionar mesa y domicilio.
     */
    public function canOperateOrderType(string $orderType): bool
    {
        if (! $this->active) {
            return false;
        }

        if ($this->isWaiter()) {
            return $orderType === 'dine_in';
        }

        return $this->hasRole(
            self::ROLE_OWNER,
            self::ROLE_CASHIER,
            self::ROLE_KITCHEN,
            self::ROLE_DELIVERY,
        );
    }
}
