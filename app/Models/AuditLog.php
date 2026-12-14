<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;

class AuditLog extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id',
        'action',
        'description',
        'ip_address',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Record a user or system audit trail entry.
     */
    public static function record(?int $userId, string $action, string $description, ?Request $request = null): self
    {
        return self::create([
            'user_id' => $userId,
            'action' => strtoupper(trim($action)),
            'description' => $description,
            'ip_address' => $request?->ip(),
        ]);
    }
}
