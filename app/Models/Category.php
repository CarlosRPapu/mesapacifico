<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Category extends Model
{
    protected $fillable=['restaurant_id','name','sort_order','active'];
    protected function casts(): array { return ['active'=>'boolean']; }
    public function restaurant(){ return $this->belongsTo(Restaurant::class); }
    public function products(){ return $this->hasMany(Product::class)->orderBy('sort_order'); }
}
