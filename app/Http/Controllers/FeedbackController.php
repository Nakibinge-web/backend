<?php

namespace App\Http\Controllers;

use App\Models\Feedback;
use App\Services\AuditLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class FeedbackController extends Controller
{
    /**
     * Store a new feedback submission from a business owner.
     * Submitted reviews are private to the Developer Portal and are not listed back to tenants.
     */
    public function store(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        $user = $request->user();

        if (!$tenantId || !$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unable to identify authenticated owner account.',
            ], 403);
        }

        $payload = [
            'rating'   => $request->input('rating'),
            'category' => $request->filled('category') ? trim((string) $request->input('category')) : 'general',
            'comment'  => trim((string) $request->input('comment', '')),
        ];

        $validator = Validator::make($payload, [
            'rating'   => ['required', 'integer', 'min:' . Feedback::MIN_RATING, 'max:' . Feedback::MAX_RATING],
            'category' => ['nullable', 'string', Rule::in(Feedback::CATEGORIES)],
            'comment'  => ['required', 'string', 'min:3', 'max:2000'],
        ], [
            'rating.required'  => 'Please select a star rating between 1 and 5.',
            'rating.min'       => 'Star rating must be at least 1 star.',
            'rating.max'       => 'Star rating cannot exceed 5 stars.',
            'comment.required' => 'Please write a comment about your experience.',
            'comment.min'      => 'Comment must be at least 3 characters.',
            'comment.max'      => 'Comment must not exceed 2000 characters.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first() ?: 'Validation failed.',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();

        $feedback = Feedback::create([
            'tenant_id'     => $tenantId,
            'user_id'       => $user->id,
            'rating'        => (int) $validated['rating'],
            'category'      => $validated['category'] ?: 'general',
            'comment'       => $validated['comment'],
            'review_status' => 'new',
        ]);

        AuditLogService::log(
            'feedback.submitted',
            "Owner submitted {$feedback->rating}-star application feedback.",
            [
                'tenant_id'   => $tenantId,
                'actor_id'    => $user->id,
                'target_type' => Feedback::class,
                'target_id'   => $feedback->id,
                'properties'  => [
                    'rating'   => $feedback->rating,
                    'category' => $feedback->category,
                ],
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Thank you! Your feedback has been sent to our team for review.',
            'data'    => [
                'id'        => $feedback->id,
                'submitted' => true,
            ],
        ], 201);
    }

    private function resolveTenantId(Request $request): ?int
    {
        if (app()->has('current_tenant')) {
            $current = app('current_tenant');
            if ($current && $current->id) {
                return (int) $current->id;
            }
        }

        $user = $request->user();
        if ($user && $user->tenant_id) {
            return (int) $user->tenant_id;
        }

        return null;
    }
}
