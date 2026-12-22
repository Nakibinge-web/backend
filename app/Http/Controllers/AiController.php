<?php

namespace App\Http\Controllers;

use App\Models\Chat;
use App\Models\User;
use App\Services\Ai\AiManager;
use App\Services\Ai\AiProviderException;
use App\Services\Ai\PromptInjectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class AiController extends Controller
{
    public function __construct(private AiManager $ai)
    {
    }

    /**
     * Resolve the authenticated user alongside their bound tenant ID for strict tenant isolation.
     *
     * @return array{0: User, 1: int}|null
     */
    private function resolveTenantUser(): ?array
    {
        $user = Auth::user();
        if (!$user || !$user->tenant_id) {
            return null;
        }

        $tenantId = app()->has('current_tenant')
            ? (int) app('current_tenant')->id
            : (int) $user->tenant_id;

        if ((int) $user->tenant_id !== $tenantId) {
            return null;
        }

        return [$user, $tenantId];
    }

    /**
     * GET /api/ai/status
     * Return active AI provider, configured provider availability (booleans only), and failover settings.
     */
    public function status(): JsonResponse
    {
        $tenant = Auth::user()?->tenant;

        return response()->json([
            'success' => true,
            'data'    => $this->ai->getStatus($tenant),
        ]);
    }

    /**
     * PUT /api/ai/provider
     * Switch active provider between 'mistral', 'gemini', or 'auto' (.env default) for the tenant.
     * Restricted to business owners who also hold the developer role.
     */
    public function updateProvider(Request $request): JsonResponse
    {
        $user = Auth::user();
        if (!$user || !$user->hasRole('owner') || !$user->hasRole('developer')) {
            return response()->json([
                'success' => false,
                'message' => 'Only business owners with developer privileges can switch AI providers.',
            ], 403);
        }

        $validated = $request->validate([
            'provider' => 'required|in:mistral,gemini,auto',
        ]);

        $tenant = $user->tenant;
        if (!$tenant) {
            return response()->json([
                'success' => false,
                'message' => 'Business tenant not found.',
            ], 404);
        }

        $value = $validated['provider'] === 'auto' ? null : $validated['provider'];
        $tenant->update(['ai_provider' => $value]);
        $tenant->refresh();

        $status = $this->ai->getStatus($tenant);

        return response()->json([
            'success' => true,
            'message' => "AI Assistant switched to {$status['active_label']}.",
            'data'    => $status,
        ]);
    }

    /**
     * GET /api/ai/chats
     * Return previous AI chat messages belonging strictly to the authenticated user & tenant.
     */
    public function history(): JsonResponse
    {
        $resolved = $this->resolveTenantUser();
        if (!$resolved) {
            return response()->json([
                'success' => false,
                'message' => 'Tenant not identified.',
            ], 403);
        }

        [$user, $tenantId] = $resolved;

        $chats = Chat::query()
            ->where('tenant_id', $tenantId)
            ->where('user_id', $user->id)
            ->orderBy('id', 'asc')
            ->get([
                'id',
                'tenant_id',
                'user_id',
                'role',
                'message',
                'provider',
                'provider_label',
                'model',
                'failover_used',
                'created_at',
            ]);

        return response()->json([
            'success' => true,
            'data'    => $chats,
        ]);
    }

    /**
     * DELETE /api/ai/chats
     * Clear AI chat history belonging strictly to the authenticated user & tenant.
     */
    public function clearHistory(): JsonResponse
    {
        $resolved = $this->resolveTenantUser();
        if (!$resolved) {
            return response()->json([
                'success' => false,
                'message' => 'Tenant not identified.',
            ], 403);
        }

        [$user, $tenantId] = $resolved;

        $deleted = Chat::query()
            ->where('tenant_id', $tenantId)
            ->where('user_id', $user->id)
            ->delete();

        return response()->json([
            'success' => true,
            'deleted' => $deleted,
            'message' => 'Chat history cleared.',
        ]);
    }

    /**
     * POST /api/ai/chat
     * Accepts { question: string }, persists the user prompt and AI answer in chats scoped
     * strictly to the tenant & user, and returns the generated response.
     */
    public function chat(Request $request): JsonResponse
    {
        $request->validate(['question' => 'required|string|max:1000']);

        $resolved = $this->resolveTenantUser();
        if (!$resolved) {
            return response()->json([
                'success' => false,
                'message' => 'Tenant not identified.',
            ], 403);
        }

        [$user, $tenantId] = $resolved;
        $question = trim((string) $request->question);

        if ($question === '') {
            return response()->json([
                'success' => false,
                'message' => 'The question field is required.',
            ], 422);
        }

        try {
            $result = $this->ai->chat($user, $question);

            [$userChat, $assistantChat] = DB::transaction(function () use ($tenantId, $user, $question, $result) {
                $u = Chat::create([
                    'tenant_id' => $tenantId,
                    'user_id'   => $user->id,
                    'role'      => 'user',
                    'message'   => $question,
                ]);

                $a = Chat::create([
                    'tenant_id'      => $tenantId,
                    'user_id'        => $user->id,
                    'role'           => 'assistant',
                    'message'        => $result['answer'],
                    'provider'       => $result['provider'] ?? null,
                    'provider_label' => $result['provider_label'] ?? null,
                    'model'          => $result['model'] ?? null,
                    'failover_used'  => (bool) ($result['failover_used'] ?? false),
                ]);

                return [$u, $a];
            });

            return response()->json([
                'success'           => true,
                'answer'            => $result['answer'],
                'provider'          => $result['provider'],
                'provider_label'    => $result['provider_label'],
                'model'             => $result['model'],
                'failover_used'     => $result['failover_used'],
                'primary_provider'  => $result['primary_provider'],
                'user_message'      => $userChat,
                'assistant_message' => $assistantChat,
            ]);
        } catch (PromptInjectionException $e) {
            return response()->json([
                'success'          => false,
                'security_blocked' => true,
                'rule'             => $e->rule,
                'message'          => $e->getMessage(),
            ], 422);
        } catch (AiProviderException $e) {
            $status = ($e->httpStatus >= 400 && $e->httpStatus < 600) ? $e->httpStatus : 502;
            $msg = $status === 429
                ? 'The AI service is temporarily rate-limited or quota-exhausted. Please switch providers or try again in a moment.'
                : $e->getMessage();

            return response()->json([
                'success'  => false,
                'provider' => $e->provider,
                'message'  => $msg,
            ], $status);
        }
    }
}
