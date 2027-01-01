<?php

namespace App\Models;

use App\Models\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Feedback extends Model
{
    use HasFactory, BelongsToTenant;

    protected $table = 'feedbacks';

    public const MIN_RATING = 1;
    public const MAX_RATING = 5;

    public const CATEGORIES = [
        'general',
        'feature_request',
        'usability',
        'performance',
        'bug_report',
        'support',
    ];

    public const REVIEW_STATUSES = [
        'new',
        'reviewed',
        'resolved',
    ];

    protected $fillable = [
        'tenant_id',
        'user_id',
        'rating',
        'category',
        'comment',
        'review_status',
        'developer_notes',
        'reviewed_by',
        'reviewed_at',
    ];

    protected $casts = [
        'tenant_id'   => 'integer',
        'user_id'     => 'integer',
        'rating'      => 'integer',
        'reviewed_by' => 'integer',
        'reviewed_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
