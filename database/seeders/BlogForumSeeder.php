<?php

namespace Database\Seeders;

use App\Models\BlogPost;
use App\Models\ForumReply;
use App\Models\ForumThread;
use App\Models\User;
use Illuminate\Database\Seeder;

class BlogForumSeeder extends Seeder
{
    public function run(): void
    {
        $teachers = User::where('role', 'teacher')
            ->where('teacher_approval_status', 'approved')
            ->inRandomOrder()
            ->limit(3)
            ->get();

        if ($teachers->isEmpty()) {
            $teachers = User::factory(2)->teacher()->create();
        }

        $posts = [
            [
                'title' => '5 Warm-Up Drills Before Every Practice Test',
                'category' => 'Study Habits',
                'excerpt' => 'A 10-minute routine that settles your pacing and reading focus before the Module 1 clock starts.',
                'body' => <<<'MD'
Jumping straight into a full adaptive test cold often costs students their first three questions. Use a short, repeatable warm-up so Module 1 feels familiar from question one.

## 1. Two-minute punctuation scan
Skim three past transitions or punctuation misses and name the rule before checking the answer choice.

## 2. Three mental math estimations
Before touching Desmos, estimate one linear slope, one percentage change, and one quadratic vertex like $f(x) = a(x - h)^2 + k$.

## 3. Set your skip threshold
Decide ahead of time: if a problem stalls past 75 seconds, **flag it**, enter your best elimination, and keep moving.
MD,
            ],
            [
                'title' => 'Why Process of Elimination Beats Guessing Under Time Pressure',
                'category' => 'Reading & Writing',
                'excerpt' => 'How spotting three specific wrong-answer traps raises Reading & Writing accuracy without rereading the passage.',
                'body' => <<<'MD'
On Digital SAT Reading & Writing, correct answers are deliberately understated while wrong choices look persuasive at a glance.

## Common wrong-answer traps
- **Too extreme:** words like *always*, *proves*, or *impossible* rarely match cautious academic claims.
- **Right idea, wrong scope:** true facts about the topic that the short passage never actually supports.
- **Flipped cause:** reversing which variable caused the outcome in a science blurb.

Cross out what fails first; choosing between two remaining options is twice as fast and far more reliable.
MD,
            ],
            [
                'title' => 'Desmos Shortcuts Students Miss on Digital SAT Math',
                'category' => 'Math',
                'excerpt' => 'Three built-in graphing calculator habits for systems of equations, regressions, and parameter sliders.',
                'body' => <<<'MD'
The built-in Desmos graphing calculator is available on both Math modules. Save algebraic steps for questions where a quick graph or slider gives instant verification.

## High-value habits
1. **Systems & intersections:** Graph both equations directly, such as $2x + 3y = 18$ and $y = x - 4$, then click the intersection point.
2. **Constants with sliders:** When a question asks for $k$ so that $kx^2 - 6x + 3 = 0$ has one real solution, add a slider for $k$ or check the discriminant $b^2 - 4ac = 0$.
3. **Table regressions:** Enter two or more points into a Desmos table and run $y_1 \sim mx_1 + b$ to verify linear models in seconds.
MD,
            ],
            [
                'title' => 'How to Read a Score Report Like a Coach',
                'category' => 'Test Strategy',
                'excerpt' => 'Turn your latest score report, pacing bands, and mistake tags into a concrete two-week study plan.',
                'body' => <<<'MD'
A score report is only useful if it changes what you practice next. Look past the headline total and inspect three signals together.

## What to review first
- **Module 1 vs. Module 2 accuracy:** Early careless misses in Module 1 carry an outsized impact on adaptive routing.
- **Pacing outliers:** Sort for questions that took over 120 seconds and still missed.
- **Mistake reflection tags:** Separate *conceptual gaps* from *misread stems*—each requires a different fix.
MD,
            ],
            [
                'title' => 'Pacing 101: Protecting Your Module From One Stubborn Question',
                'category' => 'Test Strategy',
                'excerpt' => 'A checkpoint schedule for 27-question Reading & Writing and 22-question Math modules.',
                'body' => <<<'MD'
Every adaptive module rewards steady momentum over perfection on a single hard item.

## Practical checkpoints
- **Reading & Writing (32 minutes / 27 questions):** Aim to reach question 15 with at least 15 minutes left.
- **Math (35 minutes / 22 questions):** Aim to finish the first 12 questions within 16 minutes so harder late items get room.

Use the Mark for Review flag liberally and return with a clear head.
MD,
            ],
            [
                'title' => 'Standard English Conventions: The Clauses & Punctuation Checklist',
                'category' => 'Reading & Writing',
                'excerpt' => 'A clean decision tree for semicolons, colons, dashes, and comma splices on the Digital SAT.',
                'body' => <<<'MD'
Standard English Conventions questions test structure, not style. Start every question by identifying independent clauses.

## The clause test
- **Independent + Independent:** Use a period, semicolon, or comma + FANBOYS conjunction.
- **Independent + Explanation/List:** A colon or single dash works cleanly when what comes before the punctuation can stand alone as a sentence.
- **Nonessential modifier:** Pair two commas or two dashes—never mix one comma with one dash.
MD,
            ],
        ];

        foreach ($posts as $i => $post) {
            BlogPost::create([
                'teacher_id' => $teachers[$i % $teachers->count()]->id,
                'title' => $post['title'],
                'category' => $post['category'],
                'excerpt' => $post['excerpt'],
                'body' => $post['body'],
                'published_at' => now()->subDays(count($posts) - $i),
            ]);
        }

        $students = User::where('role', 'student')->inRandomOrder()->limit(6)->get();
        if ($students->isEmpty()) {
            $students = User::factory(4)->create();
        }

        $threads = [
            [
                'author' => $teachers->first(),
                'category' => 'General',
                'title' => 'Welcome to the Forum: How to Get Fast, Helpful Answers',
                'body' => <<<'MD'
Share what you already tried and where you got stuck so instructors and classmates can pinpoint the exact step.

- Include the **section** (R&W or Math) and topic.
- Wrap equations in `$...$` like `$3x - 7 = 14$` for clean math formatting.
MD,
                'is_pinned' => true,
                'replies' => [
                    ['author' => $students->first(), 'body' => 'Thanks! Super helpful to know we can write LaTeX math directly in our questions.', 'accept' => false],
                ],
            ],
            [
                'author' => $students->first(),
                'category' => 'Math',
                'title' => 'Why does $kx^2 + 8x + 4 = 0$ have exactly one solution when $k = 4$?',
                'body' => 'I tried factoring first and got stuck whenever $k$ is unknown. Is there a faster way to solve for $k$ without guessing numbers?',
                'is_pinned' => false,
                'replies' => [
                    [
                        'author' => $teachers->first(),
                        'body' => <<<'MD'
Use the discriminant $b^2 - 4ac = 0$ whenever a quadratic has **exactly one real solution**.

Here $a = k$, $b = 8$, and $c = 4$:

$$8^2 - 4(k)(4) = 0 \implies 64 - 16k = 0 \implies k = 4$$
MD,
                        'accept' => true,
                    ],
                ],
            ],
            [
                'author' => $students->last(),
                'category' => 'Reading & Writing',
                'title' => 'How do you tell a transition question wants "Nevertheless" vs. "Consequently"?',
                'body' => 'Both sound smooth when I read the sentence aloud, especially in science passages. What should I check between the two sentences?',
                'is_pinned' => false,
                'replies' => [
                    [
                        'author' => $teachers->last(),
                        'body' => 'Read the sentence **before** and the sentence **after** the blank without looking at the choices, and label their relationship first: *contrast* (`Nevertheless`) vs. *cause-and-effect* (`Consequently`). If the second claim surprises or pushes back against the first, pick contrast.',
                        'accept' => true,
                    ],
                    [
                        'author' => $students->first(),
                        'body' => 'Covering the choices before predicting the relationship fixed half my mistakes in Module 1!',
                        'accept' => false,
                    ],
                ],
            ],
            [
                'author' => $students->first(),
                'category' => 'General',
                'title' => 'How many full-length practice tests should I take in the final 3 weeks?',
                'body' => 'I already finished two full adaptive tests and reviewed my error log. Should I do one every two days or space them out?',
                'is_pinned' => false,
                'replies' => [],
            ],
            [
                'author' => $students->last(),
                'category' => 'Off-topic',
                'title' => 'What snacks or break routine keep your energy steady during the 10-minute break?',
                'body' => 'I always lose momentum halfway through Math Module 1. Curious what works for everyone else between sections.',
                'is_pinned' => false,
                'replies' => [],
            ],
        ];

        foreach ($threads as $offset => $item) {
            $createdAt = now()->subHours((count($threads) - $offset) * 6);
            $thread = ForumThread::create([
                'user_id' => $item['author']->id,
                'title' => $item['title'],
                'body' => $item['body'],
                'category' => $item['category'],
                'is_pinned' => $item['is_pinned'],
                'last_activity_at' => $createdAt,
            ]);
            $thread->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->saveQuietly();

            $lastActivity = $createdAt;
            $acceptedReplyId = null;

            foreach ($item['replies'] as $rIndex => $replyItem) {
                $replyTime = $createdAt->copy()->addMinutes(($rIndex + 1) * 35);
                $reply = ForumReply::create([
                    'thread_id' => $thread->id,
                    'user_id' => $replyItem['author']->id,
                    'body' => $replyItem['body'],
                ]);
                $reply->forceFill(['created_at' => $replyTime, 'updated_at' => $replyTime])->saveQuietly();
                $lastActivity = $replyTime;

                if (! empty($replyItem['accept'])) {
                    $acceptedReplyId = $reply->id;
                }
            }

            $thread->updateMetadataSilently([
                'accepted_reply_id' => $acceptedReplyId,
                'last_activity_at' => $lastActivity,
            ]);
        }
    }
}
