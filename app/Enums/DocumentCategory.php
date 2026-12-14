<?php

namespace App\Enums;

/** Document categories for Indian litigation practice (the apps translate the labels). */
enum DocumentCategory: string
{
    case Pleading = 'pleading';
    case Petition = 'petition';
    case Affidavit = 'affidavit';
    case Vakalatnama = 'vakalatnama';
    case Evidence = 'evidence';
    case Order = 'order';
    case Judgment = 'judgment';
    case Notice = 'notice';
    case Agreement = 'agreement';
    case Correspondence = 'correspondence';
    case Identity = 'identity';
    case Receipt = 'receipt';
    case Other = 'other';
}
