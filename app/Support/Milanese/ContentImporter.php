<?php

namespace App\Support\Milanese;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class ContentImporter
{
    public function read(): array
    {
        return json_decode(file_get_contents(config('milanese.content_file')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function validate(array $catalog): array
    {
        $errors = [];
        $records = $catalog['records'] ?? [];
        $ids = [];
        $fingerprints = [];
        $lemmas = [];
        $sources = array_column($catalog['sources'] ?? [], null, 'id');
        foreach ($records as $record) {
            $id = $record['id'] ?? '';
            if (! preg_match('/^[a-z0-9][a-z0-9.-]{2,99}$/', $id) || isset($ids[$id])) {
                $errors[] = "ID non valido o duplicato: {$id}";
            }
            $ids[$id] = $record;
            if (($record['kind'] ?? '') === 'vocabulary') {
                $lemma = mb_strtolower(trim($record['body']['milanese'] ?? ''));
                if (isset($lemmas[$lemma])) {
                    $errors[] = "Lemma duplicato: {$id}";
                }
                $lemmas[$lemma] = true;
            }
            if (! in_array($record['kind'] ?? '', ['unit', 'lesson', 'exercise', 'vocabulary', 'grammar', 'idiom', 'dialogue'], true)) {
                $errors[] = "Tipo non valido: {$id}";
            }
            $body = $record['body'] ?? [];
            if (! empty($record['published'])) {
                if (($body['review_status'] ?? null) !== 'verified' || empty($body['source_refs'])) {
                    $errors[] = "Contenuto non verificato: {$id}";
                }
                foreach ($body['source_refs'] ?? [] as $source) {
                    if (! isset($sources[$source]) || ($sources[$source]['consulted'] ?? false) !== true) {
                        $errors[] = "Fonte sconosciuta: {$id}";
                    }
                }
            }
            if (($record['kind'] ?? '') === 'exercise') {
                if (! in_array($body['type'] ?? '', AnswerChecker::TYPES, true) || empty($body['prompt']) || empty($body['answers']) || empty($body['explanation'])) {
                    $errors[] = "Esercizio incompleto: {$id}";
                }
                $fingerprint = hash('sha256', json_encode([$body['type'] ?? '', $body['prompt'] ?? '', $body['answers'] ?? []], JSON_UNESCAPED_UNICODE));
                if (isset($fingerprints[$fingerprint])) {
                    $errors[] = "Esercizio duplicato: {$id}";
                }
                $fingerprints[$fingerprint] = true;
                $options = $body['options'] ?? [];
                $checker = new AnswerChecker;
                $normalized = array_map(fn ($option) => $checker->normalize((string) $option), $options);
                if ($options && (count($options) < 2 || count(array_unique($normalized)) !== count($options))) {
                    $errors[] = "Opzioni ambigue: {$id}";
                }
                if ($options && count(array_filter($options, fn ($option) => $checker->correct($body, $option))) !== 1) {
                    $errors[] = "Scelta senza risposta univoca: {$id}";
                }
                if (($body['type'] ?? '') === 'order' && empty($body['tokens'])) {
                    $errors[] = "Parole mancanti: {$id}";
                }
            }
            if (($record['kind'] ?? '') === 'vocabulary' && (empty($body['milanese']) || empty($body['italian']) || empty($body['register']))) {
                $errors[] = "Voce incompleta: {$id}";
            }
        }
        foreach ($records as $record) {
            $id = $record['id'];
            if (! empty($record['parent_id']) && ! isset($ids[$record['parent_id']])) {
                $errors[] = "Riferimento padre mancante: {$id}";
            }
            $body = $record['body'];
            if (! empty($record['published'])) {
                $required = match ($record['kind']) {
                    'grammar' => ['title', 'text', 'examples'],
                    'idiom' => ['milanese', 'italian', 'text'],
                    'dialogue' => ['title', 'lines'],
                    'unit' => ['title'],
                    default => [],
                };
                foreach ($required as $field) {
                    if (empty($body[$field])) {
                        $errors[] = "Contenuto incompleto ({$field}): {$id}";
                    }
                }
                if ($record['kind'] === 'dialogue') {
                    foreach ($body['lines'] ?? [] as $line) {
                        if (empty($line['speaker']) || empty($line['milanese']) || empty($line['italian'])) {
                            $errors[] = "Dialogo incompleto: {$id}";
                        }
                    }
                    if (count($body['lines'] ?? []) < 2) {
                        $errors[] = "Dialogo troppo breve: {$id}";
                    }
                }
            }
            if ($record['kind'] === 'lesson' && ! empty($record['published'])) {
                $required = ['title', 'objective', 'theory', 'summary', 'vocabulary_ids', 'exercise_ids'];
                if (empty($body['unit_test'])) {
                    array_push($required, 'examples', 'pronunciation');
                }
                foreach ($required as $key) {
                    if (empty($body[$key])) {
                        $errors[] = "Lezione incompleta ({$key}): {$id}";
                    }
                }
                $exerciseIds = $body['exercise_ids'] ?? [];
                if (count($exerciseIds) < 10 || count($exerciseIds) > 15 || count(array_unique($exerciseIds)) !== count($exerciseIds)) {
                    $errors[] = "Numero esercizi non valido: {$id}";
                }
                foreach ($exerciseIds as $exerciseId) {
                    if (($ids[$exerciseId]['kind'] ?? '') !== 'exercise' || ($ids[$exerciseId]['parent_id'] ?? '') !== $id) {
                        $errors[] = "Esercizio assegnato alla lezione sbagliata: {$id}";
                    }
                }
                foreach ($body['vocabulary_ids'] ?? [] as $wordId) {
                    if (($ids[$wordId]['kind'] ?? '') !== 'vocabulary') {
                        $errors[] = "Riferimento lessicale non valido: {$id}";
                    }
                }
                foreach (array_merge($exerciseIds, $body['vocabulary_ids'] ?? []) as $reference) {
                    if (! isset($ids[$reference]) || empty($ids[$reference]['published']) || ! in_array($ids[$reference]['kind'], ['exercise', 'vocabulary'], true)) {
                        $errors[] = "Riferimento didattico mancante: {$id}/{$reference}";
                    }
                }
            }
        }

        return array_values(array_unique($errors));
    }

    public function import(array $catalog): array
    {
        $errors = $this->validate($catalog);
        if ($errors) {
            throw new RuntimeException(implode("\n", $errors));
        }

        return DB::transaction(function () use ($catalog) {
            $version = hash('sha256', json_encode($catalog, JSON_UNESCAPED_UNICODE));
            $ids = [];
            foreach ($catalog['records'] as $record) {
                $ids[] = $record['id'];
                DB::table('milanese_contents')->updateOrInsert(['id' => $record['id']], [
                    'kind' => $record['kind'], 'parent_id' => $record['parent_id'] ?? null,
                    'position' => $record['position'] ?? 0, 'body' => json_encode($record['body'], JSON_UNESCAPED_UNICODE),
                    'search_text' => Str::lower(Str::ascii(implode(' ', array_filter([$record['body']['title'] ?? '', $record['body']['milanese'] ?? '', $record['body']['italian'] ?? ''])))),
                    'published' => $record['published'] ?? false, 'version' => $version, 'updated_at' => now(),
                ]);
            }
            // Retire missing content, never delete references or user progress.
            DB::table('milanese_contents')->when($ids, fn ($query) => $query->whereNotIn('id', $ids))->update(['published' => false]);

            return $this->counts();
        });
    }

    public function counts(): array
    {
        return DB::table('milanese_contents')->where('published', true)->selectRaw('kind, count(*) as total')->groupBy('kind')->pluck('total', 'kind')->map(fn ($n) => (int) $n)->all();
    }

    public function readiness(): array
    {
        $counts = $this->counts();
        $curriculumCounts = $counts;
        $curriculumCounts['vocabulary'] = DB::table('milanese_contents')->where('published', true)->where('kind', 'vocabulary')
            ->where(fn ($query) => $query->whereNull('body->scope')->orWhere('body->scope', 'curriculum'))->count();
        $lessons = DB::table('milanese_contents')->where('kind', 'lesson')->where('published', true)
            ->orderBy('position')->orderBy('id')->get(['parent_id', 'body'])
            ->each(fn ($lesson) => $lesson->body = json_decode($lesson->body, true));
        $tests = $lessons->filter(fn ($lesson) => ! empty($lesson->body['unit_test']))->count();
        $curriculumCounts['lesson'] = $lessons->count() - $tests;
        $curriculumCounts['unit_test'] = $tests;
        $targets = ['unit_test' => 12, 'unit' => 12, 'lesson' => 120, 'vocabulary' => 1000, 'exercise' => 1500, 'grammar' => 40, 'idiom' => 100, 'dialogue' => 50];
        $missing = [];
        foreach ($targets as $kind => $minimum) {
            if (($curriculumCounts[$kind] ?? 0) < $minimum) {
                $missing[$kind] = $minimum - ($curriculumCounts[$kind] ?? 0);
            }
        }
        $integrity = $this->validate($this->read());
        $units = DB::table('milanese_contents')->where('kind', 'unit')->where('published', true)->pluck('id');
        $lessonsByUnit = $lessons->groupBy('parent_id');
        foreach ($units as $unit) {
            $unitLessons = $lessonsByUnit->get($unit, collect());
            $unitTests = $unitLessons->filter(fn ($lesson) => ! empty($lesson->body['unit_test']));
            if ($unitLessons->count() - $unitTests->count() !== 10) {
                $integrity[] = 'L’unità '.$unit.' deve contenere 10 lezioni complete.';
            }
            if ($unitTests->count() !== 1 || $unitLessons->last() !== $unitTests->first()) {
                $integrity[] = 'L’unità '.$unit.' deve terminare con un solo test finale.';
            }
        }

        return ['ready' => ! $missing && ! $integrity, 'counts' => $counts, 'curriculum_counts' => $curriculumCounts, 'missing' => $missing, 'integrity' => $integrity];
    }
}
