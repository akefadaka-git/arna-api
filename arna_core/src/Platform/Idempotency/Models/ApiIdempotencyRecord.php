<?php
declare(strict_types=1);
namespace MaaleArna\Arna\Core\Platform\Idempotency\Models;
use Illuminate\Database\Eloquent\Model;
final class ApiIdempotencyRecord extends Model
{
    protected $table='api_idempotency_records';
    protected $fillable=['tenant_id','actor_user_id','operation','idempotency_key','request_hash','state','response_status','response_body','expires_at','completed_at'];
    protected function casts(): array
    {
        return ['response_body'=>'array','expires_at'=>'immutable_datetime','completed_at'=>'immutable_datetime'];
    }
}
