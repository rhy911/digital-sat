<?php

namespace App\Notifications;

use App\Models\ForumReply;
use App\Models\ForumThread;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class ForumActivityNotification extends Notification
{
    public function __construct(
        public ForumThread $thread,
        public ForumReply $reply,
        public string $eventType = 'forum_reply',
        public ?string $actorName = null,
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $actor = str_replace(["\r", "\n"], ' ', $this->actorName ?? 'Someone');
        $threadTitle = Str::limit(str_replace(["\r", "\n"], ' ', $this->thread->title), 60);
        $excerpt = Str::limit(preg_replace('/\s+/', ' ', strip_tags($this->reply->body)) ?? '', 80);

        $title = $this->eventType === 'forum_solution'
            ? 'Answer marked as solution'
            : "{$actor} replied to your question";

        $body = $this->eventType === 'forum_solution'
            ? "{$threadTitle}: {$excerpt}"
            : "{$threadTitle} — {$excerpt}";

        return [
            'type' => $this->eventType,
            'title' => $title,
            'body' => $body,
            'url' => $this->thread->replyUrl($this->reply),
            'icon' => 'forum',
        ];
    }
}
