<?php

namespace App\Services;

use App\Models\Feature;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class FeatureService
{
    public function __construct(private readonly AuditLogService $auditLog) {}

    /**
     * @param  array{name: string, slug: string, description?: string|null, sort_order?: int, is_active?: bool}  $data
     */
    public function create(array $data, ?User $actor = null): Feature
    {
        return DB::transaction(function () use ($data, $actor): Feature {
            $feature = Feature::create([
                'name' => $data['name'],
                'slug' => $data['slug'],
                'description' => $data['description'] ?? null,
                'sort_order' => $data['sort_order'] ?? 0,
                'is_active' => $data['is_active'] ?? true,
            ]);

            $this->auditLog->record(
                'feature.created',
                $feature,
                [],
                $this->snapshot($feature),
                $actor,
            );

            return $feature;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(Feature $feature): array
    {
        return [
            'name' => $feature->name,
            'slug' => $feature->slug,
            'description' => $feature->description,
            'sort_order' => $feature->sort_order,
            'is_active' => $feature->is_active,
        ];
    }
}
