<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * @property User|null $user
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
trait HasCommunityAuthor
{
    public function authorName(): string
    {
        $author = $this->user;

        return $author && ! $author->trashed() ? $author->name : 'Former member';
    }

    public function authorInitials(): string
    {
        $author = $this->user;

        return $author && ! $author->trashed() ? $author->initials : 'FM';
    }

    public function isAuthorInstructor(): bool
    {
        $author = $this->user;

        return $author !== null && ! $author->trashed() && $author->isInstructor();
    }

    public function wasEdited(): bool
    {
        return $this->updated_at !== null
            && $this->created_at !== null
            && $this->updated_at->gt($this->created_at);
    }
}
