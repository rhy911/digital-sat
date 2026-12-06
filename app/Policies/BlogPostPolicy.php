<?php

namespace App\Policies;

use App\Models\BlogPost;
use App\Models\User;

class BlogPostPolicy
{
    public function view(User $user, BlogPost $blogPost): bool
    {
        return $blogPost->isPublished()
            || $user->role === 'admin'
            || ($user->isApprovedTeacher() && (int) $blogPost->teacher_id === (int) $user->id);
    }

    public function create(User $user): bool
    {
        return $user->isInstructor();
    }

    public function update(User $user, BlogPost $blogPost): bool
    {
        return $user->role === 'admin'
            || ($user->isApprovedTeacher() && (int) $blogPost->teacher_id === (int) $user->id);
    }

    public function delete(User $user, BlogPost $blogPost): bool
    {
        return $this->update($user, $blogPost);
    }
}
