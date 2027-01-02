<?php
declare(strict_types=1);
namespace MaaleArna\Arna\Core\Platform\Events\Models;
use Illuminate\Database\Eloquent\Model;
final class DomainEventOutbox extends Model
{
    protected $table='domain_event_outbox';
    protected $fillable=['event_uuid','claim_token','tenant_id','aggregate_type','aggregate_id','event_type','schema_version','payload','occurred_at','available_at','status','attempts','locked_at','delivered_at','last_error'];
    protected function casts(): array
    {
        return ['payload'=>'array','occurred_at'=>'immutable_datetime','available_at'=>'immutable_datetime','locked_at'=>'immutable_datetime','delivered_at'=>'immutable_datetime'];
    }
}
