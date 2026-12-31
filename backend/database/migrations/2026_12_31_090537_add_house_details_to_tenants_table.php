<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array HOUSE_DETAIL_COLUMNS = [
        'cluster',
        'region',
        'wh_region',
        'code',
        'district',
        'email',
        'address',
        'lifting_date',
        'latitude',
        'longitude',
        'bts_id',
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('cluster')->nullable();
            $table->string('region')->nullable();
            $table->string('wh_region')->nullable();
            $table->string('code')->nullable();
            $table->string('district')->nullable();
            $table->string('email')->nullable();
            $table->text('address')->nullable();
            $table->date('lifting_date')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('bts_id')->nullable();
        });

        foreach (DB::table('tenants')->select(['id', 'data'])->orderBy('id')->cursor() as $tenant) {
            $data = $tenant->data === null
                ? []
                : json_decode((string) $tenant->data, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($data)) {
                throw new UnexpectedValueException("Tenant {$tenant->id} has invalid data JSON.");
            }
            $attributes = [];

            foreach (self::HOUSE_DETAIL_COLUMNS as $column) {
                if ($column === 'code') {
                    $legacyCode = $data['code'] ?? null;
                    $attributes['code'] = (is_string($legacyCode) || is_int($legacyCode))
                        && trim((string) $legacyCode) !== ''
                        ? trim((string) $legacyCode)
                        : 'LEGACY-'.strtoupper(substr(hash('sha256', (string) $tenant->id), 0, 16));

                    unset($data['code']);

                    continue;
                }

                if (array_key_exists($column, $data)) {
                    $attributes[$column] = $data[$column];
                    unset($data[$column]);
                }
            }

            DB::table('tenants')->where('id', $tenant->id)->update([
                ...$attributes,
                'data' => json_encode($data, JSON_THROW_ON_ERROR),
            ]);
        }

        Schema::table('tenants', function (Blueprint $table) {
            $table->string('code')->nullable(false)->change();
            $table->unique('code');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (DB::table('tenants')
            ->select(['id', 'data', ...self::HOUSE_DETAIL_COLUMNS])
            ->orderBy('id')
            ->cursor() as $tenant) {
            $data = $tenant->data === null
                ? []
                : json_decode((string) $tenant->data, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($data)) {
                throw new UnexpectedValueException("Tenant {$tenant->id} has invalid data JSON.");
            }

            foreach (self::HOUSE_DETAIL_COLUMNS as $column) {
                if ($tenant->{$column} !== null) {
                    $data[$column] = $tenant->{$column};
                }
            }

            DB::table('tenants')->where('id', $tenant->id)->update([
                'data' => json_encode($data, JSON_THROW_ON_ERROR),
            ]);
        }

        Schema::table('tenants', function (Blueprint $table) {
            $table->dropUnique(['code']);
            $table->dropColumn(self::HOUSE_DETAIL_COLUMNS);
        });
    }
};
