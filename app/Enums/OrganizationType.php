<?php

namespace App\Enums;

enum OrganizationType: string
{
    case IndividualPractice = 'individual_practice';
    case LawFirm = 'law_firm';
    case Chamber = 'chamber';
}
