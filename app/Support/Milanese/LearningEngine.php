<?php

namespace App\Support\Milanese;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LearningEngine
{
    private const INTERVALS = [1, 3, 7, 15, 30, 60];

    public function __construct(private AnswerChecker $checker) {}

    private function profile(int $userId): object
    {
        DB::table('milanese_profiles')->insertOrIgnore(['user_id' => $userId, 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('milanese_profiles')->where('user_id', $userId)->first();
    }

    public function content(string $id, ?string $kind = null): object
    {
        $row = DB::table('milanese_contents')->where('id', $id)->where('published', true)->when($kind, fn ($q) => $q->where('kind', $kind))->first();
        abort_unless($row, 404);
        $row->body = json_decode($row->body, true);

        return $row;
    }

    public function lessons(int $userId): array
    {
        $completed = DB::table('milanese_progress')->where('user_id', $userId)->whereNotNull('completed_at')->pluck('content_id')->all();
        $allowed = true;

        return DB::table('milanese_contents')->where('kind', 'lesson')->where('published', true)->orderBy('position')->orderBy('id')->get()->map(function ($row) use ($completed, &$allowed) {
            $body = json_decode($row->body, true);
            $done = in_array($row->id, $completed, true);
            $lesson = ['id' => $row->id, 'unit_id' => $row->parent_id, 'title' => $body['title'], 'objective' => $body['objective'], 'unit_test' => $body['unit_test'] ?? false, 'completed' => $done, 'unlocked' => $allowed || $done];
            $allowed = $allowed && $done;

            return $lesson;
        })->all();
    }

    public function dashboard(int $userId): array
    {
        $profile = $this->profile($userId);
        $today = now(config('milanese.timezone'))->toDateString();
        $activity = DB::table('milanese_activity')->where('user_id', $userId)->orderByDesc('day')->limit(366)->get();
        $daily = $activity->firstWhere('day', $today);
        $lessons = $this->lessons($userId);
        $unitTitles = DB::table('milanese_contents')->where('kind', 'unit')->where('published', true)
            ->pluck('body', 'id')->map(fn ($body) => json_decode($body, true)['title'])->all();
        $completed = count(array_filter($lessons, fn ($l) => $l['completed']));
        $due = DB::table('milanese_progress')->join('milanese_contents', 'milanese_contents.id', '=', 'milanese_progress.content_id')->where('user_id', $userId)->where('milanese_contents.kind', 'exercise')->where('milanese_contents.published', true)->where('next_review_at', '<=', now())->count();
        $words = DB::table('milanese_progress')->join('milanese_contents', 'milanese_contents.id', '=', 'milanese_progress.content_id')->where('user_id', $userId)->where('kind', 'vocabulary')->where('mastery', '>', 0)->count();
        $consolidated = DB::table('milanese_progress')->join('milanese_contents', 'milanese_contents.id', '=', 'milanese_progress.content_id')->where('user_id', $userId)->where('kind', 'vocabulary')->where('mastery', '>=', 4)->count();
        $totals = DB::table('milanese_activity')->where('user_id', $userId)->selectRaw('COALESCE(SUM(attempts),0) as attempts, COALESCE(SUM(correct),0) as correct, COALESCE(SUM(seconds),0) as seconds')->first();
        $attempts = $totals->attempts;
        $streak = $profile->last_study_on && $profile->last_study_on >= now(config('milanese.timezone'))->subDay()->toDateString() ? $profile->streak : 0;
        $difficult = DB::table('milanese_progress')->join('milanese_contents', 'milanese_contents.id', '=', 'milanese_progress.content_id')->where('user_id', $userId)->where('errors', '>', 0)->orderByDesc('errors')->limit(8)->get(['content_id', 'body', 'errors'])->map(fn ($r) => ['id' => $r->content_id, 'title' => json_decode($r->body, true)['prompt'] ?? json_decode($r->body, true)['milanese'] ?? $r->content_id, 'errors' => $r->errors]);
        $badges = [
            ['name' => 'Primo viaggio', 'icon' => '🚋', 'earned' => $completed >= 1],
            ['name' => 'Cento passi', 'icon' => '✨', 'earned' => $profile->xp >= 100],
            ['name' => 'Tre giorni insieme', 'icon' => '🌱', 'earned' => $profile->longest_streak >= 3],
            ['name' => 'Una settimana', 'icon' => '🗓️', 'earned' => $profile->longest_streak >= 7],
            ['name' => 'Parole solide', 'icon' => '📚', 'earned' => $consolidated >= 20],
        ];

        return ['profile' => ['xp' => $profile->xp, 'level' => 1 + intdiv($profile->xp, 250), 'streak' => $streak, 'longest_streak' => $profile->longest_streak, 'daily_goal' => $profile->daily_goal],
            'lessons' => $lessons, 'unit_titles' => $unitTitles, 'due' => $due, 'badges' => $badges, 'activity' => $activity,
            'today' => ['seconds' => $daily->seconds ?? 0, 'correct' => $daily->correct ?? 0, 'challenge_target' => 5],
            'stats' => ['completion' => count($lessons) ? round($completed / count($lessons) * 100) : 0, 'completed' => $completed, 'words' => $words, 'consolidated' => $consolidated, 'accuracy' => $attempts ? round($totals->correct / $attempts * 100) : 0, 'seconds' => (int) $totals->seconds, 'week_seconds' => $activity->where('day', '>=', now(config('milanese.timezone'))->subDays(6)->toDateString())->sum('seconds'), 'month_seconds' => $activity->where('day', '>=', now(config('milanese.timezone'))->startOfMonth()->toDateString())->sum('seconds')], 'difficult' => $difficult,
            'active_session' => DB::table('milanese_sessions')->where('user_id', $userId)->whereNull('completed_at')->orderByDesc('started_at')->value('id')];
    }

    public function start(int $userId, ?string $lessonId, bool $errorsOnly = false): array
    {
        $this->profile($userId);
        if ($lessonId) {
            $lesson = $this->content($lessonId, 'lesson');
            abort_unless(collect($this->lessons($userId))->firstWhere('id', $lessonId)['unlocked'] ?? false, 403, 'Completa prima la lezione precedente.');
            $openSession = DB::table('milanese_sessions')
                ->where('user_id', $userId)->where('lesson_id', $lessonId)
                ->whereNull('completed_at')->latest('started_at')->value('id');
            if ($openSession !== null) {
                return $this->session($userId, $openSession);
            }
            $ids = $lesson->body['exercise_ids'];
        } else {
            $ids = DB::table('milanese_progress')->join('milanese_contents', 'milanese_contents.id', '=', 'milanese_progress.content_id')->where('user_id', $userId)->where('kind', 'exercise')->where('published', true)->when($errorsOnly, fn ($q) => $q->where('errors', '>', 0), fn ($q) => $q->where('next_review_at', '<=', now()))->orderBy('next_review_at')->limit(15)->pluck('content_id')->all();
        }
        abort_unless(count($ids), 422, 'Non ci sono esercizi da ripassare.');
        $snapshot = ['exercises' => [], 'lesson' => null];
        foreach ($ids as $id) {
            $body = $this->content($id, 'exercise')->body;
            foreach ($body['vocabulary_ids'] ?? [] as $wordId) {
                $this->content($wordId, 'vocabulary');
            }
            $snapshot['exercises'][$id] = $body;
        }
        if ($lessonId) {
            $snapshot['lesson'] = $lesson->body;
            if (empty($lesson->body['unit_test'])) {
                $snapshot['lesson']['vocabulary'] = collect($lesson->body['vocabulary_ids'])->map(fn ($word) => $this->content($word, 'vocabulary')->body)->all();
            }
        }
        $id = (string) Str::uuid();
        DB::table('milanese_sessions')->insert(['id' => $id, 'user_id' => $userId, 'lesson_id' => $lessonId, 'queue' => json_encode(array_values($ids)), 'results' => '[]', 'snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE), 'started_at' => now(), 'last_answer_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return $this->session($userId, $id);
    }

    public function session(int $userId, string $id): array
    {
        $session = DB::table('milanese_sessions')->where('id', $id)->where('user_id', $userId)->first();
        abort_unless($session, 404);
        $queue = json_decode($session->queue, true);
        $results = json_decode($session->results, true);
        $snapshot = json_decode($session->snapshot, true);
        $exercise = null;
        if (! $session->completed_at) {
            $exercise = $snapshot['exercises'][$queue[$session->position]];
            unset($exercise['answers'], $exercise['explanation']);
        }
        $lesson = $snapshot['lesson'];
        if ($lesson) {
            unset($lesson['exercise_ids']);
        }
        $first = [];
        foreach ($results as $r) {
            $first[$r['exercise_id']] ??= $r['correct'];
        }
        $score = count($first) ? (int) round(count(array_filter($first)) / count($first) * 100) : 0;

        return ['id' => $session->id, 'position' => $session->position, 'total' => count($queue), 'exercise' => $exercise, 'lesson' => $lesson, 'completed' => (bool) $session->completed_at, 'xp' => $session->xp, 'seconds' => $session->seconds, 'score' => $score, 'passed' => $score >= 80, 'last_feedback' => $results ? end($results) : null];
    }

    public function answer(int $userId, string $id, int $position, mixed $answer, int $activeSeconds): array
    {
        return DB::transaction(function () use ($userId, $id, $position, $answer, $activeSeconds) {
            $session = DB::table('milanese_sessions')->where('id', $id)->where('user_id', $userId)->lockForUpdate()->first();
            abort_unless($session, 404);
            $profile = DB::table('milanese_profiles')->where('user_id', $userId)->lockForUpdate()->first();
            $results = json_decode($session->results, true);
            if ($position < $session->position) {
                return ['feedback' => $results[$position], 'session' => $this->session($userId, $id)];
            }
            abort_unless(! $session->completed_at && $position === $session->position, 409, 'La sessione è cambiata. Riaprila per riprendere.');
            $queue = json_decode($session->queue, true);
            $exerciseId = $queue[$position];
            $snapshot = json_decode($session->snapshot, true);
            $exercise = $snapshot['exercises'][$exerciseId];
            $correct = $this->checker->correct($exercise, $answer);
            $alreadySeen = collect($results)->where('exercise_id', $exerciseId)->count();
            if (! $correct && $alreadySeen < 2) {
                // Repeat after two other questions where possible, not a blocking punishment.
                array_splice($queue, min(count($queue), $position + 3), 0, [$exerciseId]);
            }
            $xp = $this->recordPractice($userId, $exerciseId, $correct, false);
            foreach (array_unique($exercise['vocabulary_ids'] ?? []) as $word) {
                $this->recordPractice($userId, $word, $correct, true);
            }
            $feedback = ['exercise_id' => $exerciseId, 'correct' => $correct, 'explanation' => $exercise['explanation'], 'accepted' => $exercise['answers'], 'xp' => $xp];
            $results[] = $feedback;
            $complete = $position + 1 >= count($queue);
            $seconds = min($activeSeconds, 120, max(0, (int) now()->diffInSeconds(CarbonImmutable::parse($session->last_answer_at), true)));
            if ($complete && $session->lesson_id) {
                $initial = [];
                foreach ($results as $r) {
                    $initial[$r['exercise_id']] ??= $r['correct'];
                }
                $passed = count(array_filter($initial)) / count($initial) >= .8;
                if ($passed) {
                    $done = DB::table('milanese_progress')->where('user_id', $userId)->where('content_id', $session->lesson_id)->first();
                    if (! $done?->completed_at) {
                        $xp += 40;
                    }
                    $this->recordPractice($userId, $session->lesson_id, true, true);
                    DB::table('milanese_progress')->where('user_id', $userId)->where('content_id', $session->lesson_id)->update(['completed_at' => now()]);
                }
            }
            $today = now(config('milanese.timezone'))->toDateString();
            $streak = $profile->last_study_on === $today ? $profile->streak : ($profile->last_study_on === now(config('milanese.timezone'))->subDay()->toDateString() ? $profile->streak + 1 : 1);
            DB::table('milanese_profiles')->where('user_id', $userId)->update(['xp' => $profile->xp + $xp, 'streak' => $streak, 'longest_streak' => max($profile->longest_streak, $streak), 'last_study_on' => $today, 'updated_at' => now()]);
            DB::table('milanese_activity')->insertOrIgnore(['user_id' => $userId, 'day' => $today]);
            DB::table('milanese_activity')->where('user_id', $userId)->where('day', $today)->incrementEach(['seconds' => $seconds, 'xp' => $xp, 'attempts' => 1, 'correct' => (int) $correct]);
            DB::table('milanese_sessions')->where('id', $id)->update(['queue' => json_encode($queue), 'results' => json_encode($results), 'position' => $position + 1, 'seconds' => $session->seconds + $seconds, 'xp' => $session->xp + $xp, 'last_answer_at' => now(), 'updated_at' => now(), 'completed_at' => $complete ? now() : null]);

            return ['feedback' => $feedback, 'session' => $this->session($userId, $id)];
        });
    }

    private function recordPractice(int $userId, string $id, bool $correct, bool $noXp): int
    {
        $key = ['user_id' => $userId, 'content_id' => $id];
        DB::table('milanese_progress')->insertOrIgnore($key + ['created_at' => now(), 'updated_at' => now()]);
        $progress = DB::table('milanese_progress')->where($key)->lockForUpdate()->first();
        $eligible = ! $progress->next_review_at || CarbonImmutable::parse($progress->next_review_at)->lessThanOrEqualTo(now());
        $stage = $correct ? ($eligible ? min(6, $progress->mastery + 1) : $progress->mastery) : 0;
        // Retry success does not erase the fact that an item needs a next-day review.
        $next = $correct ? ($eligible ? now()->addDays(self::INTERVALS[max(0, $stage - 1)]) : $progress->next_review_at) : now();
        $xp = $correct && ! $noXp ? ((int) $progress->correct === 0 ? 5 : ($eligible ? 2 : 0)) : 0;
        DB::table('milanese_progress')->where($key)->update(['attempts' => $progress->attempts + 1, 'correct' => $progress->correct + (int) $correct, 'errors' => $progress->errors + (int) ! $correct, 'mastery' => $stage, 'last_practised_at' => now(), 'next_review_at' => $next, 'updated_at' => now()]);

        return $xp;
    }
}
