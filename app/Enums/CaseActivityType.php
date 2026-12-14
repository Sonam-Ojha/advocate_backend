<?php

namespace App\Enums;

/**
 * Case timeline entries. The API stores the type and structured properties;
 * the apps render the sentence in the reader's language.
 */
enum CaseActivityType: string
{
    case Created = 'case_created';
    case Updated = 'case_updated';
    case StatusChanged = 'status_changed';
    case PriorityChanged = 'priority_changed';
    case HearingDateChanged = 'hearing_date_changed';
    case ClientLinked = 'client_linked';
    case ClientUnlinked = 'client_unlinked';
    case NoteShared = 'note_shared';
    case Archived = 'case_archived';
    case Restored = 'case_restored';
    /** Phase 06: a document was added to the case (advocates only). */
    case DocumentAdded = 'document_added';
    /** Phase 06: a document was shared with the case's clients. */
    case DocumentShared = 'document_shared';
    /** Phase 07: a hearing was added to the case. */
    case HearingScheduled = 'hearing_scheduled';
    /** Phase 07: a hearing outcome was recorded (held). */
    case HearingHeld = 'hearing_held';
    /** Phase 07: a hearing was adjourned (properties: date, next_date, reason). */
    case HearingAdjourned = 'hearing_adjourned';
    /** Phase 07: a scheduled hearing was cancelled. */
    case HearingCancelled = 'hearing_cancelled';
    /** Phase 12: the court record of the case was updated by hand or from a court data provider (advocates only). */
    case CourtRecordUpdated = 'court_record_updated';
    /** Phase 13: the case was referred to another advocate (advocates only). */
    case Referred = 'case_referred';
    /** Phase 13: a fee was issued for the case or a payment recorded (advocates only). */
    case FeeRecorded = 'fee_recorded';
    /** Typed by the advocate (title, description, date). */
    case Event = 'event';

    /** Whether clients see entries of this type by default. */
    public function clientVisibleByDefault(): bool
    {
        return match ($this) {
            self::Created, self::StatusChanged, self::HearingDateChanged, self::NoteShared, self::DocumentShared,
            self::HearingScheduled, self::HearingHeld, self::HearingAdjourned, self::HearingCancelled => true,
            default => false,
        };
    }
}
