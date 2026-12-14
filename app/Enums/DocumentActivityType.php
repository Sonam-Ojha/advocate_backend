<?php

namespace App\Enums;

/** Document activity log entries (structured; the apps phrase them in the reader's language). */
enum DocumentActivityType: string
{
    case Uploaded = 'uploaded';
    case Scanned = 'scanned';
    case VersionAdded = 'version_added';
    case VersionRestored = 'version_restored';
    case Renamed = 'renamed';
    case Updated = 'updated';
    case Moved = 'moved';
    case AccessChanged = 'access_changed';
    case Shared = 'shared';
    case Unshared = 'unshared';
    case Viewed = 'viewed';
    case Downloaded = 'downloaded';
    case Archived = 'archived';
    case Restored = 'restored';
    case OcrRequested = 'ocr_requested';
}
