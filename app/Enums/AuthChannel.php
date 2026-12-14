<?php

namespace App\Enums;

enum AuthChannel: string
{
    /** Website (cookie session). */
    case Web = 'web';
    /** Mobile app (bearer token). */
    case App = 'app';
}
