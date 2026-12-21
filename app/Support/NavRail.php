<?php

namespace App\Support;

use App\Models\User;

class NavRail
{
    private const ICON_PRACTICE = '<svg viewBox=\'0 0 24 24\' fill=\'none\' stroke=\'currentColor\' stroke-width=\'1.8\'><path d=\'M12 6.5c-1.6-1.2-3.7-1.8-6-1.8-.7 0-1.4.05-2 .15v13.5c.6-.1 1.3-.15 2-.15 2.3 0 4.4.6 6 1.8m0-13.5c1.6-1.2 3.7-1.8 6-1.8.7 0 1.4.05 2 .15v13.5c-.6-.1-1.3-.15-2-.15-2.3 0-4.4.6-6 1.8m0-13.5v13.5\' stroke-linecap=\'round\' stroke-linejoin=\'round\' /></svg>';

    private const ICON_BLOG = '<svg viewBox=\'0 0 24 24\' fill=\'none\' stroke=\'currentColor\' stroke-width=\'1.8\'><path d=\'M4 19.5A2.5 2.5 0 0 1 6.5 17H20\' stroke-linecap=\'round\' stroke-linejoin=\'round\'/><path d=\'M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z\' stroke-linejoin=\'round\'/></svg>';

    private const ICON_FORUM = '<svg viewBox=\'0 0 24 24\' fill=\'none\' stroke=\'currentColor\' stroke-width=\'1.8\'><path d=\'M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z\' stroke-linecap=\'round\' stroke-linejoin=\'round\'/></svg>';

    private const ICON_STORE = '<svg viewBox=\'0 0 24 24\' fill=\'none\' stroke=\'currentColor\' stroke-width=\'1.8\'><path d=\'M6 7h12l1 13H5L6 7Z\' stroke-linejoin=\'round\'/><path d=\'M9 7a3 3 0 0 1 6 0\' stroke-linecap=\'round\'/></svg>';

    private const ICON_COMMERCE = '<svg viewBox=\'0 0 24 24\' fill=\'none\' stroke=\'currentColor\' stroke-width=\'1.8\'><path d=\'M4 19V5M4 19h16\' stroke-linecap=\'round\'/><rect x=\'8\' y=\'11\' width=\'3\' height=\'5\'/><rect x=\'13\' y=\'7\' width=\'3\' height=\'9\'/><rect x=\'18\' y=\'9\' width=\'2\' height=\'7\'/></svg>';

    /**
     * Icon-rail items for the given user's role, keyed by the item to mark active.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function forUser(User $user, ?string $activeKey = null): array
    {
        return match ($user->role) {
            'admin' => self::admin($activeKey),
            'teacher' => self::teacher($activeKey),
            default => self::student($activeKey),
        };
    }

    /**
     * The icon-rail logo destination for the given user's role.
     */
    public static function logoHrefForUser(User $user): string
    {
        return match ($user->role) {
            'admin' => route('admin.teacher-applications.index'),
            'teacher' => route('teacher.progress'),
            default => route('home'),
        };
    }

