<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Payment extends Model
{
    protected $fillable=['business_id','subscription_id','amount','method','reference','paid_at'];
    protected function casts(): array { return ['amount'=>'decimal:2','paid_at'=>'datetime']; }
    public function business(){ return $this->belongsTo(Business::class); }
    public function subscription(){ return $this->belongsTo(Subscription::class); }
}
