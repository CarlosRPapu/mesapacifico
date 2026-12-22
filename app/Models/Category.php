<?php
namespace App\Models;
use App\Services\PublicMenuCache;
use Illuminate\Database\Eloquent\Model;
class Category extends Model
{
    protected $fillable=['restaurant_id','name','sort_order','active'];
    protected function casts(): array { return ['active'=>'boolean']; }
    protected static function booted(): void
    {
        static::saved(fn (Category $category) => PublicMenuCache::forget((int) $category->restaurant_id));
        static::deleted(fn (Category $category) => PublicMenuCache::forget((int) $category->restaurant_id));
    }
    public function restaurant(){ return $this->belongsTo(Restaurant::class); }
    public function products(){ return $this->hasMany(Product::class)->orderBy('sort_order'); }
}
