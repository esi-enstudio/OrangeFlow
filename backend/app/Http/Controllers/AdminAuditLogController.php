<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminAuditLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'event' => ['nullable', 'string', 'max:100'],
            'house_id' => ['nullable', 'string', Rule::exists('tenants', 'id')],
            'actor_id' => ['nullable', 'integer', 'exists:users,id'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = ActivityLog::query()->with('user:id,name');
        $search = trim((string) ($validated['search'] ?? ''));
        if ($search !== '') {
            $query->where(function ($builder) use ($search): void {
                $builder->whereRaw('LOWER(event) LIKE ?', ['%'.mb_strtolower($search).'%'])
                    ->orWhereRaw('LOWER(COALESCE(reason, \'\')) LIKE ?', ['%'.mb_strtolower($search).'%']);
            });
        }
        foreach (['event', 'house_id', 'actor_id'] as $field) {
            if (! empty($validated[$field])) {
                $column = $field === 'actor_id' ? 'user_id' : $field;
                $query->where($column, $validated[$field]);
            }
        }

        $logs = $query->orderByDesc('id')
            ->paginate((int) ($validated['per_page'] ?? 25))
            ->withQueryString();

        return response()->json([
            'logs' => $logs->getCollection()
                ->map(fn (ActivityLog $log): array => [
                    'id' => $log->id,
                    'event' => $log->event,
                    'actor' => $log->user === null ? null : [
                        'id' => $log->user->id,
                        'name' => $log->user->name,
                    ],
                    'house_id' => $log->house_id,
                    'reason' => $log->reason,
                    'target_type' => $log->auditable_type,
                    'target_id' => $log->auditable_id,
                    'old_values' => $log->old_values ?? [],
                    'new_values' => $log->new_values ?? [],
                    'ip_address' => $log->ip_address,
                    'created_at' => $log->created_at?->toIso8601String(),
                ])
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $logs->currentPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
                'last_page' => $logs->lastPage(),
                'from' => $logs->firstItem(),
                'to' => $logs->lastItem(),
            ],
        ]);
    }
}
