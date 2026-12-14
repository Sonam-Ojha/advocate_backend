<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One person's vote on a feature board item (Phase 18, D7); unique per item and person. */
class FeatureVote extends Model
{
    protected $fillable = ['feature_request_id', 'user_id'];

    protected $hidden = ['id', 'feature_request_id', 'user_id'];

    /** @return BelongsTo<FeatureRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(FeatureRequest::class, 'feature_request_id');
    }
}
