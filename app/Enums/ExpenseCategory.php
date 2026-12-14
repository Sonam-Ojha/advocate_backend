<?php

namespace App\Enums;

/** Platform business expense categories (Phase 17, D17). Labels: `analytics.expense_categories.<value>`. */
enum ExpenseCategory: string
{
    case Hosting = 'hosting';
    case Database = 'database';
    case Storage = 'storage';
    case AiProviders = 'ai_providers';
    case Sms = 'sms';
    case Email = 'email';
    case Whatsapp = 'whatsapp';
    case PaymentGatewayFees = 'payment_gateway_fees';
    case SoftwareSubscriptions = 'software_subscriptions';
    case Marketing = 'marketing';
    case Other = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }

    public function label(): string
    {
        return __('analytics.expense_categories.'.$this->value);
    }
}
