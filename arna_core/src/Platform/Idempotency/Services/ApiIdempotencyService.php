<?php
declare(strict_types=1);
namespace MaaleArna\Arna\Core\Platform\Idempotency\Services;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Platform\Idempotency\Models\ApiIdempotencyRecord;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use InvalidArgumentException;
final class ApiIdempotencyService
{
    public function reserve(int $tenantId,int $actorUserId,string $operation,string $key,array $request,int $ttlMinutes=1440): ApiIdempotencyRecord
    {
        if ($tenantId<1 || $actorUserId<1 || !preg_match('/^[a-z][a-z0-9._-]{1,119}$/D',$operation)) {
            throw new InvalidArgumentException('A valid tenant, actor and stable operation identifier are required.');
        }
        if (!preg_match('/^[A-Za-z0-9._:-]{16,96}$/D',$key) || $ttlMinutes<1 || $ttlMinutes>10080) {
            throw new InvalidArgumentException('Invalid idempotency key or retention period.');
        }
        $hash=hash('sha256',json_encode($this->canonicalize($request),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        try {
            return DB::transaction(function () use ($tenantId,$actorUserId,$operation,$key,$hash,$ttlMinutes): ApiIdempotencyRecord {
                $existing=ApiIdempotencyRecord::query()
                    ->where(['tenant_id'=>$tenantId,'actor_user_id'=>$actorUserId,'operation'=>$operation,'idempotency_key'=>$key])
                    ->lockForUpdate()->first();
                if ($existing!==null && $existing->expires_at->isPast()) {
                    $existing->delete();
                    $existing=null;
                }
                if ($existing!==null) {
                    if (!hash_equals($existing->request_hash,$hash)) {
                        throw new ConflictHttpException('The idempotency key was already used with a different request.');
                    }
                    if ($existing->state!=='completed') {
                        throw new ConflictHttpException('An identical request is already being processed.');
                    }
                    return $existing;
                }
                return ApiIdempotencyRecord::query()->create([
                    'tenant_id'=>$tenantId,'actor_user_id'=>$actorUserId,'operation'=>$operation,'idempotency_key'=>$key,
                    'request_hash'=>$hash,'state'=>'processing','expires_at'=>now()->addMinutes($ttlMinutes),
                ]);
            });
        } catch (QueryException $exception) {
            if (!in_array((string)$exception->getCode(),['23000','23505'],true)) {
                throw $exception;
            }
            $existing=ApiIdempotencyRecord::query()
                ->where(['tenant_id'=>$tenantId,'actor_user_id'=>$actorUserId,'operation'=>$operation,'idempotency_key'=>$key])->first();
            if ($existing===null) {
                throw $exception;
            }
            if (!hash_equals($existing->request_hash,$hash)) {
                throw new ConflictHttpException('The idempotency key was already used with a different request.',previous:$exception);
            }
            if ($existing->state!=='completed') {
                throw new ConflictHttpException('An identical request is already being processed.',previous:$exception);
            }
            return $existing;
        }
    }

    public function complete(ApiIdempotencyRecord $record,int $status,array $body): void
    {
        if ($status<100 || $status>599) {
            throw new InvalidArgumentException('A valid HTTP response status is required.');
        }
        if ($record->state!=='processing') {
            throw new ConflictHttpException('Only a reserved idempotency record can be completed.');
        }
        $record->forceFill(['state'=>'completed','response_status'=>$status,'response_body'=>$body,'completed_at'=>now()])->save();
    }

    public function abandon(ApiIdempotencyRecord $record): void
    {
        if ($record->state!=='completed') {
            $record->delete();
        }
    }

    private function canonicalize(array $value): array
    {
        if (array_is_list($value)) {
            return array_map(fn ($item) => is_array($item) ? $this->canonicalize($item) : $item,$value);
        }
        ksort($value);
        foreach ($value as $key=>$item) {
            if (is_array($item)) {
                $value[$key]=$this->canonicalize($item);
            }
        }
        return $value;
    }
}
