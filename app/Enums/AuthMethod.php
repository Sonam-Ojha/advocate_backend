<?php

namespace App\Enums;

enum AuthMethod: string
{
    /** Email and password. */
    case Password = 'password';
    /** Mobile number and one-time code. */
    case Otp = 'otp';
}
