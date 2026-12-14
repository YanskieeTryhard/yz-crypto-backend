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
        'amount',
        'price_at_transaction',
        'total_usdt',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:8',
            'price_at_transaction' => 'decimal:8',
            'total_usdt' => 'decimal:8',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
