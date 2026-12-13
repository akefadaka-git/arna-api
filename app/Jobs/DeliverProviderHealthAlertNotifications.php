<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Throwable;

final class DeliverProviderHealthAlertNotifications implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;
    public int $timeout = 30;

    public readonly int $alertId;

    public readonly string $eventAt;

    public function __construct(int $alertId, ?string $eventAt = null)
    {
        $this->alertId = $alertId;
        $this->eventAt = $eventAt ?? now()->toIso8601String();
    }

    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function handle(): void
    {
        $alert = DB::table('platform_integration_health_alerts as a')
            ->join('platform_integrations as i', 'i.id', '=', 'a.integration_id')
            ->where('a.id', $this->alertId)
            ->select('a.*', 'i.integration_key', 'i.name as integration_name')
            ->first();

        if (!$alert || $alert->resolved_at !== null) {
            return;
        }

        $recipients = config('services.provider_health_alerts.recipients', []);
        if (!is_array($recipients)) {
            return;
        }

        $cooldownMinutes = max(1, min(1440, (int) config('services.provider_health_alerts.cooldown_minutes', 30)));
        $window = $this->cooldownWindow($cooldownMinutes);

        $deliveryException = null;
        foreach (array_unique($recipients) as $recipient) {
            if (!is_string($recipient) || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }

            $recipientHash = hash('sha256', strtolower(trim($recipient)));
            $key = [
                'alert_id' => $this->alertId,
                'channel' => 'email',
                'recipient_hash' => $recipientHash,
                'cooldown_window' => $window,
            ];

            DB::table('platform_integration_health_notification_deliveries')->insertOrIgnore([
                ...$key,
                'recipient_address' => Crypt::encryptString($recipient),
                'status' => 'queued',
                'attempt_count' => 0,
                'available_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $delivery = DB::table('platform_integration_health_notification_deliveries')
                ->where($key)->first();

            if (!$delivery || !in_array($delivery->status, ['queued', 'retrying', 'sending'], true)) {
                continue;
            }
            if ($delivery->status === 'sending' && Carbon::parse($delivery->updated_at)->gt(now()->subSeconds(45))) {
                continue;
            }
            if ($delivery->available_at !== null && Carbon::parse($delivery->available_at)->isFuture()) {
                continue;
            }
            $recentlySent = DB::table('platform_integration_health_notification_deliveries')
                ->where('alert_id', $this->alertId)->where('channel', 'email')
                ->where('recipient_hash', $recipientHash)->where('status', 'sent')
                ->where('sent_at', '>=', now()->subMinutes($cooldownMinutes))
                ->where('id', '<>', $delivery->id)->exists();
            if ($recentlySent) {
                DB::table('platform_integration_health_notification_deliveries')
                    ->where('id', $delivery->id)->whereIn('status', ['queued', 'retrying'])
                    ->update(['status' => 'suppressed', 'updated_at' => now()]);
                continue;
            }

            $claimed = DB::table('platform_integration_health_notification_deliveries')
                ->where('id', $delivery->id)
                ->whereIn('status', ['queued', 'retrying', 'sending'])
                ->where(function ($query): void {
                    $query->whereNull('available_at')->orWhere('available_at', '<=', now());
                })
                ->where(function ($query): void {
                    $query->whereIn('status', ['queued', 'retrying'])
                        ->orWhere(function ($stale): void {
                            $stale->where('status', 'sending')->where('updated_at', '<=', now()->subSeconds(45));
                        });
                })
                ->update([
                    'status' => 'sending',
                    'attempt_count' => DB::raw('attempt_count + 1'),
                    'last_error_code' => null,
                    'updated_at' => now(),
                ]);
            if ($claimed !== 1) {
                continue;
            }

            $subject = sprintf('[ARNA] Provider health %s: %s', $alert->severity, $alert->integration_key);
            $body = implode("\n", [
                'Maale Arna Smart System — Provider Health Alert',
                '',
                'Integration: ' . $alert->integration_name,
                'Integration key: ' . $alert->integration_key,
                'Health state: ' . $alert->state,
                'Severity: ' . $alert->severity,
                'Occurrences: ' . (int) $alert->occurrence_count,
                'First seen: ' . $alert->first_seen_at,
                'Last seen: ' . $alert->last_seen_at,
                '',
                'This message contains operational metadata only. No credentials, provider response bodies or response headers are included.',
            ]);

            try {
                $recipientAddress = Crypt::decryptString((string) $delivery->recipient_address);
                Mail::raw($body, static function ($message) use ($recipientAddress, $subject): void {
                    $message->to($recipientAddress)->subject($subject);
                });
                DB::table('platform_integration_health_notification_deliveries')
                    ->where('id', $delivery->id)
                    ->update(['status' => 'sent', 'sent_at' => now(), 'available_at' => null, 'updated_at' => now()]);
            } catch (Throwable $exception) {
                DB::table('platform_integration_health_notification_deliveries')
                    ->where('id', $delivery->id)
                    ->update([
                        'status' => 'retrying',
                        'available_at' => now()->addSeconds(60),
                        'last_error_code' => 'mail_transport_error',
                        'updated_at' => now(),
                    ]);
                $deliveryException ??= $exception;
                continue;
            }
        }
        if ($deliveryException !== null) {
            throw $deliveryException;
        }
    }

    public function failed(Throwable $exception): void
    {
        DB::table('platform_integration_health_notification_deliveries')
            ->where('alert_id', $this->alertId)
            ->where('cooldown_window', $this->cooldownWindow())
            ->whereIn('status', ['queued', 'sending', 'retrying'])
            ->where('attempt_count', '>', 0)
            ->update([
                'status' => 'failed',
                'last_error_code' => 'retry_limit_exceeded',
                'updated_at' => now(),
            ]);
    }

    private function cooldownWindow(?int $cooldownMinutes = null): Carbon
    {
        $minutes = $cooldownMinutes ?? max(1, min(1440, (int) config('services.provider_health_alerts.cooldown_minutes', 30)));
        $windowSeconds = $minutes * 60;
        $eventTime = Carbon::parse($this->eventAt);

        return Carbon::createFromTimestamp(intdiv($eventTime->timestamp, $windowSeconds) * $windowSeconds);
    }
}
