<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
class Business extends Model
{
    protected $fillable=['name','slug','type','logo_path','google_review_url','active'];
    protected function casts(): array { return ['active'=>'boolean']; }
    public function restaurant(){ return $this->hasOne(Restaurant::class); }
    public function restaurants(){ return $this->hasMany(Restaurant::class); }
    public function users(){ return $this->hasMany(User::class); }
    public function smartLinks(){ return $this->hasMany(SmartLink::class); }
    public function subscriptions(){ return $this->hasMany(Subscription::class); }
    public function payments(){ return $this->hasMany(Payment::class); }
    public function events(){ return $this->hasMany(TenantEvent::class); }

    public function isDemo(): bool
    {
        return str_contains(Str::lower((string) ($this->slug ?? '')), 'demo');
    }

    public function hasActiveService(): bool
    {
        if (!$this->active) return false;
        return $this->subscriptions()
            ->where('status','active')
            ->whereDate('starts_at','<=',today())
            ->whereDate('ends_at','>=',today())
            ->exists();
    }

    /** Slug único derivado del nombre (sin sufijo aleatorio salvo colisión). */
    public static function uniqueSlug(string $name): string
    {
        $base = trim(Str::slug($name));
        $base = $base !== '' ? $base : 'negocio';
        $slug = $base;
        $i = 1;

        while (static::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$i;
            $i++;
        }

        return $slug;
    }

    /** URL pública del negocio: menú para restaurantes o enlace de reseñas. */
    public function publicUrl(): ?string
    {
        if ($this->restaurant !== null) {
            return route('public.menu', $this->slug);
        }

        $review = $this->smartLinks()->where('type', 'review')->where('active', true)->first();

        return $review ? route('smart.open', $review->code) : null;
    }

    /** URL de reseñas de Google configurada, si existe. */
    public function reviewUrl(): ?string
    {
        $url = trim((string) ($this->google_review_url ?? ''));

        return $url !== '' ? $url : null;
    }
}
