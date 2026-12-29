<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Invoice extends Model
{
    protected $appends = [
        'shipping_amount',
    ];

    protected $fillable = [
        'user_id',
        'invoice_number',
        'order_number',
        'status',
        'total_amount',
        'tax_amount',
        'paid_amount',
        'items',
        'raw_data',
        'issued_at',
        'issued_email_attempted_at',
        'issued_email_sent_at',
        'due_at',
        'paid_at',
        'notes',
        'pdf_url',
        'stripe_checkout_session_id',
        'stripe_payment_intent_id',
    ];

    protected $casts = [
        'items' => 'array',
        'raw_data' => 'array',
        'issued_at' => 'datetime',
        'issued_email_attempted_at' => 'datetime',
        'issued_email_sent_at' => 'datetime',
        'due_at' => 'datetime',
        'paid_at' => 'datetime',
        'total_amount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'paid_amount' => 'decimal:2',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }


    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_number', 'order_number');
    }

    public function isOverdue(): bool
    {
        return $this->status === 'pending' && $this->due_at && $this->due_at->isPast();
    }

    public function isPaid(): bool
    {
        return $this->status === 'paid' && $this->paid_at;
    }

    public function getRemainingAmount(): float
    {
        return max(0, floatval($this->total_amount - $this->paid_amount));
    }

    public function isPayable(): bool
    {
        return in_array($this->status, ['pending', 'issued', 'overdue'], true)
            && $this->getRemainingAmount() > 0;
    }

    public function getShippingAmountAttribute(): float
    {
        $rawData = is_array($this->raw_data) ? $this->raw_data : [];
        $breakdown = $rawData['invoice_charge_breakdown'] ?? [];

        if (!is_array($breakdown)) {
            return 0.0;
        }

        return round((float) ($breakdown['shipping_amount'] ?? 0), 2);
    }
}
