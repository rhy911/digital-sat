<?php

namespace App\Policies;

use App\Models\ForumThread;
use App\Models\User;

class ForumThreadPolicy
{
    public function update(User $user, ForumThread $forumThread): bool
    {
        return (int) $forumThread->user_id === (int) $user->id
            && (! $forumThread->is_locked || $user->isInstructor());
    }

    public function delete(User $user, ForumThread $forumThread): bool
    {
        if ($user->isInstructor()) {
            return true;
        }

        if ((int) $forumThread->user_id !== (int) $user->id || $forumThread->is_locked) {
            return false;
        }

        $repliesCount = isset($forumThread->replies_count)
            ? (int) $forumThread->replies_count
            : ($forumThread->relationLoaded('replies')
                ? $forumThread->replies->count()
                : $forumThread->replies()->count());

        return $repliesCount === 0;
    }

    public function reply(User $user, ForumThread $forumThread): bool
    {
        return ! $forumThread->is_locked || $user->isInstructor();
    }

    public function acceptReply(User $user, ForumThread $forumThread): bool
    {
        return $user->isInstructor()
            || ((int) $forumThread->user_id === (int) $user->id && ! $forumThread->is_locked);
    }

    public function pin(User $user, ForumThread $forumThread): bool
    {
        return $user->isInstructor();
    }

    public function lock(User $user, ForumThread $forumThread): bool
    {
        return $user->isInstructor();
    }
}