    /**
     * Icon-rail items for the teacher shell.
     *
     * @return array<int, array{key: string, route: string, label: string, icon: string, group?: string, active?: bool}>
     */
    public static function teacher(?string $activeKey = null): array
    {
        return self::withActive([
            [
                'key' => 'home',
                'route' => route('teacher.progress'),
                'label' => 'Home',
                'icon' => '<svg viewBox=\'0 0 24 24\' fill=\'none\' stroke=\'currentColor\' stroke-width=\'1.8\'><path d=\'m3 9 9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z\'/><polyline points=\'9 22 9 12 15 12 15 22\'/></svg>',
            ],
            [
                'key' => 'classes',
                'route' => route('teacher.classes.index'),
                'label' => 'Classes',
                'group' => 'Teaching',
                'icon' => '<svg viewBox=\'0 0 24 24\' fill=\'none\' stroke=\'currentColor\' stroke-width=\'1.8\'><rect x=\'3.5\' y=\'5\' width=\'17\' height=\'14\' rx=\'2\' /><path d=\'M3.5 9.5h17M8 5v-1M16 5v-1\' stroke-linecap=\'round\' /></svg>',
            ],
            [
                'key' => 'reports',
                'route' => route('teacher.assignments.index'),
                'label' => 'Reports',
                'group' => 'Teaching',
                'icon' => '<svg viewBox=\'0 0 24 24\' fill=\'none\' stroke=\'currentColor\' stroke-width=\'1.8\'><path d=\'M5 3v18h16\' stroke-linecap=\'round\' /><rect x=\'8\' y=\'12\' width=\'3\' height=\'6\' /><rect x=\'13\' y=\'8\' width=\'3\' height=\'10\' /><rect x=\'18\' y=\'5\' width=\'3\' height=\'13\' /></svg>',
            ],
            [
                'key' => 'exam-sessions',
                'route' => route('teacher.exam-sessions.index'),
                'label' => 'Exam Sessions',
                'group' => 'Teaching',
                'icon' => '<svg viewBox=\'0 0 24 24\' fill=\'none\' stroke=\'currentColor\' stroke-width=\'1.8\'><rect x=\'3\' y=\'4\' width=\'18\' height=\'16\' rx=\'2\' /><path d=\'M8 2v4M16 2v4M3 10h18\' stroke-linecap=\'round\' /><path d=\'M9 14h1M9 17h1M14 14h1M14 17h1\' stroke-linecap=\'round\' /></svg>',
            ],
            [
                'key' => 'practice',
                'route' => route('home.practice'),
                'label' => 'Test Library',
                'group' => 'Tests',
                'icon' => self::ICON_PRACTICE,
            ],
            [
                'key' => 'test-builder',
                'route' => route('home-dashboard.index'),
                'label' => 'Test Builder',
                'group' => 'Tests',
                'icon' => '<svg viewBox=\'0 0 24 24\' fill=\'none\' stroke=\'currentColor\' stroke-width=\'1.8\'><path d=\'M14.7 6.3a3 3 0 0 0 4 4L14 15l-4 1 1-4Z\' stroke-linejoin=\'round\' /></svg>',
            ],
            [
                'key' => 'scores',
                'route' => route('student.scores.index'),
                'label' => 'My Scores',
                'group' => 'Tests',
                'icon' => '<svg viewBox=\'0 0 24 24\' fill=\'none\' stroke=\'currentColor\' stroke-width=\'1.8\'><line x1=\'18\' y1=\'20\' x2=\'18\' y2=\'10\'/><line x1=\'12\' y1=\'20\' x2=\'12\' y2=\'4\'/><line x1=\'6\' y1=\'20\' x2=\'6\' y2=\'14\'/></svg>',
            ],
            [
                'key' => 'blog',
                'route' => route('blog.index'),
                'label' => 'Blog',
                'group' => 'Community',
                'icon' => self::ICON_BLOG,
            ],
            [
                'key' => 'forum',
                'route' => route('forum.index'),
                'label' => 'Forum',
                'group' => 'Community',
                'icon' => self::ICON_FORUM,
            ],
        ], $activeKey);
    }

    /**
     * Icon-rail items for the admin shell.
     *
     * @return array<int, array{key: string, route: string, label: string, icon: string, divider?: bool, active?: bool}>
     */
    public static function admin(?string $activeKey = null): array
    {
        return self::withActive([
            [
                'key' => 'applications',
                'route' => route('admin.teacher-applications.index'),
                'label' => 'Teacher applications',
                'icon' => '<svg viewBox=\'0 0 24 24\' fill=\'none\' stroke=\'currentColor\' stroke-width=\'1.8\'><path d=\'M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2\' stroke-linecap=\'round\' stroke-linejoin=\'round\' /><circle cx=\'8.5\' cy=\'7\' r=\'4\' /><polyline points=\'17 11 19 13 23 9\' stroke-linecap=\'round\' stroke-linejoin=\'round\' /></svg>',
            ],
            [
                'key' => 'practice',
                'route' => route('home.practice'),
                'label' => 'Test Library',
                'icon' => self::ICON_PRACTICE,
            ],
            [
                'key' => 'blog',
                'route' => route('blog.index'),
                'label' => 'Blog',
                'divider' => true,
                'icon' => self::ICON_BLOG,
            ],
            [
                'key' => 'forum',
                'route' => route('forum.index'),
                'label' => 'Forum',
                'icon' => self::ICON_FORUM,
            ],
            [
                'key' => 'test-builder',
                'route' => route('home-dashboard.index'),
                'label' => 'Test Builder',
                'divider' => true,
                'icon' => '<svg viewBox=\'0 0 24 24\' fill=\'none\' stroke=\'currentColor\' stroke-width=\'1.8\'><path d=\'M14.7 6.3a3 3 0 0 0 4 4L14 15l-4 1 1-4Z\' stroke-linejoin=\'round\' /></svg>',
            ],
        ], $activeKey, [
            ['key' => 'commerce', 'route' => route('commerce.admin'), 'label' => 'Commerce', 'icon' => self::ICON_COMMERCE],
        ]);
    }

