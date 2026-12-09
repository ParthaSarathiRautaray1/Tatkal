<?php

namespace App\Models;

use Database\Factories\IdempotencyKeyFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;


class IdempotencyKey extends Model
{
    /** @use HasFactory<IdempotencyKeyFactory> */
    use HasFactory, Prunable;

    public const PROCESSING = 'PROCESSING';

    public const COMPLETED = 'COMPLETED';

    protected $fillable = [
        'user_id',
        'key',
        'request_hash',
        'status',
        'response_code',
        'response_body',
        'expires_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'response_code' => 'integer',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * Keys past their expiry are deleted by "php artisan model:prune" (scheduled daily).
     *
     * @return Builder<IdempotencyKey>
     */
    public function prunable(): Builder
    {
        return static::where('expires_at', '<', now());
    }
}
