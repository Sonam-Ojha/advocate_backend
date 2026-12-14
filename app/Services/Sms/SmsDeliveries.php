<?php

namespace App\Services\Sms;

use App\Enums\OtpPurpose;
use App\Enums\SmsDeliveryStatus;
use App\Models\SmsDelivery;
use App\Models\User;
use App\Services\Auth\AuthEvents;
use App\Services\Otp\OtpDeliveryResult;
use App\Support\PhoneNumber;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Records every SMS handed to the configured provider (`sms_deliveries`):
 * provider usage, delivery state and the provider's actual cost when it
 * reports one. Never stores the phone number (only an HMAC) or the text.
 *
 * Delivery reports: when an SMS provider is added (KNOWN_ISSUES #19), its
 * webhook controller verifies the provider's signature and calls
 * deliveryReport(); until then a message stays "sent" (or "logged" for the
 * development adapter).
 */
class SmsDeliveries
{
    public function recordOtp(string $phone, OtpPurpose $purpose, string $trackingId, OtpDeliveryResult $result): void
    {
        $this->store($phone, 'otp_'.$purpose->value, $trackingId, [
            'provider' => $result->provider,
            'provider_message_id' => $result->providerMessageId,
            'status' => $result->status,
            'error_code' => $result->errorCode,
            'segments' => $result->segments,
            'cost_amount' => $result->costAmount,
            'cost_currency' => $result->costCurrency,
            'sent_at' => $result->status->reachedProvider() ? Carbon::now() : null,
            'failed_at' => $result->status === SmsDeliveryStatus::Failed ? Carbon::now() : null,
        ]);
    }

    public function recordOtpFailure(string $phone, OtpPurpose $purpose, string $trackingId, string $provider, ?string $errorCode): void
    {
        $this->store($phone, 'otp_'.$purpose->value, $trackingId, [
            'provider' => $provider,
            'status' => SmsDeliveryStatus::Failed,
            'error_code' => $errorCode !== null ? mb_substr($errorCode, 0, 60) : null,
            'failed_at' => Carbon::now(),
        ]);
    }

    /**
     * Applies a provider's delivery report to the message it sent. Returns
     * false when no message matches. A report may also carry the final cost.
     */
    public function deliveryReport(string $provider, string $providerMessageId, SmsDeliveryStatus $status, ?string $errorCode = null, ?string $costAmount = null, ?string $costCurrency = null, ?Carbon $at = null): bool
    {
        $delivery = SmsDelivery::query()
            ->where('provider', $provider)
            ->where('provider_message_id', $providerMessageId)
            ->first();

        if (! $delivery) {
            return false;
        }

        $at ??= Carbon::now();
        $delivery->fill([
            'status' => $status,
            'error_code' => $errorCode ?? $delivery->error_code,
            'delivered_at' => $status === SmsDeliveryStatus::Delivered ? $at : $delivery->delivered_at,
            'failed_at' => $status === SmsDeliveryStatus::Failed ? $at : $delivery->failed_at,
        ]);
        if ($costAmount !== null) {
            $delivery->fill(['cost_amount' => $costAmount, 'cost_currency' => $costCurrency]);
        }
        $delivery->save();

        return true;
    }

    /** @param  array<string, mixed>  $attributes */
    private function store(string $phone, string $purpose, string $trackingId, array $attributes): void
    {
        try {
            $normalized = PhoneNumber::normalize($phone) ?? $phone;

            SmsDelivery::create([
                ...$attributes,
                'purpose' => $purpose,
                'otp_tracking_id' => $trackingId,
                'user_id' => User::query()->where('phone', $normalized)->value('id'),
                'phone_hash' => AuthEvents::identifierHash('phone', $normalized),
                'country_code' => self::countryCode($normalized),
            ]);
        } catch (Throwable $e) {
            report(new \RuntimeException('Could not record SMS delivery: '.$e->getMessage()));
        }
    }

    /** "+91" for Indian numbers; null when the code cannot be told apart reliably. */
    private static function countryCode(string $e164): ?string
    {
        return str_starts_with($e164, '+91') && strlen($e164) === 13 ? '+91' : null;
    }
}