    /**
     * Icon-rail items for the student shell.
     *
     * @return array<int, array{key: string, route: string, label: string, icon: string, group?: string, active?: bool}>
     */
    public static function student(?string $activeKey = null): array
    {
        return self::withActive([
            [
                'key' => 'home',
                'route' => route('home'),
                'label' => 'Home',
                'icon' => '<svg viewBox=\'0 0 24 24\' fill=\'none\' stroke=\'currentColor\' stroke-width=\'1.8\'><path d=\'m3 9 9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z\'/><polyline points=\'9 22 9 12 15 12 15 22\'/></svg>',
            ],
            [
                'key' => 'practice',
                'route' => route('home.practice'),
                'label' => 'Test Library',
                'group' => 'Study',
                'icon' => self::ICON_PRACTICE,
            ],
            [
                'key' => 'drills',
                'route' => route('student.drills.index'),
                'label' => 'Practice Drills',
                'group' => 'Study',
                'icon' => '<svg viewBox=\'0 0 24 24\' fill=\'none\' stroke=\'currentColor\' stroke-width=\'1.8\'><circle cx=\'12\' cy=\'12\' r=\'8\'/><circle cx=\'12\' cy=\'12\' r=\'3\'/><path d=\'M12 2v4M12 18v4M2 12h4M18 12h4\' stroke-linecap=\'round\'/></svg>',
            ],
            [
                'key' => 'classes',
                'route' => route('student.classes.index'),
                'label' => 'Classes',
                'group' => 'Study',
                'icon' => '<svg viewBox=\'0 0 24 24\' fill=\'none\' stroke=\'currentColor\' stroke-width=\'1.8\'><rect x=\'3.5\' y=\'5\' width=\'17\' height=\'14\' rx=\'2\' /><path d=\'M3.5 9.5h17M8 5v-1M16 5v-1\' stroke-linecap=\'round\' /></svg>',
            ],
            [
                'key' => 'scores',
                'route' => route('student.scores.index'),
                'label' => 'Scores',
                'group' => 'Progress',
                'icon' => '<svg viewBox=\'0 0 24 24\' fill=\'none\' stroke=\'currentColor\' stroke-width=\'1.8\'><line x1=\'18\' y1=\'20\' x2=\'18\' y2=\'10\'/><line x1=\'12\' y1=\'20\' x2=\'12\' y2=\'4\'/><line x1=\'6\' y1=\'20\' x2=\'6\' y2=\'14\'/></svg>',
            ],
            [
                'key' => 'progress',
                'route' => route('student.progress'),
                'label' => 'Progress',
                'group' => 'Progress',
                'icon' => '<svg viewBox=\'0 0 24 24\' fill=\'none\' stroke=\'currentColor\' stroke-width=\'1.8\'><path d=\'M4 19V5M4 19h16M8 15l3-4 3 3 5-7\' stroke-linecap=\'round\' stroke-linejoin=\'round\' /></svg>',
            ],
            [
                'key' => 'error-log',
                'route' => route('student.error-log'),
                'label' => 'Error Log',
                'group' => 'Progress',
                'icon' => '<svg viewBox=\'0 0 24 24\' fill=\'none\' stroke=\'currentColor\' stroke-width=\'1.8\'><path d=\'M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2\' stroke-linecap=\'round\'/><rect x=\'9\' y=\'3\' width=\'6\' height=\'4\' rx=\'1\'/><path d=\'M9 12h6M9 16h4\' stroke-linecap=\'round\'/></svg>',
            ],
            [
                'key' => 'blog',
                'route' => route('blog.index'),
                'label' => 'Blog',
                'group' => 'Community',
                'icon' => self::ICON_BLOG,
            ],
            [
                'key' => 'forum',
                'route' => route('forum.index'),
                'label' => 'Forum',
                'group' => 'Community',
                'icon' => self::ICON_FORUM,
            ],
        ], $activeKey);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, array<string, mixed>>  $extraCommerce
     * @return array<int, array<string, mixed>>
     */
    private static function withActive(array $items, ?string $activeKey, array $extraCommerce = []): array
    {
        if (config('commerce.enabled')) {
            $items[] = ['key' => 'store', 'route' => route('commerce.store'), 'label' => 'Store', 'icon' => self::ICON_STORE, 'divider' => true];
            foreach ($extraCommerce as $item) {
                $items[] = $item;
            }
        }
        if ($activeKey === null) {
            return $items;
        }

        foreach ($items as &$item) {
            if ($item['key'] === $activeKey) {
                $item['active'] = true;
            }
        }

        return $items;
    }
}
