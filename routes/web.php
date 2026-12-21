<?php

use App\Http\Controllers\Auth\ForgotPasswordController;
use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\Auth\ResendVerificationController;
use App\Http\Controllers\Auth\ResetPasswordController;
use App\Http\Controllers\Auth\VerifyEmailController;
use App\Http\Controllers\Auth\PageController;
use App\Http\Controllers\Public\LandingController;
use App\Http\Controllers\Public\PublicTrialController;
use App\Http\Controllers\Engine\AttemptController;
use App\Http\Controllers\Engine\SessionController;
use App\Http\Controllers\Engine\AnswerController;
use App\Http\Controllers\Engine\SubmissionController;
use App\Http\Controllers\Admin\MediaController;
use Illuminate\Support\Facades\Route;

Route::get('/store', [\App\Http\Controllers\CommerceController::class, 'index'])->name('commerce.store');
Route::get('/checkout', [\App\Http\Controllers\CommerceController::class, 'checkout'])
    ->middleware([\App\Http\Middleware\HandleGuestAuthAccess::class, 'auth', 'verified'])->name('commerce.checkout');
Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::get('/wallet', [\App\Http\Controllers\CommerceController::class, 'wallet'])->name('commerce.wallet');
    Route::post('/checkout', [\App\Http\Controllers\CommerceController::class, 'purchase'])->middleware('throttle:20,1,commerce-checkout')->name('commerce.purchase');
    Route::get('/orders/{order:ulid}', [\App\Http\Controllers\CommerceController::class, 'order'])->name('commerce.orders.show');
    Route::post('/orders/{order:ulid}/check', [\App\Http\Controllers\CommerceController::class, 'checkOrder'])->middleware('throttle:6,1,commerce-check')->name('commerce.orders.check');
    Route::post('/tutor-requests', [\App\Http\Controllers\CommerceController::class, 'tutor'])->middleware('throttle:3,10,tutor-request')->name('commerce.tutor');
});
Route::middleware(['auth', 'verified', 'role:admin'])->prefix('admin/commerce')->group(function (): void {
    Route::get('/', [\App\Http\Controllers\CommerceController::class, 'admin'])->name('commerce.admin');
    Route::post('/offers', [\App\Http\Controllers\CommerceController::class, 'saveOffer'])->name('commerce.offers.save');
    Route::put('/plans/{plan}', [\App\Http\Controllers\CommerceController::class, 'savePlan'])->name('commerce.plans.save');
    Route::post('/releases', [\App\Http\Controllers\CommerceController::class, 'saveRelease'])->name('commerce.releases.save');
    Route::post('/adjustments', [\App\Http\Controllers\CommerceController::class, 'adjust'])->name('commerce.adjust');
    Route::post('/orders/{order:ulid}/resolve', [\App\Http\Controllers\CommerceController::class, 'resolve'])->name('commerce.orders.resolve');
    Route::patch('/tutors/{id}', [\App\Http\Controllers\CommerceController::class, 'updateTutor'])->name('commerce.tutors.update');
});

// Public routes
Route::get('/', LandingController::class)->name('landing');
Route::view('/classes', 'public.classes')->name('public.classes');
Route::get('/try', [PublicTrialController::class, 'index'])->name('public-trial.index');
Route::get('/try/expired', [PublicTrialController::class, 'expired'])->name('public-trial.expired');
Route::get('/try/screen-size', [PublicTrialController::class, 'screenSize'])->name('public-trial.screen-size');
Route::post('/try/start', [PublicTrialController::class, 'start'])->middleware('throttle:60,1')->name('public-trial.start');
Route::get('/try/results/{userTest:ulid}', [PublicTrialController::class, 'result'])->name('public-trial.result');
Route::post('/try/results/{userTest:ulid}/account/{destination}', [PublicTrialController::class, 'linkAccount'])->middleware('throttle:5,1')->name('public-trial.account');
Route::get('/try/demo/{section}', [SessionController::class, 'publicPreview'])->whereIn('section', ['reading_writing', 'math'])->name('public-trial.demo');
Route::get('/media/{filename}', [MediaController::class, 'show'])
    ->where('filename', '[A-Za-z0-9]{20}\.(?:jpe?g|png|gif|webp|svg)')
    ->name('media.show');
Route::get('/storage/media/{filename}', [MediaController::class, 'show'])
    ->where('filename', '[A-Za-z0-9]{20}\.(?:jpe?g|png|gif|webp|svg)')
    ->name('storage.media.show');

// Guest auth routes
Route::middleware([\App\Http\Middleware\HandleGuestAuthAccess::class, 'guest'])->group(function () {
    Route::get('/signin', [PageController::class, 'showSignin'])->name('signin');
    Route::redirect('/signin/form', '/signin')->name('signin.form');
    Route::post('/signin', LoginController::class)->middleware(app()->environment('testing') ? 'throttle:60,1' : 'throttle:5,1');

    Route::get('/signup', [PageController::class, 'showSignup'])->name('signup');
    Route::post('/signup', RegisterController::class)->middleware('throttle:5,1');

    Route::get('/auth/google', [GoogleAuthController::class, 'redirect'])
        ->middleware(app()->environment('testing') ? 'throttle:60,1' : 'throttle:15,1')
        ->name('auth.google');
    Route::get('/auth/google/callback', [GoogleAuthController::class, 'callback'])
        ->middleware(app()->environment('testing') ? 'throttle:60,1' : 'throttle:20,1')
        ->name('auth.google.callback');

    Route::get('/forgot', [PageController::class, 'showForgot'])->name('forgot');
    Route::post('/forgot', ForgotPasswordController::class)->middleware('throttle:5,1');

    Route::get('/reset-password/{token}', [PageController::class, 'showResetPassword'])->name('password.reset');
    Route::post('/reset-password', ResetPasswordController::class)->middleware('throttle:5,1')->name('password.update');
});

