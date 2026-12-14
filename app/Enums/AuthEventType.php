<?php

namespace App\Enums;

/**
 * Authentication events recorded in `auth_events` (Super Admin analytics).
 * Definitions: docs/SUPER_ADMIN_REQUIREMENTS.md, section 6.
 */
enum AuthEventType: string
{
    /** A sign-in that started a session or app token (registration included, see `properties.registration`). */
    case LoginSucceeded = 'login_succeeded';
    /** A refused sign-in: wrong credentials or code, inactive account, wrong portal, rate limit. */
    case LoginFailed = 'login_failed';
    /** A code request that passed the limits (`properties.resend`, `properties.delivered`). */
    case OtpRequested = 'otp_requested';
    /** A code request refused by the resend cooldown, the hourly limit or the route rate limit. */
    case OtpThrottled = 'otp_throttled';
    case OtpVerified = 'otp_verified';
    /** A wrong code, no usable code, or too many attempts. */
    case OtpVerificationFailed = 'otp_verification_failed';
    /** A code that reached its expiry unused (recorded by legalworkspace:record-otp-expiries). */
    case OtpExpired = 'otp_expired';
}
