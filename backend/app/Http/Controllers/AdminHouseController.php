<?php

namespace App\Http\Controllers;

use App\Exceptions\HouseImageProcessingException;
use App\Exceptions\HouseImageStorageException;
use App\Http\Requests\IndexHousesRequest;
use App\Http\Requests\StoreHouseRequest;
use App\Http\Requests\UpdateHouseRequest;
use App\Models\ActivityLog;
use App\Models\House;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\HouseImageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class AdminHouseController extends Controller
{
    public function __construct(
        private readonly AuditLogService $auditLog,
        private readonly HouseImageService $houseImages,
    ) {}

    public function index(IndexHousesRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $query = House::query()
            ->whereNull('archived_at')
            ->withCount(['members', 'roles']);

        $search = trim((string) ($validated['search'] ?? ''));
        if ($search !== '') {
            $like = '%'.$this->escapeLike(mb_strtolower($search)).'%';
            $query->where(function ($builder) use ($like): void {
                $builder->whereRaw("LOWER(name) LIKE ? ESCAPE '\\'", [$like])
                    ->orWhereRaw("LOWER(code) LIKE ? ESCAPE '\\'", [$like]);
            });
        }

        $status = $validated['status'] ?? 'all';
        if ($status === 'active') {
            $query->where('is_active', true);
        } elseif ($status === 'inactive') {
            $query->where('is_active', false);
        }

        foreach (['region', 'district', 'cluster'] as $field) {
            $value = trim((string) ($validated[$field] ?? ''));
            if ($value !== '') {
                $query->where($field, $value);
            }
        }

        $sortColumns = [
            'name' => 'name',
            'code' => 'code',
            'region' => 'region',
            'district' => 'district',
            'cluster' => 'cluster',
            'is_active' => 'is_active',
            'created_at' => 'created_at',
            'updated_at' => 'updated_at',
        ];
        $sortColumn = $sortColumns[$validated['sort'] ?? 'name'] ?? 'name';
        $direction = ($validated['direction'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        $perPage = (int) ($validated['per_page'] ?? 10);

        $houses = $query
            ->orderBy($sortColumn, $direction)
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();

        $activeCount = House::query()->whereNull('archived_at')->where('is_active', true)->count();
        $inactiveCount = House::query()->whereNull('archived_at')->where('is_active', false)->count();

        return response()->json([
            'houses' => $houses->getCollection()
                ->map(fn (House $house): array => $this->housePayload($house))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $houses->currentPage(),
                'per_page' => $houses->perPage(),
                'total' => $houses->total(),
                'last_page' => $houses->lastPage(),
                'from' => $houses->firstItem(),
                'to' => $houses->lastItem(),
            ],
            'counts' => [
                'total' => $activeCount + $inactiveCount,
                'active' => $activeCount,
                'inactive' => $inactiveCount,
            ],
            'filters' => [
                'regions' => $this->distinctHouseValues('region'),
                'districts' => $this->distinctHouseValues('district'),
                'clusters' => $this->distinctHouseValues('cluster'),
            ],
        ]);
    }

    public function options(): JsonResponse
    {
        $houses = House::query()
            ->whereNull('archived_at')
            ->orderBy('name')
            ->get()
            ->map(fn (House $house): array => [
                'id' => (string) $house->getKey(),
                'name' => $house->name,
                'code' => $house->code,
                'is_active' => $house->is_active,
            ])
            ->values();

        return response()->json(['houses' => $houses]);
    }

    public function store(StoreHouseRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $logoContents = $this->processHouseImage($request->file('logo'), 'logo');
        $bannerContents = $this->processHouseImage($request->file('banner'), 'banner');
        unset($validated['logo'], $validated['banner']);
        $storedPaths = [];

        try {
            $house = DB::transaction(function () use (
                $validated,
                $logoContents,
                $bannerContents,
                &$storedPaths,
                $request,
            ): House {
                $house = House::create($validated);

                if ($logoContents !== null) {
                    $house->logo_path = $this->houseImages->storeLogo($house, $logoContents);
                    $storedPaths[] = $house->logo_path;
                }

                if ($bannerContents !== null) {
                    $house->banner_path = $this->houseImages->storeBanner($house, $bannerContents);
                    $storedPaths[] = $house->banner_path;
                }

                if ($storedPaths !== []) {
                    $house->save();
                }

                $this->auditLog->record(
                    'house.created',
                    $house,
                    [],
                    $this->auditValues($house),
                    $request->user(),
                );

                return $house->refresh();
            });
        } catch (HouseImageStorageException) {
            $this->cleanupHouseImages($storedPaths);

            return response()->json([
                'message' => 'The House images could not be stored. Please try again later.',
            ], 500);
        } catch (Throwable $exception) {
            $this->cleanupHouseImages($storedPaths);

            throw $exception;
        }

        return response()->json(['house' => $this->housePayload($house)], 201);
    }

    public function show(House $house): JsonResponse
    {
        $house->loadCount(['members', 'roles']);

        return response()->json(['house' => $this->housePayload($house)]);
    }

    public function update(UpdateHouseRequest $request, House $house): JsonResponse
    {
        abort_if($house->archived_at !== null, 422, 'Archived Houses cannot be edited.');

        $validated = $request->validated();
        $reason = $validated['reason'] ?? null;
        $logoContents = $this->processHouseImage($request->file('logo'), 'logo');
        $bannerContents = $this->processHouseImage($request->file('banner'), 'banner');
        $removeLogo = (bool) ($validated['remove_logo'] ?? false);
        $removeBanner = (bool) ($validated['remove_banner'] ?? false);
        unset(
            $validated['reason'],
            $validated['logo'],
            $validated['banner'],
            $validated['remove_logo'],
            $validated['remove_banner'],
        );

        $oldImagePaths = [
            'logo' => $house->logo_path,
            'banner' => $house->banner_path,
        ];
        $storedPaths = [];

        try {
            $house = DB::transaction(function () use (
                $request,
                $house,
                $validated,
                $reason,
                $logoContents,
                $bannerContents,
                $removeLogo,
                $removeBanner,
                &$storedPaths,
            ): House {
                $oldValues = $this->auditValues($house);
                $house->fill($validated);

                if ($logoContents !== null) {
                    $house->logo_path = $this->houseImages->storeLogo($house, $logoContents);
                    $storedPaths[] = $house->logo_path;
                } elseif ($removeLogo) {
                    $house->logo_path = null;
                }

                if ($bannerContents !== null) {
                    $house->banner_path = $this->houseImages->storeBanner($house, $bannerContents);
                    $storedPaths[] = $house->banner_path;
                } elseif ($removeBanner) {
                    $house->banner_path = null;
                }

                $house->save();
                $house->refresh();
                $house->loadCount(['members', 'roles']);
                $newValues = $this->auditValues($house);

                $changedOld = [];
                $changedNew = [];
                foreach ($newValues as $key => $value) {
                    if ($oldValues[$key] !== $value) {
                        $changedOld[$key] = $oldValues[$key];
                        $changedNew[$key] = $value;
                    }
                }

                if ($changedNew !== []) {
                    $event = 'house.updated';
                    if (array_key_exists('is_active', $changedNew) && count($changedNew) === 1) {
                        $event = $changedNew['is_active'] ? 'house.activated' : 'house.deactivated';
                    }

                    $this->auditLog->record(
                        $event,
                        $house,
                        $changedOld,
                        $changedNew,
                        $request->user(),
                        $reason,
                    );
                }

                return $house;
            });
        } catch (HouseImageStorageException) {
            $this->cleanupHouseImages($storedPaths);

            return response()->json([
                'message' => 'The House images could not be stored. Please try again later.',
            ], 500);
        } catch (Throwable $exception) {
            $this->cleanupHouseImages($storedPaths);

            throw $exception;
        }

        foreach ($oldImagePaths as $asset => $oldPath) {
            $newPath = $asset === 'logo' ? $house->logo_path : $house->banner_path;
            if ($oldPath !== null && $oldPath !== $newPath) {
                $this->houseImages->delete($oldPath);
            }
        }

        return response()->json(['house' => $this->housePayload($house)]);
    }

    public function destroy(Request $request, House $house): Response|JsonResponse
    {
        abort_if($house->archived_at !== null, 422, 'This House is already archived.');

        $dependencies = $this->houseDependencies($house);
        if ($dependencies !== []) {
            $parts = [];
            foreach ($dependencies as $label => $count) {
                $parts[] = $count.' '.str_replace('_', ' ', (string) $label);
            }

            return response()->json([
                'message' => 'This House cannot be archived because it has dependent records: '.implode(', ', $parts).'. Remove or resolve them first.',
                'dependencies' => $dependencies,
            ], 422);
        }

        $house->is_active = false;
        $house->archived_at = now();
        $house->save();

        $this->auditLog->record(
            'house.archived',
            $house,
            ['is_active' => true, 'archived_at' => null],
            ['is_active' => false, 'archived_at' => $house->archived_at?->toIso8601String()],
            $request->user(),
        );

        return response()->noContent();
    }

    public function activity(House $house): JsonResponse
    {
        $activity = ActivityLog::query()
            ->where('auditable_type', (new House)->getMorphClass())
            ->where('auditable_id', (string) $house->getKey())
            ->with('user:id,name')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (ActivityLog $log): array => [
                'id' => $log->id,
                'event' => $log->event,
                'actor' => $log->user === null ? null : [
                    'id' => $log->user->id,
                    'name' => $log->user->name,
                ],
                'old_values' => $log->old_values ?? [],
                'new_values' => $log->new_values ?? [],
                'created_at' => $log->created_at?->toIso8601String(),
            ])
            ->values();

        return response()->json(['activity' => $activity]);
    }

    /**
     * @return array<string, int>
     */
    private function houseDependencies(House $house): array
    {
        $houseId = $house->getKey();
        $checks = [
            'members' => fn (): int => DB::table('house_user')
                ->where('house_id', $houseId)
                ->where('model_type', User::class)
                ->distinct('user_id')
                ->count('user_id'),
            'subscriptions' => fn (): int => DB::table('subscriptions')->where('house_id', $houseId)->count(),
            'subscription_orders' => fn (): int => DB::table('subscription_orders')->where('house_id', $houseId)->count(),
            'subscription_renewals' => fn (): int => DB::table('subscription_renewals')->where('house_id', $houseId)->count(),
            'subscription_plan_changes' => fn (): int => DB::table('subscription_plan_changes')->where('house_id', $houseId)->count(),
            'subscription_auto_renewals' => fn (): int => DB::table('subscription_auto_renewals')->where('house_id', $houseId)->count(),
            'payment_submissions' => fn (): int => DB::table('payment_submissions')->where('house_id', $houseId)->count(),
            'invoices' => fn (): int => DB::table('invoices')->where('house_id', $houseId)->count(),
            'gateway_checkouts' => fn (): int => DB::table('gateway_checkouts')->where('house_id', $houseId)->count(),
            'gateway_payment_tokens' => fn (): int => DB::table('gateway_payment_tokens')->where('house_id', $houseId)->count(),
            'notification_deliveries' => fn (): int => DB::table('notification_deliveries')->where('house_id', $houseId)->count(),
        ];

        $dependencies = [];
        foreach ($checks as $label => $check) {
            $count = $check();
            if ($count > 0) {
                $dependencies[$label] = $count;
            }
        }

        return $dependencies;
    }

    /**
     * @return list<string>
     */
    private function distinctHouseValues(string $column): array
    {
        return House::query()
            ->whereNull('archived_at')
            ->whereNotNull($column)
            ->where($column, '!=', '')
            ->distinct()
            ->orderBy($column)
            ->pluck($column)
            ->map(fn ($value): string => (string) $value)
            ->values()
            ->all();
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * @return array<string, mixed>
     */
    private function auditValues(House $house): array
    {
        return [
            'code' => $house->code,
            'name' => $house->name,
            'cluster' => $house->cluster,
            'region' => $house->region,
            'wh_region' => $house->wh_region,
            'district' => $house->district,
            'email' => $house->email,
            'address' => $house->address,
            'lifting_date' => $house->lifting_date?->toDateString(),
            'latitude' => $house->latitude === null ? null : (string) $house->latitude,
            'longitude' => $house->longitude === null ? null : (string) $house->longitude,
            'bts_id' => $house->bts_id,
            'has_logo' => $house->logo_path !== null,
            'has_banner' => $house->banner_path !== null,
            'is_active' => (bool) $house->is_active,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function housePayload(House $house): array
    {
        return [
            'id' => (string) $house->getKey(),
            'cluster' => $house->cluster,
            'region' => $house->region,
            'wh_region' => $house->wh_region,
            'code' => $house->code,
            'name' => $house->name,
            'district' => $house->district,
            'email' => $house->email,
            'address' => $house->address,
            'lifting_date' => $house->lifting_date?->toDateString(),
            'latitude' => $house->latitude,
            'longitude' => $house->longitude,
            'bts_id' => $house->bts_id,
            'logo_url' => $this->houseImages->url($house->logo_path),
            'banner_url' => $this->houseImages->url($house->banner_path),
            'is_active' => $house->is_active,
            'members_count' => (int) ($house->members_count ?? 0),
            'roles_count' => (int) ($house->roles_count ?? 0),
            'created_at' => $house->created_at?->toIso8601String(),
            'updated_at' => $house->updated_at?->toIso8601String(),
        ];
    }

    private function processHouseImage(?UploadedFile $file, string $field): ?string
    {
        if ($file === null) {
            return null;
        }

        try {
            return match ($field) {
                'logo' => $this->houseImages->processLogo($file),
                'banner' => $this->houseImages->processBanner($file),
            };
        } catch (HouseImageProcessingException) {
            throw ValidationException::withMessages([
                $field => ['The uploaded image could not be processed. Please try another image.'],
            ]);
        }
    }

    /**
     * @param  list<string>  $paths
     */
    private function cleanupHouseImages(array $paths): void
    {
        foreach ($paths as $path) {
            $this->houseImages->delete($path);
        }
    }
}
