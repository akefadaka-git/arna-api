<?php
declare(strict_types=1);
namespace MaaleArna\Arna\Core\Platform\Events\Services;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use MaaleArna\Arna\Core\Platform\Events\Models\DomainEventOutbox;
final class DomainEventOutboxService
{
    public function append(?int $tenantId,string $aggregateType,string $aggregateId,string $eventType,int $schemaVersion,array $payload): DomainEventOutbox
    {
        if (!preg_match('/^[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*$/D',$eventType) || $schemaVersion < 1) {
            throw new InvalidArgumentException('A domain event requires a valid stable event type and positive schema version.');
        }
        if ($aggregateType === '' || $aggregateId === '') {
            throw new InvalidArgumentException('A domain event requires an aggregate type and identifier.');
        }
        return DomainEventOutbox::query()->create([
            'event_uuid'=>(string)Str::uuid(),
            'tenant_id'=>$tenantId,
            'aggregate_type'=>$aggregateType,
            'aggregate_id'=>$aggregateId,
            'event_type'=>$eventType,
            'schema_version'=>$schemaVersion,
            'payload'=>$payload,
            'occurred_at'=>now(),
            'available_at'=>now(),
            'status'=>'pending',
            'attempts'=>0,
        ]);
    }

    /** @return list<DomainEventOutbox> */
    public function claim(int $limit=50): array
    {
        if ($limit < 1 || $limit > 250) {
            throw new InvalidArgumentException('Outbox claim limit must be between 1 and 250.');
        }
        return DB::transaction(function () use ($limit): array {
            $rows=DomainEventOutbox::query()->where('status','pending')->where('available_at','<=',now())
                ->orderBy('id')->lockForUpdate()->limit($limit)->get();
            foreach ($rows as $row) {
                $row->forceFill(['status'=>'processing','locked_at'=>now(),'attempts'=>$row->attempts+1])->save();
            }
            return $rows->all();
        });
    }

    public function markDelivered(DomainEventOutbox $event): void
    {
        $event->forceFill(['status'=>'delivered','delivered_at'=>now(),'locked_at'=>null,'last_error'=>null])->save();
    }

    public function releaseForRetry(DomainEventOutbox $event,string $reason,int $delaySeconds=60): void
    {
        if ($delaySeconds < 1 || $delaySeconds > 86400) {
            throw new InvalidArgumentException('Outbox retry delay must be between 1 and 86400 seconds.');
        }
        $event->forceFill([
            'status'=>'pending',
            'available_at'=>Carbon::now()->addSeconds($delaySeconds),
            'locked_at'=>null,
            'last_error'=>mb_substr($reason,0,4000),
        ])->save();
    }
}
