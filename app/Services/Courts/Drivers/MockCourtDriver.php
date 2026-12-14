<?php

namespace App\Services\Courts\Drivers;

use App\Enums\CourtProviderKey;
use App\Services\Courts\CourtCaseData;
use App\Services\Courts\CourtDataDriver;
use App\Services\Courts\CourtProviderException;
use App\Services\Courts\CourtProviderSettings;
use App\Services\Courts\CourtSettings;
use App\Services\Courts\CourtTestResult;

/**
 * Development sandbox: made-up court data, the same for the same CNR, so the
 * refresh flow can be tried without any real service. Everything it returns
 * is stored with source "sandbox" and shown as test data. Refused in production.
 *
 * A CNR ending in 0000 is "not found" and one ending in 9999 fails, to try the error paths.
 */
class MockCourtDriver implements CourtDataDriver
{
    public function __construct(private readonly CourtSettings $settings) {}

    public function caseByCnr(CourtProviderSettings $settings, string $cnr): CourtCaseData
    {
        if (! CourtProviderKey::mockAllowed()) {
            throw new CourtProviderException(CourtProviderException::NOT_ALLOWED);
        }
        if (str_ends_with($cnr, '0000')) {
            throw new CourtProviderException(CourtProviderException::CASE_NOT_FOUND);
        }
        if (str_ends_with($cnr, '9999')) {
            throw new CourtProviderException(CourtProviderException::PROVIDER_ERROR);
        }

        $seed = (int) substr($cnr, -4);
        $today = $this->settings->today();
        $first = $today->subDays(120 + $seed % 60);
        $second = $today->subDays(45 + $seed % 20);
        $next = $today->addDays(7 + $seed % 21);
        $number = (100 + $seed % 900).'/'.$first->year;

        return new CourtCaseData(
            fields: [
                'court_status' => 'Pending (sandbox)',
                'stage' => 'Evidence (sandbox)',
                'filing_number' => 'SANDBOX-F/'.$number,
                'registration_number' => 'SANDBOX-R/'.$number,
                'court_and_judge' => 'Sandbox Court No. '.(1 + $seed % 9),
                'first_hearing_date' => $first->toDateString(),
                'next_hearing_date' => $next->toDateString(),
                'decision_date' => null,
                'disposal_nature' => null,
            ],
            hearings: [
                ['ref' => 'h1', 'date' => $first->toDateString(), 'title' => 'Appearance (sandbox)', 'details' => 'Sandbox entry: not real court data.', 'next_date' => $second->toDateString(), 'judge' => null],
                ['ref' => 'h2', 'date' => $second->toDateString(), 'title' => 'Evidence (sandbox)', 'details' => 'Sandbox entry: not real court data.', 'next_date' => $next->toDateString(), 'judge' => null],
            ],
            orders: [
                ['ref' => 'o1', 'date' => $second->toDateString(), 'title' => 'Order (sandbox)', 'details' => 'Sandbox entry: not a real order.', 'judge' => null, 'url' => null],
            ],
        );
    }

    public function test(CourtProviderSettings $settings): CourtTestResult
    {
        return CourtProviderKey::mockAllowed()
            ? new CourtTestResult(true)
            : new CourtTestResult(false, CourtProviderException::NOT_ALLOWED);
    }
}
