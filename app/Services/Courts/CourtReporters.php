<?php

namespace App\Services\Courts;

use App\Enums\CourtReporterStatus;
use App\Enums\CourtReportingMode;
use App\Models\CourtReporter;
use App\Models\User;

/**
 * Who may report to the court room board (Phase 12). In "all" mode every
 * advocate may, unless a Super Admin blocked them; in "approved" mode only
 * advocates a Super Admin approved. Reading the board needs no approval.
 */
class CourtReporters
{
    public const ALLOWED = 'allowed';

    public const BLOCKED = 'blocked';

    public const APPROVAL_REQUIRED = 'approval_required';

    public function __construct(private readonly CourtSettings $settings) {}

    public function decision(User $user): ?CourtReporter
    {
        return CourtReporter::query()->where('user_id', $user->id)->first();
    }

    /** allowed | blocked | approval_required */
    public function state(User $user): string
    {
        $status = $this->decision($user)?->status;

        return match (true) {
            $status === CourtReporterStatus::Blocked => self::BLOCKED,
            $status === CourtReporterStatus::Approved => self::ALLOWED,
            $this->settings->reportingMode() === CourtReportingMode::Approved => self::APPROVAL_REQUIRED,
            default => self::ALLOWED,
        };
    }

    public function canReport(User $user): bool
    {
        return $this->state($user) === self::ALLOWED;
    }

    public function decide(User $user, CourtReporterStatus $status, ?string $reason, User $admin): CourtReporter
    {
        return CourtReporter::query()->updateOrCreate(['user_id' => $user->id], [
            'status' => $status,
            'reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
            'decided_by' => $admin->id,
        ]);
    }

    /** Back to the default of the reporting mode. */
    public function clear(User $user): void
    {
        CourtReporter::query()->where('user_id', $user->id)->delete();
    }
}
