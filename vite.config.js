import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/css/auth.css',
                'resources/css/student/analytics.css',
                'resources/css/student/study-home.css',
                'resources/css/student/practice.css',
                'resources/css/student/scores.css',
                'resources/css/student/progress.css',
                'resources/css/student/profile.css',
                'resources/css/admin/test-builder.css',
                'resources/css/teacher/exam-sessions.css',
                'resources/css/classroom-workspace.css',
                'resources/css/community.css',
                'resources/css/shell.css',
                'resources/css/engine/main.css',
                'resources/js/app.js',
                'resources/js/auth.js',
                'resources/js/test.js',
                'resources/js/test-dashboard.js',
                'resources/js/question-renderer.js',
                'resources/js/blog/editor.js',
                'resources/js/blog/reader.js',
                'resources/js/student/scores-katex.js',
                'resources/js/student/progress-charts.js',
                'resources/js/student/practice-library.js'
            ],
            refresh: true,
        }),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
