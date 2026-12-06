<?php

namespace App\Models;

use App\Models\Concerns\HasCommunityAuthor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class ForumThread extends Model
{
    use HasCommunityAuthor;

    public const CATEGORIES = ['Math', 'Reading & Writing', 'General', 'Off-topic'];

    public const SORTS = ['activity', 'newest', 'unanswered', 'solved'];

    public const REPLIES_PER_PAGE = 20;

    protected $fillable = [
        'user_id',
        'title',
        'body',
        'category',
        'accepted_reply_id',
        'is_pinned',
        'is_locked',
        'last_activity_at',
    ];

    protected function casts(): array
    {
        return [
            'is_pinned' => 'boolean',
            'is_locked' => 'boolean',
            'last_activity_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (ForumThread $thread) {
            $thread->ulid ??= (string) Str::ulid();
            $thread->last_activity_at ??= now();
        });
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** @return HasMany<ForumReply, $this> */
    public function replies(): HasMany
    {
        return $this->hasMany(ForumReply::class, 'thread_id');
    }

    /**
     * Alias for Laravel's implicit scoped route binding on {forumReply:ulid}.
     *
     * @return HasMany<ForumReply, $this>
     */
    public function forumReplies(): HasMany
    {
        return $this->replies();
    }

    /** @return BelongsTo<ForumReply, $this> */
    public function acceptedReply(): BelongsTo
    {
        return $this->belongsTo(ForumReply::class, 'accepted_reply_id');
    }

    /** @return HasMany<ForumReply, $this> */
    public function instructorReplies(): HasMany
    {
        return $this->hasMany(ForumReply::class, 'thread_id')
            ->whereHas('user', fn ($q) => $q->whereNull('users.deleted_at')->where(function ($sub) {
                $sub->where('role', 'admin')
                    ->orWhere(fn ($teacher) => $teacher->where('role', 'teacher')->where('teacher_approval_status', 'approved'));
            }));
    }

    public function summaryExcerpt(int $limit = 160): string
    {
        $text = preg_replace('/\s+/', ' ', strip_tags((string) $this->body)) ?? '';

        return Str::limit(trim($text), $limit);
    }

    public function replyUrl(ForumReply $reply): string
    {
        $position = $this->replies()
            ->where(function ($q) use ($reply) {
                $q->where('created_at', '<', $reply->created_at)
                    ->orWhere(function ($tie) use ($reply) {
                        $tie->where('created_at', $reply->created_at)
                            ->where('id', '<=', $reply->id);
                    });
            })
            ->count();

        $page = max(1, (int) ceil($position / self::REPLIES_PER_PAGE));

        return route('forum.show', $page > 1 ? [$this, 'page' => $page] : $this).'#reply-'.$reply->ulid;
    }

    /**
     * Update non-content metadata columns without bumping updated_at.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function updateMetadataSilently(array $attributes): void
    {
        static::withoutTimestamps(fn () => static::whereKey($this->id)->update($attributes));
    }

    /**
     * Refresh last_activity_at without touching updated_at so reply/moderation
     * changes never mark the thread's original question as edited.
     */
    public function refreshLastActivity(): void
    {
        $latestReplyAt = $this->replies()->max('created_at');
        $timestamp = $latestReplyAt ?? $this->created_at ?? now();

        $this->updateMetadataSilently(['last_activity_at' => $timestamp]);
        $this->last_activity_at = Carbon::parse($timestamp);
    }
}
