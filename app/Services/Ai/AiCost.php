<?php

namespace App\Services\Ai;

use App\Enums\AiProviderKey;

/**
 * Cost of one provider call. The Claude, OpenAI and Ollama chat APIs do not
 * return a price, so: Ollama runs locally (zero, source "local"); Claude and
 * OpenAI are estimated from the per-million-token prices a Super Admin enters
 * (source "estimate", USD); without prices the cost stays unknown (null).
 */
final class AiCost
{
    /**
     * @return array{cost: ?string, cost_source: ?string, currency: ?string}
     */
    public static function for(AiProviderSettings $settings, int $inputTokens, int $outputTokens): array
    {
        if ($settings->key === AiProviderKey::Ollama) {
            return ['cost' => '0', 'cost_source' => 'local', 'currency' => 'USD'];
        }
        if ($settings->key === AiProviderKey::Mock || $settings->inputPricePerMillion === null || $settings->outputPricePerMillion === null) {
            return ['cost' => null, 'cost_source' => null, 'currency' => null];
        }

        $cost = ($inputTokens * (float) $settings->inputPricePerMillion + $outputTokens * (float) $settings->outputPricePerMillion) / 1_000_000;

        return ['cost' => number_format($cost, 6, '.', ''), 'cost_source' => 'estimate', 'currency' => 'USD'];
    }
}
