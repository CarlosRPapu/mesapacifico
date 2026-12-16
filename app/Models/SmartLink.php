<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class SmartLink extends Model
{
    protected $fillable=['business_id','restaurant_id','restaurant_table_id','type','code','destination_url','active'];
    protected function casts(): array { return ['active'=>'boolean']; }
    public function business(){ return $this->belongsTo(Business::class); }
    public function restaurant(){ return $this->belongsTo(Restaurant::class); }
    public function table(){ return $this->belongsTo(RestaurantTable::class,'restaurant_table_id'); }
    public function visits(){ return $this->hasMany(Visit::class); }
}
