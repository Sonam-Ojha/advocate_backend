<?php

namespace App\Services\Courts\Drivers;

use App\Services\Courts\CourtCaseData;
use App\Services\Courts\CourtDataDriver;
use App\Services\Courts\CourtProviderException;
use App\Services\Courts\CourtProviderSettings;
use App\Services\Courts\CourtTestResult;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Connector for a court data API the owner has been given access to
 * (contract in docs/COURT_TRACKER.md):
 *
 *   GET {base_url}/health          → 2xx when the key is accepted
 *   GET {base_url}/cases/{cnr}     → the JSON document read by map()
 *
 * with `Authorization: Bearer <key>`. It has never been pointed at a real
 * service: an official API (for example NAPIX eCourts) will need its own
 * mapping here, or its own driver, once the owner has access and its terms.
 */
class AuthorizedApiDriver implements CourtDataDriver
{
    public function caseByCnr(CourtProviderSettings $settings, string $cnr): CourtCaseData
    {
        $response = $this->get($settings, '/cases/'.rawurlencode($cnr));
        $body = $response->json();
        if (! is_array($body)) {
            throw new CourtProviderException(CourtProviderException::BAD_RESPONSE);
        }

        return $this->map($body);
    }

    public function test(CourtProviderSettings $settings): CourtTestResult
    {
        try {
            $this->get($settings, '/health');

            return new CourtTestResult(true);
        } catch (CourtProviderException $e) {
            return new CourtTestResult(false, $e->errorCode);
        }
    }

    private function get(CourtProviderSettings $settings, string $path): Response
    {
        if (! $settings->isConfigured()) {
            throw new CourtProviderException(CourtProviderException::NOT_CONFIGURED);
        }

        try {
            $response = $this->client($settings)->get(rtrim((string) $settings->baseUrl, '/').$path);
        } catch (ConnectionException $e) {
            throw new CourtProviderException(str_contains(strtolower($e->getMessage()), 'timed out')
                ? CourtProviderException::TIMEOUT
                : CourtProviderException::UNREACHABLE);
        } catch (Throwable) {
            throw new CourtProviderException(CourtProviderException::UNREACHABLE);
        }

        if ($response->successful()) {
            return $response;
        }

        throw new CourtProviderException(match (true) {
            $response->status() === 404 => CourtProviderException::CASE_NOT_FOUND,
            in_array($response->status(), [401, 403], true) => CourtProviderException::UNAUTHORIZED,
            $response->status() === 429 => CourtProviderException::RATE_LIMITED,
            default => CourtProviderException::PROVIDER_ERROR,
        });
    }

    private function client(CourtProviderSettings $settings): PendingRequest
    {
        return Http::acceptJson()
            ->withToken((string) $settings->apiKey)
            ->timeout($settings->timeoutSeconds)
            ->connectTimeout(min(10, $settings->timeoutSeconds))
            ->withoutRedirecting();
    }

    /** @param  array<string, mixed>  $body */
    private function map(array $body): CourtCaseData
    {
        $court = $this->text($body['court'] ?? null, 200);
        $judge = $this->text($body['judge'] ?? null, 150);

        $hearings = [];
        foreach ($this->rows($body['hearings'] ?? null) as $index => $row) {
            $date = $this->date($row['date'] ?? null);
            if ($date === null) {
                continue;
            }
            $hearings[] = [
                'ref' => $this->text($row['id'] ?? null, 100) ?? "h:{$date}:{$index}",
                'date' => $date,
                'title' => $this->text($row['purpose'] ?? null, 300),
                'details' => $this->text($row['business'] ?? null, 5000),
                'next_date' => $this->date($row['next_date'] ?? null),
                'judge' => $this->text($row['judge'] ?? null, 150),
            ];
        }

        $orders = [];
        foreach ($this->rows($body['orders'] ?? null) as $index => $row) {
            $date = $this->date($row['date'] ?? null);
            if ($date === null) {
                continue;
            }
            $url = $this->text($row['url'] ?? null, 500);
            $orders[] = [
                'ref' => $this->text($row['id'] ?? null, 100) ?? "o:{$date}:{$index}",
                'date' => $date,
                'title' => $this->text($row['title'] ?? null, 300),
                'details' => $this->text($row['summary'] ?? null, 5000),
                'judge' => $this->text($row['judge'] ?? null, 150),
                'url' => $url !== null && str_starts_with($url, 'https://') ? $url : null,
            ];
        }

        return new CourtCaseData(
            fields: [
                'court_status' => $this->text($body['status'] ?? null, 150),
                'stage' => $this->text($body['stage'] ?? null, 200),
                'filing_number' => $this->text($body['filing_number'] ?? null, 100),
                'registration_number' => $this->text($body['registration_number'] ?? null, 100),
                'court_and_judge' => $this->text(implode(' · ', array_filter([$court, $judge])), 250),
                'first_hearing_date' => $this->date($body['first_hearing_date'] ?? null),
                'next_hearing_date' => $this->date($body['next_hearing_date'] ?? null),
                'decision_date' => $this->date($body['decision_date'] ?? null),
                'disposal_nature' => $this->text($body['disposal_nature'] ?? null, 200),
            ],
            hearings: $hearings,
            orders: $orders,
        );
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(mixed $value): array
    {
        return is_array($value) ? array_slice(array_values(array_filter($value, 'is_array')), 0, 500) : [];
    }

    private function text(mixed $value, int $max): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        $text = trim(strip_tags((string) $value));

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    private function date(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);
        } catch (Throwable) {
            return null;
        }

        return $date && $date->format('Y-m-d') === $value ? $value : null;
    }
}
