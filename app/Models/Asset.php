<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Asset extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'coin_symbol',
        'coin_name',
        'amount',
        'average_buy_price',
        'leverage',
        'margin_usdt',
        'borrowed_usdt',
    ];

    protected $attributes = [
        'amount' => '0.00000000',
        'average_buy_price' => '0.00000000',
        'leverage' => 1,
        'margin_usdt' => '0.00000000',
        'borrowed_usdt' => '0.00000000',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:8',
            'average_buy_price' => 'decimal:8',
            'leverage' => 'integer',
            'margin_usdt' => 'decimal:8',
            'borrowed_usdt' => 'decimal:8',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
