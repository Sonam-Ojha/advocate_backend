<?php

namespace App\Enums;

enum NoteVisibility: string
{
    /** Only the practice (advocates of the organization who can see the case). */
    case Private = 'private';
    /** Also shown to the case's clients in the client portal. */
    case Client = 'client';
}
