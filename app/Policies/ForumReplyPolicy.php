<?php

namespace App\Policies;

use App\Models\ForumReply;
use App\Models\User;

class ForumReplyPolicy
{
    public function update(User $user, ForumReply $forumReply): bool
    {
        if ((int) $forumReply->user_id !== (int) $user->id) {
            return false;
        }

        return $user->isInstructor() || ! $forumReply->thread?->is_locked;
    }

    public function delete(User $user, ForumReply $forumReply): bool
    {
        return $user->isInstructor() || (int) $forumReply->user_id === (int) $user->id;
    }
}
