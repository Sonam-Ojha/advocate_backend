<?php

namespace App\Enums;

/** How a document version was created. */
enum DocumentSource: string
{
    case Upload = 'upload';
    /** Pages captured or chosen in the apps, cropped and combined by the API. */
    case Scan = 'scan';
    /** A copy of an earlier version made current again. */
    case Restore = 'restore';
}
