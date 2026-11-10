<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $source_user_test_id
 * @property string $source_ulid
 * @property int $user_id
 * @property int $destination_user_test_id
 * @property int $terminal_module_id
 * @property array<string|int, mixed> $receipts
 * @property ?int $exam_session_id
 * @property ?CarbonInterface $guest_trial_expires_at
 * @property ?CarbonInterface $guest_trial_absolute_expires_at
 * @property ?CarbonInterface $created_at
 * @property ?CarbonInterface $updated_at
 * @property-read User $user
 * @property-read UserTest $destinationAttempt
 * @property-read ?ExamSession $examSession
 */
class UserTestMergeAlias extends Model
{
    protected $table = 'user_test_merge_aliases';

    protected $fillable = [
        'source_user_test_id',
        'source_ulid',
        'user_id',
        'destination_user_test_id',
        'terminal_module_id',
        'receipts',
        'exam_session_id',
        'guest_trial_expires_at',
        'guest_trial_absolute_expires_at',
    ];

    protected function casts(): array
    {
        return [
            'source_user_test_id' => 'integer',
            'user_id' => 'integer',
            'destination_user_test_id' => 'integer',
            'terminal_module_id' => 'integer',
            'receipts' => 'array',
            'exam_session_id' => 'integer',
            'guest_trial_expires_at' => 'datetime',
            'guest_trial_absolute_expires_at' => 'datetime',
        ];
    }

    public function isGuestTrialExpired(): bool
    {
        if ($this->guest_trial_expires_at && $this->guest_trial_expires_at->isPast()) {
            return true;
        }

        if ($this->guest_trial_absolute_expires_at && $this->guest_trial_absolute_expires_at->isPast()) {
            return true;
        }

        return false;
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<UserTest, $this> */
    public function destinationAttempt(): BelongsTo
    {
        return $this->belongsTo(UserTest::class, 'destination_user_test_id');
    }

    /** @return BelongsTo<ExamSession, $this> */
    public function examSession(): BelongsTo
    {
        return $this->belongsTo(ExamSession::class, 'exam_session_id');
    }
}
