<?php

namespace App\Http\Controllers\Developer;

use App\Http\Controllers\Controller;
use App\Models\Feedback;
use App\Services\AuditLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class DeveloperFeedbackController extends Controller
{
    /**
     * List all customer/owner feedback across tenants with filters, summary, and pagination.
     * GET /api/developer/feedback
     */
    public function index(Request $request): JsonResponse
    {
        if (!Schema::hasTable('feedbacks')) {
            return response()->json([
                'success'    => true,
                'data'       => [],
                'summary'    => self::emptySummary(),
                'pagination' => [
                    'current_page' => 1,
                    'per_page'     => 25,
                    'total'        => 0,
                    'last_page'    => 1,
                ],
            ]);
        }

        $query = Feedback::withoutGlobalScopes()
            ->with([
                'tenant:id,name,email,phone,subscription_plan,subscription_status',
                'user:id,name,email',
                'reviewer:id,name,email',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($request->filled('rating')) {
            $rating = (int) $request->input('rating');
            if ($rating >= Feedback::MIN_RATING && $rating <= Feedback::MAX_RATING) {
                $query->where('rating', $rating);
            }
        }

        if ($request->filled('category') && $request->input('category') !== 'all') {
            $category = trim((string) $request->input('category'));
            if (in_array($category, Feedback::CATEGORIES, true)) {
                $query->where('category', $category);
            }
        }

        if ($request->filled('review_status') && $request->input('review_status') !== 'all') {
            $status = strtolower(trim((string) $request->input('review_status')));
            if (in_array($status, Feedback::REVIEW_STATUSES, true)) {
                $query->where('review_status', $status);
            }
        }

        if ($request->filled('search')) {
            $term = trim((string) $request->input('search'));
            $query->where(function ($q) use ($term) {
                $q->where('comment', 'like', "%{$term}%")
                    ->orWhere('developer_notes', 'like', "%{$term}%")
                    ->orWhereHas('tenant', function ($tq) use ($term) {
                        $tq->where('name', 'like', "%{$term}%")
                            ->orWhere('email', 'like', "%{$term}%");
                    })
                    ->orWhereHas('user', function ($uq) use ($term) {
                        $uq->where('name', 'like', "%{$term}%")
                            ->orWhere('email', 'like', "%{$term}%");
                    });
            });
        }

        $perPage = min(max((int) $request->input('per_page', 25), 1), 100);
        $paginated = $query->paginate($perPage);

        return response()->json([
            'success'    => true,
            'data'       => $paginated->items(),
            'summary'    => self::buildPlatformSummary(),
            'pagination' => [
                'current_page' => $paginated->currentPage(),
                'per_page'     => $paginated->perPage(),
                'total'        => $paginated->total(),
                'last_page'    => $paginated->lastPage(),
            ],
        ]);
    }

    /**
     * Show full details of a single customer feedback submission.
     * GET /api/developer/feedback/{id}
     */
    public function show(int $id): JsonResponse
    {
        $feedback = Feedback::withoutGlobalScopes()
            ->with([
                'tenant:id,name,email,phone,subscription_plan,subscription_status',
                'user:id,name,email',
                'reviewer:id,name,email',
            ])
            ->find($id);

        if (!$feedback) {
            return response()->json([
                'success' => false,
                'message' => 'Feedback entry not found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data'    => $feedback,
        ]);
    }

    /**
     * Mark a feedback entry as new/reviewed/resolved and save developer review notes.
     * PATCH /api/developer/feedback/{id}/review
     */
    public function review(Request $request, int $id): JsonResponse
    {
        $feedback = Feedback::withoutGlobalScopes()->find($id);

        if (!$feedback) {
            return response()->json([
                'success' => false,
                'message' => 'Feedback entry not found.',
            ], 404);
        }

        $payload = [
            'review_status'   => strtolower(trim((string) $request->input('review_status', $feedback->review_status ?: 'reviewed'))),
            'developer_notes' => $request->has('developer_notes')
                ? trim((string) ($request->input('developer_notes') ?? ''))
                : $feedback->developer_notes,
        ];

        $validator = Validator::make($payload, [
            'review_status'   => ['required', 'string', Rule::in(Feedback::REVIEW_STATUSES)],
            'developer_notes' => ['nullable', 'string', 'max:2000'],
        ], [
            'review_status.in'    => 'Review status must be new, reviewed, or resolved.',
            'developer_notes.max' => 'Developer notes must not exceed 2000 characters.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first() ?: 'Validation failed.',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();
        $reviewer = $request->user();
        $previousStatus = $feedback->review_status ?: 'new';

        $feedback->review_status = $validated['review_status'];
        $feedback->developer_notes = ($validated['developer_notes'] ?? '') !== '' ? $validated['developer_notes'] : null;

        if ($validated['review_status'] === 'new') {
            $feedback->reviewed_by = null;
            $feedback->reviewed_at = null;
        } else {
            $feedback->reviewed_by = $reviewer?->id;
            $feedback->reviewed_at = now();
        }

        $feedback->save();
        $feedback->load([
            'tenant:id,name,email,phone,subscription_plan,subscription_status',
            'user:id,name,email',
            'reviewer:id,name,email',
        ]);

        AuditLogService::log(
            'developer.feedback.reviewed',
            "Developer marked feedback #{$feedback->id} as {$feedback->review_status} (was {$previousStatus}).",
            [
                'tenant_id'   => $feedback->tenant_id,
                'actor_id'    => $reviewer?->id,
                'target_type' => Feedback::class,
                'target_id'   => $feedback->id,
                'properties'  => [
                    'previous_status' => $previousStatus,
                    'review_status'   => $feedback->review_status,
                    'rating'          => $feedback->rating,
                ],
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Feedback review saved successfully.',
            'data'    => $feedback,
            'summary' => self::buildPlatformSummary(),
        ]);
    }

    /**
     * Permanently delete a feedback entry (developer-only).
     * DELETE /api/developer/feedback/{id}
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $feedback = Feedback::withoutGlobalScopes()->find($id);

        if (!$feedback) {
            return response()->json([
                'success' => false,
                'message' => 'Feedback entry not found.',
            ], 404);
        }

        $deletedId = $feedback->id;
        $tenantId = $feedback->tenant_id;
        $feedback->delete();

        AuditLogService::log(
            'developer.feedback.deleted',
            "Developer deleted feedback #{$deletedId}.",
            [
                'tenant_id'   => $tenantId,
                'actor_id'    => $request->user()?->id,
                'target_type' => Feedback::class,
                'target_id'   => $deletedId,
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Feedback deleted successfully.',
            'summary' => self::buildPlatformSummary(),
        ]);
    }

    /**
     * Aggregated feedback metrics & recent submissions for DeveloperDashboardController.
     */
    public static function getDashboardFeedbackStats(int $limit = 5): array
    {
        if (!Schema::hasTable('feedbacks')) {
            return [
                'summary'         => self::emptySummary(),
                'recent_feedback' => [],
            ];
        }

        $recent = Feedback::withoutGlobalScopes()
            ->with([
                'tenant:id,name,email,subscription_plan',
                'user:id,name,email',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        return [
            'summary'         => self::buildPlatformSummary(),
            'recent_feedback' => $recent,
        ];
    }

    public static function buildPlatformSummary(): array
    {
        if (!Schema::hasTable('feedbacks')) {
            return self::emptySummary();
        }

        $agg = Feedback::withoutGlobalScopes()
            ->selectRaw("
                COUNT(*) as total,
                AVG(rating) as average_rating,
                SUM(CASE WHEN review_status = 'new' OR review_status IS NULL THEN 1 ELSE 0 END) as unreviewed,
                SUM(CASE WHEN review_status = 'reviewed' THEN 1 ELSE 0 END) as reviewed,
                SUM(CASE WHEN review_status = 'resolved' THEN 1 ELSE 0 END) as resolved,
                SUM(CASE WHEN rating = 5 THEN 1 ELSE 0 END) as rating_5,
                SUM(CASE WHEN rating = 4 THEN 1 ELSE 0 END) as rating_4,
                SUM(CASE WHEN rating = 3 THEN 1 ELSE 0 END) as rating_3,
                SUM(CASE WHEN rating = 2 THEN 1 ELSE 0 END) as rating_2,
                SUM(CASE WHEN rating = 1 THEN 1 ELSE 0 END) as rating_1
            ")
            ->first();

        $r1 = (int) ($agg->rating_1 ?? 0);
        $r2 = (int) ($agg->rating_2 ?? 0);
        $r3 = (int) ($agg->rating_3 ?? 0);
        $r4 = (int) ($agg->rating_4 ?? 0);
        $r5 = (int) ($agg->rating_5 ?? 0);

        return [
            'total'          => (int) ($agg->total ?? 0),
            'average_rating' => $agg && $agg->average_rating !== null
                ? round((float) $agg->average_rating, 2)
                : 0.0,
            'unreviewed'     => (int) ($agg->unreviewed ?? 0),
            'reviewed'       => (int) ($agg->reviewed ?? 0),
            'resolved'       => (int) ($agg->resolved ?? 0),
            'five_star'      => $r5,
            'low_rating'     => $r1 + $r2,
            'distribution'   => [
                5 => $r5,
                4 => $r4,
                3 => $r3,
                2 => $r2,
                1 => $r1,
            ],
        ];
    }

    private static function emptySummary(): array
    {
        return [
            'total'          => 0,
            'average_rating' => 0.0,
            'unreviewed'     => 0,
            'reviewed'       => 0,
            'resolved'       => 0,
            'five_star'      => 0,
            'low_rating'     => 0,
            'distribution'   => [
                5 => 0,
                4 => 0,
                3 => 0,
                2 => 0,
                1 => 0,
            ],
        ];
    }
}
