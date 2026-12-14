<?php

namespace App\Enums;

/** Advocate-only triage flag; never shown to clients. */
enum CasePriority: string
{
    case Low = 'low';
    case Normal = 'normal';
    case High = 'high';
    case Urgent = 'urgent';
}
