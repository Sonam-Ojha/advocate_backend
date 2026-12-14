<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/** An Act and the sections invoked in a case (e.g. "Bharatiya Nyaya Sanhita, 2023" — "318, 316(2)"). */
#[Fillable(['act', 'sections', 'position'])]
#[Hidden(['id', 'case_id'])]
class CaseAct extends Model {}
