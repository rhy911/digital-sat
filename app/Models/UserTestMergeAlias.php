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
        return (bool) ($this->guest_trial_expires_at?->isPast() || $this->guest_trial_absolute_expires_at?->isPast());
    }

    /**
     * @return array<string, mixed>|null
     */
    public function receiptFor(int $moduleId, bool $fallbackTerminal = false): ?array
    {
        $receipts = (array) $this->receipts;
        if ($moduleId > 0 && isset($receipts[$moduleId]) && is_array($receipts[$moduleId])) {
            return $receipts[$moduleId];
        }

        if ($fallbackTerminal) {
            $terminalId = (int) $this->terminal_module_id;
            if ($terminalId > 0 && isset($receipts[$terminalId]) && is_array($receipts[$terminalId])) {
                return $receipts[$terminalId];
            }
            if (! empty($receipts)) {
                $first = reset($receipts);

                return is_array($first) ? $first : null;
            }
        }

        return null;
    }

    public function canBeViewedBy(?User $user, bool $allowExamTeacher = false): bool
    {
        if (! $user) {
            return false;
        }

        if ((int) $user->id === (int) $this->user_id || $user->role === 'admin') {
            return true;
        }

        if ($allowExamTeacher && $user->role === 'teacher' && $this->exam_session_id) {
            return $this->examSession()->where('teacher_id', $user->id)->exists();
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