// Verification notice
Route::get('/email-verify', [PageController::class, 'showEmailVerifyNotice'])->name('verify.email.notice');

// Email verification action
Route::get('/email/verify/{id}/{hash}', VerifyEmailController::class)->name('verification.verify');

Route::middleware('auth')->group(function () {
    Route::post('/email/verification-notification', ResendVerificationController::class)
        ->middleware('throttle:6,1')
        ->name('verification.send');
    Route::post('/logout', LogoutController::class)->name('logout');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/profile', [\App\Http\Controllers\ProfileController::class, 'show'])->name('profile');
    Route::post('/profile', [\App\Http\Controllers\ProfileController::class, 'update'])->name('profile.update');
    Route::put('/profile/sharing', [\App\Http\Controllers\ProfileController::class, 'updateSharing'])->name('profile.sharing.update');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/class-documents/{document}/open', [\App\Http\Controllers\ClassroomDocumentAccessController::class, 'open'])->name('class-documents.open');
    Route::get('/class-documents/{document}/download', [\App\Http\Controllers\ClassroomDocumentAccessController::class, 'download'])->name('class-documents.download');

    Route::get('/home', \App\Http\Controllers\Student\AnalyticsController::class)->name('home');

    Route::get('/blog', [\App\Http\Controllers\BlogController::class, 'index'])->name('blog.index');
    Route::get('/blog/create', [\App\Http\Controllers\BlogController::class, 'create'])->name('blog.create');
    Route::post('/blog/media', [\App\Http\Controllers\BlogMediaController::class, 'store'])->middleware('throttle:20,1,blog-upload')->name('blog.media.store');
    Route::get('/blog/media/{media:ulid}', [\App\Http\Controllers\BlogMediaController::class, 'show'])->name('blog.media.show');
    Route::post('/blog/preview', [\App\Http\Controllers\BlogController::class, 'preview'])->middleware('throttle:30,1,blog-preview')->name('blog.preview');
    Route::post('/blog', [\App\Http\Controllers\BlogController::class, 'store'])->middleware('throttle:10,1,blog-create')->name('blog.store');
    Route::get('/blog/{blogPost:ulid}', [\App\Http\Controllers\BlogController::class, 'show'])->name('blog.show');
    Route::get('/blog/{blogPost:ulid}/edit', [\App\Http\Controllers\BlogController::class, 'edit'])->name('blog.edit');
    Route::put('/blog/{blogPost:ulid}', [\App\Http\Controllers\BlogController::class, 'update'])->middleware('throttle:20,1,blog-manage')->name('blog.update');
    Route::patch('/blog/{blogPost:ulid}/publish', [\App\Http\Controllers\BlogController::class, 'publish'])->middleware('throttle:20,1,blog-manage')->name('blog.publish');
    Route::delete('/blog/{blogPost:ulid}', [\App\Http\Controllers\BlogController::class, 'destroy'])->middleware('throttle:20,1,blog-manage')->name('blog.destroy');

    Route::get('/forum', [\App\Http\Controllers\ForumController::class, 'index'])->name('forum.index');
    Route::post('/forum', [\App\Http\Controllers\ForumController::class, 'store'])->middleware('throttle:10,1')->name('forum.store');
    Route::get('/forum/{forumThread:ulid}', [\App\Http\Controllers\ForumController::class, 'show'])->name('forum.show');
    Route::put('/forum/{forumThread:ulid}', [\App\Http\Controllers\ForumController::class, 'update'])->middleware('throttle:15,1')->name('forum.update');
    Route::delete('/forum/{forumThread:ulid}', [\App\Http\Controllers\ForumController::class, 'destroy'])->middleware('throttle:15,1')->name('forum.destroy');
    Route::post('/forum/{forumThread:ulid}/pin', [\App\Http\Controllers\ForumController::class, 'togglePin'])->middleware('throttle:30,1')->name('forum.pin');
    Route::post('/forum/{forumThread:ulid}/lock', [\App\Http\Controllers\ForumController::class, 'toggleLock'])->middleware('throttle:30,1')->name('forum.lock');

    Route::post('/forum/{forumThread:ulid}/replies', [\App\Http\Controllers\ForumController::class, 'storeReply'])->middleware('throttle:15,1')->name('forum.replies.store');
    Route::put('/forum/{forumThread:ulid}/replies/{forumReply:ulid}', [\App\Http\Controllers\ForumController::class, 'updateReply'])->middleware('throttle:20,1')->name('forum.replies.update');
    Route::delete('/forum/{forumThread:ulid}/replies/{forumReply:ulid}', [\App\Http\Controllers\ForumController::class, 'destroyReply'])->middleware('throttle:20,1')->name('forum.replies.destroy');
    Route::post('/forum/{forumThread:ulid}/replies/{forumReply:ulid}/accept', [\App\Http\Controllers\ForumController::class, 'toggleAcceptedReply'])->middleware('throttle:30,1')->name('forum.replies.accept');

    Route::get('/notifications', [\App\Http\Controllers\NotificationController::class, 'index'])->name('notifications.index');
    Route::get('/notifications/summary', [\App\Http\Controllers\NotificationController::class, 'summary'])->name('notifications.summary');
    Route::post('/notifications/{id}/read', [\App\Http\Controllers\NotificationController::class, 'markRead'])->name('notifications.read');
    Route::post('/notifications/read-all', [\App\Http\Controllers\NotificationController::class, 'markAllRead'])->name('notifications.read-all');

    Route::post('/classes/{classroom}/announcements/{announcement}/comments', [\App\Http\Controllers\AnnouncementCommentController::class, 'store'])->middleware('throttle:20,1')->name('announcements.comments.store');
    Route::delete('/classes/{classroom}/announcements/{announcement}/comments/{comment}', [\App\Http\Controllers\AnnouncementCommentController::class, 'destroy'])->name('announcements.comments.destroy');
});

