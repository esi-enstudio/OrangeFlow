<?php

namespace App\Models;

use App\Enums\InvoiceStatus;
use App\Models\Concerns\BelongsToHouse;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

#[Fillable([
    'invoice_number',
    'house_id',
    'subscription_id',
    'subscription_order_id',
    'payment_id',
    'plan_id',
    'plan_price_id',
    'approved_by',
    'status',
    'currency',
    'subtotal',
    'discount',
    'tax',
    'total',
    'paid_amount',
    'billing_period_start',
    'billing_period_end',
    'payment_date',
    'transaction_id',
    'distributor_name',
    'house_snapshot',
    'plan_snapshot',
    'pricing_snapshot',
    'payment_method_snapshot',
    'issued_at',
])]
class Invoice extends Model
{
    use BelongsToHouse;

    private const array IMMUTABLE_FIELDS = [
        'invoice_number',
        'house_id',
        'subscription_id',
        'subscription_order_id',
        'payment_id',
        'plan_id',
        'plan_price_id',
        'approved_by',
        'status',
        'currency',
        'subtotal',
        'discount',
        'tax',
        'total',
        'paid_amount',
        'billing_period_start',
        'billing_period_end',
        'payment_date',
        'transaction_id',
        'distributor_name',
        'house_snapshot',
        'plan_snapshot',
        'pricing_snapshot',
        'payment_method_snapshot',
        'issued_at',
    ];

    protected $attributes = [
        'status' => 'issued',
        'currency' => 'BDT',
        'distributor_name' => 'OrangeFlow',
    ];

    protected function casts(): array
    {
        return [
            'status' => InvoiceStatus::class,
            'subtotal' => 'decimal:2',
            'discount' => 'decimal:2',
            'tax' => 'decimal:2',
            'total' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'billing_period_start' => 'date',
            'billing_period_end' => 'date',
            'payment_date' => 'date',
            'house_snapshot' => 'array',
            'plan_snapshot' => 'array',
            'pricing_snapshot' => 'array',
            'payment_method_snapshot' => 'array',
            'issued_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Issued invoices are immutable.');
        });

        static::deleting(function (): never {
            throw new LogicException('Issued invoices cannot be deleted.');
        });
    }

    public function house(): BelongsTo
    {
        return $this->belongsTo(House::class, 'house_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(SubscriptionOrder::class, 'subscription_order_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(PaymentSubmission::class, 'payment_id');
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
