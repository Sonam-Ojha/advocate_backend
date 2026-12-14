<?php

namespace Tests\Support;

use App\Contracts\OtpSender;
use App\Enums\OtpPurpose;
use App\Enums\SmsDeliveryStatus;
use App\Services\Otp\OtpDeliveryException;
use App\Services\Otp\OtpDeliveryResult;

/** Captures OTP deliveries in tests instead of logging them. */
class FakeOtpSender implements OtpSender
{
    /** @var list<array{phone: string, code: string, purpose: OtpPurpose, locale: string}> */
    public array $sent = [];

    /** What the next send() reports, like a real provider would (null = "logged"). */
    public ?OtpDeliveryResult $nextResult = null;

    /** Set to make the next send() fail with this provider error code. */
    public ?string $failNextWith = null;

    public function send(string $phone, string $code, OtpPurpose $purpose, string $locale): OtpDeliveryResult
    {
        if ($this->failNextWith !== null) {
            $error = $this->failNextWith;
            $this->failNextWith = null;

            throw new OtpDeliveryException('Provider refused the message.', $error);
        }

        $this->sent[] = compact('phone', 'code', 'purpose', 'locale');
        $result = $this->nextResult ?? new OtpDeliveryResult('fake', SmsDeliveryStatus::Logged);
        $this->nextResult = null;

        return $result;
    }

    public function isTestAdapter(): bool
    {
        return true;
    }

    public function lastCodeFor(string $phone): ?string
    {
        foreach (array_reverse($this->sent) as $message) {
            if ($message['phone'] === $phone) {
                return $message['code'];
            }
        }

        return null;
    }
}
