<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Subscription extends Model
{
    protected $fillable=['business_id','plan_name','billing_cycle','amount','starts_at','ends_at','status'];
    protected function casts(): array { return ['amount'=>'decimal:2','starts_at'=>'date','ends_at'=>'date']; }
    public function business(){ return $this->belongsTo(Business::class); }
    public function payments(){ return $this->hasMany(Payment::class); }
}
