<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Transaction extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'coin_symbol',
        'type',
        'leverage',
        'amount',
        'price_at_transaction',
        'total_usdt',
        'margin_usdt',
    ];

    protected $attributes = [
        'leverage' => 1,
        'margin_usdt' => '0.00000000',
    ];

    protected function casts(): array
    {
        return [
            'leverage' => 'integer',
            'amount' => 'decimal:8',
            'price_at_transaction' => 'decimal:8',
            'total_usdt' => 'decimal:8',
            'margin_usdt' => 'decimal:8',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
