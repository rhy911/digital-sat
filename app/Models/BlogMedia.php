<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** @property Carbon|null $expires_at */
class BlogMedia extends Model
{
    protected $table = 'blog_media';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (BlogMedia $media): void {
            $media->ulid ??= (string) Str::ulid();
        });
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    /** @return BelongsTo<BlogPost, $this> */
    public function post(): BelongsTo
    {
        return $this->belongsTo(BlogPost::class, 'blog_post_id');
    }

    public function url(): string
    {
        return route('blog.media.show', $this, false);
    }

    public static function uploadToken(User $user, ?BlogPost $post = null): string
    {
        return Crypt::encryptString(json_encode([
            'user' => $user->id,
            'post' => $post?->id,
            'batch' => (string) Str::uuid(),
            'expires' => now()->addDay()->timestamp,
        ], JSON_THROW_ON_ERROR));
    }

    /** @return array{user: int, post: int|null, batch: string, expires: int} */
    public static function tokenContext(string $token, User $user, ?BlogPost $post = null, bool $matchPost = true): array
    {
        try {
            $context = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            $context = null;
        }
        if (! is_array($context)
            || ($context['user'] ?? null) !== $user->id
            || ! is_int($context['expires'] ?? null)
            || $context['expires'] <= now()->timestamp
            || ! Str::isUuid($context['batch'] ?? '')
            || ($matchPost && ($context['post'] ?? null) !== $post?->id)
        ) {
            throw ValidationException::withMessages(['upload_token' => 'This editing session has expired. Keep a copy of your article and reload the editor.']);
        }

        $target = $matchPost ? $post : (isset($context['post']) ? BlogPost::findOrFail($context['post']) : null);
        $target ? Gate::forUser($user)->authorize('update', $target) : Gate::forUser($user)->authorize('create', BlogPost::class);

        return $context;
    }

    /** @param list<string> $ids
     * @return Collection<int|string, BlogMedia>
     */
    public static function forArticle(array $ids, string $token, User $user, ?BlogPost $post = null, bool $lock = false): Collection
    {
        $context = self::tokenContext($token, $user, $post);
        $query = static::where(function (Builder $query) use ($ids, $post): void {
            $query->whereIn('ulid', $ids);
            if ($post) {
                $query->orWhere('blog_post_id', $post->id);
            }
        })->orderBy('id');
        $rows = ($lock ? $query->lockForUpdate() : $query)->get()->keyBy('ulid');
        foreach ($ids as $id) {
            $image = $rows->get($id);
            $attached = $image && $post && (int) $image->blog_post_id === (int) $post->id;
            $pending = $image && $image->blog_post_id === null && $image->expires_at?->isFuture()
                && (int) $image->user_id === (int) $user->id && $image->upload_batch === $context['batch'];
            if (! $image || (! $attached && ! $pending)) {
                throw ValidationException::withMessages(['body' => 'An image is unavailable or belongs to another article. Remove it or upload it again.']);
            }
        }

        return $rows;
    }

    /** @return Builder<static> */
    public static function stale(): Builder
    {
        return static::query()->whereNull('blog_post_id')->where(function (Builder $query): void {
            $query->whereNull('expires_at')->orWhere('expires_at', '<=', now());
        });
    }

    /** @param list<int>|null $ids
     * @return array{deleted: int, failed: int}
     */
    public static function prune(bool $dryRun = false, ?array $ids = null): array
    {
        $result = ['deleted' => 0, 'failed' => 0];
        static::stale()->when($ids !== null, fn (Builder $q) => $q->whereIn('id', $ids))
            ->select('id')->chunkById(100, function ($rows) use (&$result, $dryRun): void {
                foreach ($rows as $row) {
                    DB::transaction(function () use ($row, &$result, $dryRun): void {
                        $media = static::stale()->whereKey($row->id)->lockForUpdate()->first();
                        if (! $media) {
                            return;
                        }
                        if ($dryRun) {
                            $result['deleted']++;

                            return;
                        }
                        try {
                            $disk = Storage::disk('local');
                            if ($disk->exists($media->path) && ! $disk->delete($media->path)) {
                                throw new \RuntimeException('Unable to delete blog image.');
                            }
                            $media->delete();
                            $result['deleted']++;
                        } catch (\Throwable $error) {
                            $result['failed']++;
                            Log::warning('Blog media cleanup failed.', ['media' => $media->ulid, 'error' => $error->getMessage()]);
                        }
                    });
                }
            });

        return $result;
    }
}
