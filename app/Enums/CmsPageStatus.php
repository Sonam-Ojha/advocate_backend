<?php

namespace App\Enums;

/**
 * State of one CMS page version (Phase 16, D10): at most one draft and one published version per page; publishing archives
 * the previous published version, discarding archives the draft. Versions are never deleted.
 */
enum CmsPageStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Archived = 'archived';
}