Route::middleware(['auth', 'verified'])->get('/dashboard', function () {
    session()->reflash();
    $user = auth()->user();
    return match ($user->role) {
        'teacher' => redirect()->route($user->isApprovedTeacher() ? 'home' : 'teacher.application.status'),
        'admin' => redirect()->route('admin.teacher-applications.index'),
        default => redirect()->route('home'),
    };
})->name('dashboard');

// Verified Student routes
Route::middleware(['auth', 'verified'])->prefix('student')->group(function () {
    Route::get('/progress-analytics', \App\Http\Controllers\Student\ProgressController::class)->name('student.progress');
    Route::get('/progress-analytics/export-pdf', [\App\Http\Controllers\Student\ProgressController::class, 'exportPdf'])->name('student.progress.export-pdf');
    Route::post('/progress-analytics/goal', [\App\Http\Controllers\Student\ProgressController::class, 'updateGoal'])->name('student.progress.goal');
    Route::patch('/home/guide', \App\Http\Controllers\Student\HomeGuideController::class)->middleware('role:student')->name('student.home.guide');

    Route::get('/practice', [\App\Http\Controllers\Student\PracticeController::class, 'index'])->name('home.practice');
    Route::get('/drills', [\App\Http\Controllers\Student\DrillController::class, 'index'])->name('student.drills.index');
    Route::post('/drills', [\App\Http\Controllers\Student\DrillController::class, 'store'])->middleware('throttle:30,1')->name('student.drills.store');
    Route::get('/drills/{practiceDrill:ulid}', [\App\Http\Controllers\Student\DrillController::class, 'show'])->name('student.drills.show');
    Route::post('/drills/{practiceDrill:ulid}/answer', [\App\Http\Controllers\Student\DrillController::class, 'answer'])->middleware('throttle:60,1')->name('student.drills.answer');
    Route::post('/drills/{practiceDrill:ulid}/complete', [\App\Http\Controllers\Student\DrillController::class, 'complete'])->name('student.drills.complete');
    Route::delete('/drills/{practiceDrill:ulid}', [\App\Http\Controllers\Student\DrillController::class, 'destroy'])->name('student.drills.destroy');
    Route::post('/question-reports', [\App\Http\Controllers\QuestionReportController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('student.question-reports.store');
    Route::get('/practice/preview', [\App\Http\Controllers\Student\PracticeController::class, 'preview'])->name('test.preview');
    Route::get('/practice/{userTest:ulid}', [\App\Http\Controllers\Student\PracticeController::class, 'show'])->name('my-practice');
    Route::post('/practice/{userTest:ulid}/resume', [\App\Http\Controllers\Student\PracticeController::class, 'resume'])->name('my-practice.resume');
    Route::delete('/practice/{userTest:ulid}', [\App\Http\Controllers\Student\PracticeController::class, 'destroy'])->name('my-practice.destroy');
    Route::get('/scores', [\App\Http\Controllers\Student\ScoreController::class, 'index'])->name('student.scores.index');
    Route::get('/error-log', [\App\Http\Controllers\Student\ScoreController::class, 'errorLog'])->name('student.error-log');
    Route::get('/scores/{userTest:ulid}', [\App\Http\Controllers\Student\ScoreController::class, 'show'])->middleware(\App\Http\Middleware\RecordHomeOpening::class)->name('student.scores.show');
    Route::get('/scores/{userTest:ulid}/export-pdf', [\App\Http\Controllers\Student\ScoreController::class, 'exportPdf'])->name('student.scores.export-pdf');
    Route::patch('/scores/{userTest:ulid}/answers/{answer}/review', [\App\Http\Controllers\Student\UserTestAnswerReviewController::class, 'update'])->name('student.scores.answers.review');
    Route::middleware('role:student')->group(function () {
        Route::get('/classes', [\App\Http\Controllers\Student\ClassroomController::class, 'index'])->name('student.classes.index');
        Route::get('/classes/{classroom}', [\App\Http\Controllers\Student\ClassroomController::class, 'show'])->name('student.classes.show');
        Route::post('/classes/join', [\App\Http\Controllers\Student\ClassroomController::class, 'join'])->middleware('throttle:10,1')->name('student.classes.join');
        Route::post('/classes/memberships/{membership}/leave', [\App\Http\Controllers\Student\ClassroomController::class, 'leave'])->name('student.classes.leave');
        Route::put('/classes/{classroom}/nickname', [\App\Http\Controllers\Student\ClassroomController::class, 'updateNickname'])->name('student.classes.nickname.update');
        Route::get('/assignments', [\App\Http\Controllers\Student\AssignmentController::class, 'index'])->name('student.assignments.index');
        Route::get('/assignments/{assignment}', [\App\Http\Controllers\Student\AssignmentController::class, 'show'])->name('student.assignments.show');
        Route::post('/assignments/{assignment}/start', [\App\Http\Controllers\Student\AssignmentController::class, 'start'])->name('student.assignments.start');
    });
});

Route::middleware(['auth', 'verified', 'role:student'])->get('/join/{code}', function (string $code) {
    return redirect()->route('student.classes.index', ['code' => strtoupper($code)]);
})->name('student.classes.join-link');

// Standalone exam-session join flow. No 'auth'/'verified' here on purpose: a
// fresh candidate has neither, and the guest User is provisioned inside
// GuestExamController rather than gated by middleware.
Route::prefix('exam-join')->name('exam-join.')->group(function () {
    // Declared before the /{code} routes so the literal segments win the match.
    Route::get('/', [\App\Http\Controllers\Guest\GuestExamController::class, 'showCodeEntry'])->name('entry');
    Route::post('/', [\App\Http\Controllers\Guest\GuestExamController::class, 'submitCode'])
        ->middleware('throttle:20,1')
        ->name('entry.submit');
    Route::get('/{code}', [\App\Http\Controllers\Guest\GuestExamController::class, 'showJoinForm'])
        ->middleware('throttle:20,1')
        ->name('show');
    Route::post('/{code}', [\App\Http\Controllers\Guest\GuestExamController::class, 'processJoin'])
        ->middleware('throttle:10,1')
        ->name('process');
    Route::get('/result/{userTest}', [\App\Http\Controllers\Guest\GuestExamController::class, 'showResult'])
        ->name('result');
    Route::get('/link-account/{destination}', [\App\Http\Controllers\Guest\GuestExamController::class, 'beginAccountLink'])
        ->name('link-account');
});

Route::middleware(['auth', 'verified', 'role:admin,teacher'])->prefix('teacher')->name('teacher.')->group(function () {
    Route::get('/application', \App\Http\Controllers\Teacher\ApplicationStatusController::class)->name('application.status');

    Route::middleware('teacher.approved')->group(function () {
        Route::get('/workspace', [\App\Http\Controllers\Teacher\ClassroomController::class, 'workspace'])->name('workspace');
        Route::get('/progress', [\App\Http\Controllers\Teacher\ClassroomController::class, 'progress'])->name('progress');
        Route::get('/classes', [\App\Http\Controllers\Teacher\ClassroomController::class, 'index'])->name('classes.index');
        Route::get('/assignments', [\App\Http\Controllers\Teacher\AssignmentController::class, 'index'])->name('assignments.index');
        Route::post('/classes', [\App\Http\Controllers\Teacher\ClassroomController::class, 'store'])->name('classes.store');
        Route::get('/classes/{classroom}', [\App\Http\Controllers\Teacher\ClassroomController::class, 'show'])->name('classes.show');
        Route::put('/classes/{classroom}', [\App\Http\Controllers\Teacher\ClassroomController::class, 'update'])->name('classes.update');
        Route::post('/classes/{classroom}/rotate-code', [\App\Http\Controllers\Teacher\ClassroomController::class, 'rotateCode'])->name('classes.rotate-code');
        Route::post('/classes/{classroom}/archive', [\App\Http\Controllers\Teacher\ClassroomController::class, 'archive'])->name('classes.archive');
        Route::post('/classes/{classroom}/restore', [\App\Http\Controllers\Teacher\ClassroomController::class, 'restore'])->name('classes.restore');
        Route::post('/classes/{classroom}/co-teachers', [\App\Http\Controllers\Teacher\CoTeacherController::class, 'store'])->name('classes.co-teachers.store');
        Route::delete('/classes/{classroom}/co-teachers/{teacher}', [\App\Http\Controllers\Teacher\CoTeacherController::class, 'destroy'])->name('classes.co-teachers.destroy');
        Route::post('/classes/{classroom}/documents', [\App\Http\Controllers\Teacher\ClassroomDocumentController::class, 'store'])->name('classes.documents.store');
        Route::delete('/classes/{classroom}/documents/{document}', [\App\Http\Controllers\Teacher\ClassroomDocumentController::class, 'destroy'])->name('classes.documents.destroy');
        Route::post('/classes/{classroom}/exclusive-tests', [\App\Http\Controllers\Teacher\ClassroomController::class, 'linkTest'])->name('classes.exclusive-tests.store');
        Route::delete('/classes/{classroom}/exclusive-tests/{test}', [\App\Http\Controllers\Teacher\ClassroomController::class, 'unlinkTest'])->name('classes.exclusive-tests.destroy');
        Route::post('/classes/{classroom}/attempts/{attempt}/feedback', [\App\Http\Controllers\Teacher\ClassroomController::class, 'submitFeedback'])->name('classes.attempts.feedback');
        Route::post('/classes/{classroom}/recipients/{recipient}/grant-retry', [\App\Http\Controllers\Teacher\ClassroomController::class, 'grantRetry'])->name('classes.recipients.grant-retry');
        Route::put('/classes/{classroom}/note', [\App\Http\Controllers\Teacher\ClassroomController::class, 'noteUpdate'])->name('classes.note.update');
        Route::post('/classes/{classroom}/announcements', [\App\Http\Controllers\Teacher\AnnouncementController::class, 'store'])->middleware('throttle:20,1')->name('announcements.store');
        Route::post('/classes/{classroom}/announcements/{announcement}/pin', [\App\Http\Controllers\Teacher\AnnouncementController::class, 'togglePin'])->name('announcements.pin');
        Route::delete('/classes/{classroom}/announcements/{announcement}', [\App\Http\Controllers\Teacher\AnnouncementController::class, 'destroy'])->name('announcements.destroy');
        Route::get('/classes/{classroom}/students/{student}/progress', \App\Http\Controllers\Teacher\StudentProgressController::class)->name('classes.students.progress');
        Route::get('/classes/{classroom}/students/{student}/progress/export-pdf', [\App\Http\Controllers\Teacher\StudentProgressController::class, 'exportPdf'])->name('classes.students.progress.export-pdf');
        Route::post('/memberships/{membership}/approve', [\App\Http\Controllers\Teacher\MembershipController::class, 'approve'])->name('memberships.approve');
        Route::post('/memberships/{membership}/reject', [\App\Http\Controllers\Teacher\MembershipController::class, 'reject'])->name('memberships.reject');
        Route::match(['post', 'delete'], '/memberships/{membership}/remove', [\App\Http\Controllers\Teacher\MembershipController::class, 'remove'])->name('memberships.remove');
        Route::post('/classes/{classroom}/memberships/bulk-approve', [\App\Http\Controllers\Teacher\MembershipController::class, 'bulkApprove'])->name('memberships.bulk-approve');
        Route::post('/classes/{classroom}/assignments', [\App\Http\Controllers\Teacher\AssignmentController::class, 'store'])->name('assignments.store');
        Route::get('/assignments/{assignment}/students/{student}/attempts', [\App\Http\Controllers\Teacher\AssignmentController::class, 'attemptMonitor'])->name('assignments.attempt-monitor');
        Route::get('/assignments/{assignment}/students/{student}', [\App\Http\Controllers\Teacher\AssignmentController::class, 'studentAttempt'])->name('assignments.students.show');
        Route::get('/assignments/{assignment}/export.csv', [\App\Http\Controllers\Teacher\AssignmentController::class, 'exportCsv'])->name('assignments.export.csv');
        Route::get('/assignments/{assignment}/export/print', [\App\Http\Controllers\Teacher\AssignmentController::class, 'exportPrint'])->name('assignments.export.print');
        Route::get('/assignments/{assignment}/analysis', [\App\Http\Controllers\Teacher\AssignmentController::class, 'analysisData'])->name('assignments.analysis');
        Route::get('/assignments/{assignment}/analysis/export.json', [\App\Http\Controllers\Teacher\AssignmentController::class, 'exportAnalysisJson'])->name('assignments.analysis.export.json');
        Route::get('/assignments/{assignment}/questions/{question}/inspection', [\App\Http\Controllers\Teacher\AssignmentController::class, 'questionInspection'])->name('assignments.question-inspection');
        Route::get('/assignments/{assignment}/attempts/answers/{userAnswer}/preview', [\App\Http\Controllers\Teacher\AssignmentController::class, 'questionPreview'])->name('assignments.attempt-question-preview');
        Route::get('/assignments/{assignment}', [\App\Http\Controllers\Teacher\AssignmentController::class, 'show'])->name('assignments.show');
        Route::put('/assignments/{assignment}', [\App\Http\Controllers\Teacher\AssignmentController::class, 'update'])->name('assignments.update');
        Route::post('/assignments/{assignment}/publish', [\App\Http\Controllers\Teacher\AssignmentController::class, 'publish'])->name('assignments.publish');
        Route::post('/assignments/{assignment}/close', [\App\Http\Controllers\Teacher\AssignmentController::class, 'close'])->name('assignments.close');
        Route::post('/assignments/{assignment}/reopen', [\App\Http\Controllers\Teacher\AssignmentController::class, 'reopen'])->name('assignments.reopen');
        Route::post('/assignments/{assignment}/update-version', [\App\Http\Controllers\Teacher\AssignmentController::class, 'updateVersion'])->name('assignments.update-version');
        Route::delete('/assignments/{assignment}', [\App\Http\Controllers\Teacher\AssignmentController::class, 'destroy'])->name('assignments.destroy');

        Route::get('/exam-sessions', [\App\Http\Controllers\Teacher\ExamSessionController::class, 'index'])->name('exam-sessions.index');
        Route::post('/exam-sessions', [\App\Http\Controllers\Teacher\ExamSessionController::class, 'store'])->name('exam-sessions.store');
        Route::get('/exam-sessions/{examSession}', [\App\Http\Controllers\Teacher\ExamSessionController::class, 'show'])->name('exam-sessions.show');
        Route::delete('/exam-sessions/{examSession}', [\App\Http\Controllers\Teacher\ExamSessionController::class, 'destroy'])->name('exam-sessions.destroy');
        Route::post('/exam-sessions/{examSession}/update-version', [\App\Http\Controllers\Teacher\ExamSessionController::class, 'updateVersion'])->name('exam-sessions.update-version');
        Route::put('/exam-sessions/{examSession}/status', [\App\Http\Controllers\Teacher\ExamSessionController::class, 'updateStatus'])->name('exam-sessions.status.update');
        Route::delete('/exam-sessions/{examSession}/attempts/{userTest}', [\App\Http\Controllers\Teacher\ExamSessionController::class, 'destroyAttempt'])->name('exam-sessions.attempts.destroy');
        Route::post('/exam-sessions/{examSession}/attempts/{userTest}/force-submit', [\App\Http\Controllers\Teacher\ExamSessionController::class, 'forceSubmit'])->name('exam-sessions.attempts.force-submit');
        Route::get('/exam-sessions/{examSession}/live-status', [\App\Http\Controllers\Teacher\ExamSessionController::class, 'liveStatus'])->name('exam-sessions.live-status');
        Route::get('/exam-sessions/{examSession}/export.csv', [\App\Http\Controllers\Teacher\ExamSessionController::class, 'exportCsv'])->name('exam-sessions.export.csv');
        Route::get('/exam-sessions/{examSession}/attempts/{userTest}', [\App\Http\Controllers\Teacher\ExamSessionController::class, 'showAttempt'])->name('exam-sessions.attempts.show');
        Route::get('/exam-sessions/{examSession}/answers/{userAnswer}/preview', [\App\Http\Controllers\Teacher\ExamSessionController::class, 'questionPreview'])->name('exam-sessions.attempts.question-preview');
    });
});

Route::middleware(['auth', 'verified', 'role:admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/teacher-applications', [\App\Http\Controllers\Admin\TeacherApplicationController::class, 'index'])->name('teacher-applications.index');
    Route::post('/teacher-applications/{teacher}', [\App\Http\Controllers\Admin\TeacherApplicationController::class, 'decide'])->name('teacher-applications.decide');
    Route::post('/test-library/reorder', [\App\Http\Controllers\Admin\TestController::class, 'reorderLibrary'])->name('test-library.reorder');
    Route::post('/test-library/bulk', [\App\Http\Controllers\Admin\TestController::class, 'bulkUpdateLibrary'])->name('test-library.bulk');
    Route::patch('/test-library/{test}', [\App\Http\Controllers\Admin\TestController::class, 'updateLibraryMetadata'])->name('test-library.update');
});

// Verified Engine routes
Route::middleware(['auth', 'verified'])->prefix('engine')->group(function () {
    Route::get('/unavailable', function () {
        return view('engine.mobile-blocked');
    })->name('engine.mobile-blocked');

    Route::get('/session/{ulid?}', [SessionController::class, 'show'])->middleware(\App\Http\Middleware\RecordHomeOpening::class)->name('engine.session');
    Route::get('/session/{test_ulid}/teacher-preview', [SessionController::class, 'teacherPreview'])->name('engine.teacher-preview');
    Route::get('/submit-status/{ulid}', [SubmissionController::class, 'checkStatus'])->name('engine.submit-status');

    Route::get('/test/{test_id}/attempt-options', [AttemptController::class, 'attemptOptions'])->name('engine.test.attempt-options');
    Route::post('/test/start/{test_id}', [AttemptController::class, 'startTest'])->name('engine.test.start');
    Route::post('/test/{test_id}/merge-sections', [AttemptController::class, 'mergeSections'])->name('engine.test.merge-sections');
    Route::get('/test/timing', [AnswerController::class, 'timing'])->name('engine.test.timing');
      Route::post('/test/control', [AnswerController::class, 'control'])->name('engine.test.control');
    Route::post('/test/autosave-module', [AnswerController::class, 'autosave'])
        ->middleware('throttle:60,1')
        ->name('engine.test.autosave-module');
    Route::post('/test/resume-break', [AnswerController::class, 'resumeBreak'])->name('engine.test.resume-break');
    Route::post('/test/submit-module', [SubmissionController::class, 'submit'])->name('engine.test.submit-module');
});

// Verified Admin/Teacher routes
Route::middleware(['auth', 'verified', 'role:admin,teacher', 'teacher.approved'])->prefix('admin')->name('home-dashboard.')->group(function () {
    Route::get('/teacher/test-builder', [\App\Http\Controllers\Admin\TestBuilderController::class, 'index'])->name('index');
    Route::get('/teacher/test-builder/snapshot', [\App\Http\Controllers\Admin\TestBuilderController::class, 'snapshot'])->name('snapshot');
    Route::get('/recycle-bin', [\App\Http\Controllers\Admin\RecycleBinController::class, 'index'])->name('recycle-bin.index');
    Route::post('/recycle-bin/batch-restore', [\App\Http\Controllers\Admin\RecycleBinController::class, 'batchRestore'])->name('recycle-bin.batch-restore');
    Route::post('/recycle-bin/batch-delete', [\App\Http\Controllers\Admin\RecycleBinController::class, 'batchDestroy'])->name('recycle-bin.batch-delete');
    Route::delete('/recycle-bin', [\App\Http\Controllers\Admin\RecycleBinController::class, 'destroyAll'])->name('recycle-bin.destroy-all');
    Route::delete('/recycle-bin/{type}/{id}', [\App\Http\Controllers\Admin\RecycleBinController::class, 'destroy'])
        ->whereIn('type', ['test', 'section', 'module', 'question'])
        ->name('recycle-bin.destroy');
    Route::post('/recycle-bin/{type}/{id}/restore', [\App\Http\Controllers\Admin\RecycleBinController::class, 'restore'])
        ->whereIn('type', ['test', 'section', 'module', 'question'])
        ->name('recycle-bin.restore');

    Route::get('/question-reports', [\App\Http\Controllers\QuestionReportController::class, 'index'])->name('question-reports.index');
    Route::patch('/question-reports/{questionReport}', [\App\Http\Controllers\QuestionReportController::class, 'decide'])->name('question-reports.decide');

    // Questions list and search
    Route::get('/questions/list', [\App\Http\Controllers\Admin\QuestionController::class, 'index'])->name('questions.list');
    Route::get('/questions/search', [\App\Http\Controllers\Admin\QuestionController::class, 'search'])->name('questions.search');
    Route::get('/questions/export', [\App\Http\Controllers\Admin\QuestionController::class, 'export'])->name('questions.export');
    Route::post('/questions/batch-update', [\App\Http\Controllers\Admin\QuestionController::class, 'batchUpdate'])->name('questions.batch-update');
    Route::post('/questions/batch-delete', [\App\Http\Controllers\Admin\QuestionController::class, 'batchDestroy'])->name('questions.batch-delete');
    Route::post('/questions/batch-attach', [\App\Http\Controllers\Admin\QuestionController::class, 'batchAttach'])->name('questions.batch-attach');
    Route::post('/questions/batch-detach', [\App\Http\Controllers\Admin\QuestionController::class, 'batchDetach'])->name('questions.batch-detach');
    Route::post('/questions/bulk-zip-preview', [\App\Http\Controllers\Admin\QuestionController::class, 'bulkPreviewZip'])->name('questions.bulk-zip-preview');
    Route::get('/questions/zip-preview-media/{token}/{filename}', [\App\Http\Controllers\Admin\QuestionController::class, 'serveZipPreviewMedia'])->name('questions.zip-preview-media');
    Route::get('/questions/{id}', [\App\Http\Controllers\Admin\QuestionController::class, 'show'])->name('questions.show');
    Route::put('/questions/{id}', [\App\Http\Controllers\Admin\QuestionController::class, 'update'])->name('questions.update');
    Route::delete('/questions/{id}/detach', [\App\Http\Controllers\Admin\QuestionController::class, 'detach'])->name('questions.detach');
    Route::delete('/questions/{id}', [\App\Http\Controllers\Admin\QuestionController::class, 'destroy'])->name('questions.delete');

    Route::post('/questions/bulk', [\App\Http\Controllers\Admin\QuestionController::class, 'bulkStore'])->name('questions.bulk-store');
    Route::post('/questions/bulk-preview', [\App\Http\Controllers\Admin\QuestionController::class, 'bulkPreview'])->name('questions.bulk-preview');
    Route::post('/questions/bulk-csv', [\App\Http\Controllers\Admin\QuestionController::class, 'bulkStoreCsv'])->name('questions.bulk-csv-store');
    Route::post('/questions/bulk-csv-preview', [\App\Http\Controllers\Admin\QuestionController::class, 'bulkPreviewCsv'])->name('questions.bulk-csv-preview');
    Route::post('/questions/bulk-zip', [\App\Http\Controllers\Admin\QuestionController::class, 'bulkStoreZip'])->name('questions.bulk-zip');
    Route::post('/questions/render-preview', [\App\Http\Controllers\Admin\QuestionController::class, 'renderPreview'])->name('questions.render-preview');
    Route::post('/questions/attach', [\App\Http\Controllers\Admin\QuestionController::class, 'attach'])->name('questions.attach');

    // Tests
    Route::get('/tests/search', [\App\Http\Controllers\Admin\TestController::class, 'search'])->name('tests.search');
    Route::post('/tests/batch-status', [\App\Http\Controllers\Admin\TestController::class, 'batchStatus'])->name('tests.batch-status');
    Route::post('/tests/batch-delete', [\App\Http\Controllers\Admin\TestController::class, 'batchDestroy'])->name('tests.batch-delete');
    Route::get('/tests/{id}/export', [\App\Http\Controllers\Admin\TestController::class, 'export'])->name('tests.export');
    Route::get('/tests/{test}/versions', [\App\Http\Controllers\Admin\TestController::class, 'versions'])->name('tests.versions');
    Route::post('/tests', [\App\Http\Controllers\Admin\TestController::class, 'store'])->name('tests.store');
    Route::put('/tests/{id}', [\App\Http\Controllers\Admin\TestController::class, 'update'])->name('tests.update');
    Route::delete('/tests/{id}', [\App\Http\Controllers\Admin\TestController::class, 'destroy'])->name('tests.delete');
    Route::get('/teachers/search', [\App\Http\Controllers\Admin\TestShareController::class, 'searchTeachers'])->name('teachers.search');
    Route::get('/tests/{test}/shares', [\App\Http\Controllers\Admin\TestShareController::class, 'index'])->name('tests.shares.index');
    Route::get('/tests/{test}/shareable-classes', [\App\Http\Controllers\Admin\TestShareController::class, 'shareableClasses'])->name('tests.shareable-classes');
    Route::post('/tests/{test}/shares', [\App\Http\Controllers\Admin\TestShareController::class, 'store'])->name('tests.shares.store');
    Route::post('/tests/{test}/shares/class', [\App\Http\Controllers\Admin\TestShareController::class, 'storeForClass'])->name('tests.shares.class');
    Route::delete('/tests/{test}/shares/{teacher}', [\App\Http\Controllers\Admin\TestShareController::class, 'destroy'])->name('tests.shares.destroy');
    Route::post('/tests/generate-full', [\App\Http\Controllers\Admin\TestStructureController::class, 'generateFullSat'])->name('tests.generate-full');
    Route::post('/tests/generate-configured', [\App\Http\Controllers\Admin\TestStructureController::class, 'generateConfigured'])->name('tests.generate-configured');
    Route::post('/tests/{id}/clone', [\App\Http\Controllers\Admin\TestStructureController::class, 'cloneTest'])->name('tests.clone');
    Route::post('/tests/{test}/convert-to-normal', [\App\Http\Controllers\Admin\TestStructureController::class, 'convertToNormal'])->name('tests.convert-to-normal');
    Route::post('/tests/{test}/score-conversions', [\App\Http\Controllers\Admin\ScoreConversionController::class, 'store'])->name('tests.score-conversions.store');
    Route::post('/score-conversions/{scoreConversionSet}/approve', [\App\Http\Controllers\Admin\ScoreConversionController::class, 'approve'])->name('score-conversions.approve');
    Route::get('/tests/reusable-content', [\App\Http\Controllers\Admin\ReusableContentController::class, 'catalog'])->name('tests.reusable-content');
    Route::post('/sections/{section}/derive-test', [\App\Http\Controllers\Admin\ReusableContentController::class, 'deriveSection'])->name('sections.derive-test');
    Route::post('/modules/{module}/derive-test', [\App\Http\Controllers\Admin\ReusableContentController::class, 'deriveModule'])->name('modules.derive-test');
    Route::post('/sections/{section}/reuse', [\App\Http\Controllers\Admin\ReusableContentController::class, 'reuseSection'])->name('sections.reuse');
    Route::post('/modules/{module}/reuse', [\App\Http\Controllers\Admin\ReusableContentController::class, 'reuseModule'])->name('modules.reuse');

    // Sections
    Route::get('/sections/search', [\App\Http\Controllers\Admin\SectionController::class, 'search'])->name('sections.search');
    Route::post('/sections', [\App\Http\Controllers\Admin\SectionController::class, 'store'])->name('sections.store');
    Route::put('/sections/{id}', [\App\Http\Controllers\Admin\SectionController::class, 'update'])->name('sections.update');
    Route::delete('/sections/{id}', [\App\Http\Controllers\Admin\SectionController::class, 'destroy'])->name('sections.delete');

    // Modules
    Route::get('/modules/search', [\App\Http\Controllers\Admin\ModuleController::class, 'search'])->name('modules.search');
    Route::post('/modules/batch-update', [\App\Http\Controllers\Admin\ModuleController::class, 'batchUpdate'])->name('modules.batch-update');
    Route::post('/modules/batch-delete', [\App\Http\Controllers\Admin\ModuleController::class, 'batchDestroy'])->name('modules.batch-delete');
    Route::post('/modules', [\App\Http\Controllers\Admin\ModuleController::class, 'store'])->name('modules.store');
    Route::put('/modules/{id}/reorder-questions', [\App\Http\Controllers\Admin\ModuleController::class, 'reorderQuestions'])->name('modules.reorder-questions');
    Route::get('/modules/{id}/export', [\App\Http\Controllers\Admin\ModuleController::class, 'export'])->name('modules.export');
    Route::match(['put', 'patch'], '/modules/{id}', [\App\Http\Controllers\Admin\ModuleController::class, 'update'])->name('modules.update');
    Route::delete('/modules/{id}', [\App\Http\Controllers\Admin\ModuleController::class, 'destroy'])->name('modules.delete');
    Route::post('/modules/{id}/clone', [\App\Http\Controllers\Admin\TestStructureController::class, 'cloneModule'])->name('modules.clone');

    // Media
    Route::post('/media/upload', [\App\Http\Controllers\Admin\MediaController::class, 'upload'])->name('media.upload');
});

if (app()->environment('local')) {
    Route::get('/dev/ui-kit', fn () => view('dev.ui-kit'))->name('dev.ui-kit');
    Route::get('/dev/login-student3', function() {
        auth()->login(\App\Models\User::where('email', 'student3@gmail.com')->first());
        return redirect()->route('student.progress');
    });
}
