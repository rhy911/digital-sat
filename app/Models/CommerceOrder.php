<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommerceOrder extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['snapshot' => 'array', 'fulfilled_at' => 'datetime'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function kindLabel(string $kind): string
    {
        return match ($kind) {
            'lifetime' => 'Lifetime access',
            'attempt' => 'One full test attempt',
            'plan' => 'Monthly practice plan',
            default => 'Token top-up',
        };
    }
}
