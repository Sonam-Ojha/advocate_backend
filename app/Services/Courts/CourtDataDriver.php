<?php

namespace App\Services\Courts;

/**
 * A court data provider (Phase 12, contract in docs/COURT_TRACKER.md).
 * A driver talks only to a service the owner is authorized to use: it never
 * scrapes a court website and never works around a CAPTCHA. It throws only
 * CourtProviderException with a stable code.
 *
 * A new provider is a class here, a case in CourtProviderKey and an entry in
 * CourtProviders::DRIVERS, with its keys in .env or the Super Admin's settings.
 */
interface CourtDataDriver
{
    /**
     * The court record of one case, by CNR number.
     *
     * @throws CourtProviderException
     */
    public function caseByCnr(CourtProviderSettings $settings, string $cnr): CourtCaseData;

    /** Checks that the provider can be reached with these settings. Never throws. */
    public function test(CourtProviderSettings $settings): CourtTestResult;
}
