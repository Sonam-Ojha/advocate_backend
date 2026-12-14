<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One gateway webhook event (Phase 11). The unique (gateway, event_id) pair
 * makes webhook processing idempotent; the payload itself is not stored.
 */
class PaymentWebhookEvent extends Model
{
    protected $guarded = ['id'];
}
