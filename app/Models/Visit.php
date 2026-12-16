<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Visit extends Model
{
    public $timestamps=false;
    protected $fillable=['smart_link_id','source','ip_hash','user_agent','visited_at'];
    protected function casts(): array { return ['visited_at'=>'datetime']; }
    public function smartLink(){ return $this->belongsTo(SmartLink::class); }
}
