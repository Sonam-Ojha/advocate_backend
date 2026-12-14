<?php

namespace App\Enums;

/** Which party the advocate's client(s) are in the matter. */
enum ClientSide: string
{
    case Petitioner = 'petitioner';
    case Respondent = 'respondent';
    case Other = 'other';
}
