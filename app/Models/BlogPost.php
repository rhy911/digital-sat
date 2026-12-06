<?php

namespace App\Models;

use App\Support\QuestionContentRenderer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * @property Carbon|null $published_at
 */
class BlogPost extends Model
{
    public const CATEGORIES = [
        'Test Strategy',
        'Reading & Writing',
        'Math',
        'Study Habits',
    ];

    protected $fillable = ['teacher_id', 'title', 'category', 'excerpt', 'body', 'body_format', 'body_text', 'published_at', 'thumbnail_media_id', 'thumbnail_alt'];

    protected function casts(): array
    {
        return ['published_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (BlogPost $post) {
            $post->ulid ??= (string) Str::ulid();
            $post->category ??= self::CATEGORIES[0];
        });
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    /** @return BelongsTo<User, $this> */
    public function teacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'teacher_id')->withTrashed();
    }

    /** @return BelongsTo<BlogMedia, $this> */
    public function thumbnail(): BelongsTo
    {
        return $this->belongsTo(BlogMedia::class, 'thumbnail_media_id');
    }

    /** @return HasMany<BlogMedia, $this> */
    public function media(): HasMany
    {
        return $this->hasMany(BlogMedia::class);
    }

    /** @return array<string, array{url: string, width: int, height: int}> */
    public function mediaMap(): array
    {
        return $this->media->mapWithKeys(fn (BlogMedia $media) => [$media->ulid => [
            'url' => $media->url(), 'width' => (int) $media->width, 'height' => (int) $media->height,
        ]])->all();
    }

    public function renderedBody(): string
    {
        return $this->body_format === 'html'
            ? QuestionContentRenderer::blogHtml($this->body, $this->mediaMap())
            : QuestionContentRenderer::communityMarkdown($this->body);
    }

    public function editorHtml(): string
    {
        return $this->body_format === 'html' ? $this->renderedBody() : QuestionContentRenderer::blogEditorHtml($this->body ?? '');
    }

    /**
     * @param array{title: string, category: string, excerpt?: ?string, body: string, status: string, upload_token: string, thumbnail_media_id?: ?string, thumbnail_alt?: ?string} $data
     */
    public function saveArticle(array $data, User $user): void
    {
        DB::transaction(function () use ($data, $user): void {
            if ($this->exists) {
                $locked = static::whereKey($this->id)->lockForUpdate()->firstOrFail();
                Gate::forUser($user)->authorize('update', $locked);
                $this->setRawAttributes($locked->getAttributes(), true);
            }
            $ids = QuestionContentRenderer::blogMediaIds($data['body']);
            if (! empty($data['thumbnail_media_id'])) {
                $ids[] = $data['thumbnail_media_id'];
            }
            $ids = array_values(array_unique($ids));
            $rows = BlogMedia::forArticle($ids, $data['upload_token'], $user, $this->exists ? $this : null, true);
            $map = [];
            foreach ($ids as $id) {
                $image = $rows->get($id) ?? throw new \LogicException('Validated Blog image is missing.');
                $map[$id] = ['url' => $image->url(), 'width' => (int) $image->width, 'height' => (int) $image->height];
            }
            $html = QuestionContentRenderer::blogHtml($data['body'], $map);
            $text = QuestionContentRenderer::blogText($html);
            if (($text === '' && ! preg_match('/data-blog-(?:image|math|youtube)=/', $html)) || mb_strlen($text) > 30000) {
                throw ValidationException::withMessages(['body' => 'Add article content, up to 30,000 characters.']);
            }
            $this->fill([
                'title' => $data['title'], 'category' => $data['category'], 'excerpt' => $data['excerpt'] ?? null,
                'body' => $html, 'body_format' => 'html', 'body_text' => $text,
                'thumbnail_media_id' => empty($data['thumbnail_media_id']) ? null : $rows->get($data['thumbnail_media_id'])?->id,
                'thumbnail_alt' => $data['thumbnail_alt'] ?? null,
                'published_at' => $data['status'] === 'published' ? ($this->published_at ?? now()) : null,
            ])->save();
            $removed = [];
            foreach ($rows as $id => $image) {
                if (in_array($id, $ids, true)) {
                    $image->update(['blog_post_id' => $this->id, 'expires_at' => null]);
                } else {
                    $image->update(['blog_post_id' => null, 'expires_at' => now()]);
                    $removed[] = (int) $image->id;
                }
            }
            $this->unsetRelations();
            if ($removed !== []) {
                DB::afterCommit(fn () => BlogMedia::prune(false, $removed));
            }
        });
    }

    public function deleteArticle(): void
    {
        DB::transaction(function (): void {
            static::whereKey($this->id)->lockForUpdate()->firstOrFail();
            $ids = $this->media()->orderBy('id')->lockForUpdate()->pluck('id')->map(fn ($id) => (int) $id)->all();
            $this->media()->update(['blog_post_id' => null, 'expires_at' => now()]);
            $this->delete();
            DB::afterCommit(fn () => BlogMedia::prune(false, $ids));
        });
    }

    public function plainText(): string
    {
        return $this->body_format === 'html'
            ? ($this->body_text ?? QuestionContentRenderer::blogText($this->renderedBody()))
            : QuestionContentRenderer::blogText(QuestionContentRenderer::communityMarkdown($this->body));
    }

    public function isPublished(): bool
    {
        return $this->published_at !== null && $this->published_at->lte(now());
    }

    /**
     * @param  Builder<BlogPost>  $query
     * @return Builder<BlogPost>
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query->whereNotNull('published_at')->where('published_at', '<=', now());
    }

    /**
     * @param  Builder<BlogPost>  $query
     * @return Builder<BlogPost>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->role === 'admin') {
            return $query;
        }

        if ($user->isApprovedTeacher()) {
            return $query->where(function (Builder $scoped) use ($user) {
                $scoped->published()->orWhere('teacher_id', $user->id);
            });
        }

        return $query->published();
    }

    public function authorName(): string
    {
        $author = $this->teacher;

        return $author && ! $author->trashed() ? $author->name : 'DFET Instructor';
    }

    public function authorInitials(): string
    {
        $author = $this->teacher;

        return $author && ! $author->trashed() ? $author->initials : 'DF';
    }

    public function readingTimeMinutes(): int
    {
        $words = str_word_count($this->plainText());

        return max(1, (int) ceil($words / 200));
    }

    public function summaryExcerpt(int $limit = 150): string
    {
        $source = trim((string) $this->excerpt);
        if ($source === '') {
            $source = $this->plainText();
        }

        return Str::limit(trim($source), $limit);
    }
}
