<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Milanese\AnswerChecker;
use App\Support\Milanese\ContentImporter;
use App\Support\Milanese\LearningEngine;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MilaneseLearningTest extends TestCase
{
    use RefreshDatabase;

    private function learner(string $name = 'Luigi', bool $allowed = true): User
    {
        return User::forceCreate(['name' => $name, 'phone' => '390'.random_int(10000000, 99999999), 'password' => 'synthetic-only-password', 'role' => 'admin', 'category' => 'papa', 'is_active' => true, 'can_learn_milanese' => $allowed]);
    }

    private function fixture(): array
    {
        // Synthetic test data only. This is not a linguistic source or course material.
        $meta = ['review_status' => 'verified', 'source_refs' => ['test-fixture']];
        $records = [
            ['id' => 'test.unit', 'kind' => 'unit', 'published' => true, 'body' => $meta + ['title' => 'Synthetic test unit']],
            ['id' => 'test.word', 'kind' => 'vocabulary', 'published' => true, 'body' => $meta + ['milanese' => 'TEST-WORD', 'italian' => 'test-fixture', 'register' => 'synthetic test data']],
        ];
        for ($lesson = 1; $lesson <= 2; $lesson++) {
            $ids = [];
            for ($n = 1; $n <= 10; $n++) {
                $id = "test.exercise.{$lesson}.{$n}";
                $ids[] = $id;
                $records[] = ['id' => $id, 'kind' => 'exercise', 'parent_id' => "test.lesson.{$lesson}", 'published' => true, 'body' => $meta + ['type' => 'write', 'prompt' => "Synthetic question {$lesson}/{$n}", 'answers' => ['test-answer'], 'explanation' => 'Synthetic test feedback', 'vocabulary_ids' => ['test.word']]];
            }
            $records[] = ['id' => "test.lesson.{$lesson}", 'kind' => 'lesson', 'parent_id' => 'test.unit', 'position' => $lesson, 'published' => true, 'body' => $meta + ['title' => "Synthetic lesson {$lesson}", 'objective' => 'Test the engine', 'theory' => 'Synthetic test explanation', 'examples' => [['milanese' => 'TEST', 'italian' => 'TEST']], 'pronunciation' => 'Not linguistic material', 'summary' => 'Test summary', 'vocabulary_ids' => ['test.word'], 'exercise_ids' => $ids]];
        }

        return ['sources' => [['id' => 'test-fixture', 'consulted' => true]], 'records' => $records];
    }

    public function test_authentication_and_personal_permission_cover_every_endpoint(): void
    {
        $this->get(route('milanese'))->assertRedirect(route('login'));
        $other = $this->learner('Other administrator');
        $this->actingAs($other)->get(route('milanese'))->assertForbidden();
        $this->get(route('milanese.data'))->assertForbidden();
        $this->get(route('milanese.catalog', ['kind' => 'vocabulary']))->assertForbidden();
        $this->postJson(route('milanese.start'), [])->assertForbidden();
        $this->patchJson(route('milanese.preferences'), ['daily_goal' => 5])->assertForbidden();
        $this->putJson(route('milanese.favorite', 'test.word'), ['favorite' => true])->assertForbidden();
        $this->postJson('/impara-milanese/sessioni/unknown/risposte', [])->assertForbidden();
        $this->get('/impara-milanese/sessioni/unknown')->assertForbidden();
        $luigi = $this->learner('Luigi', false);
        $this->actingAs($luigi)->get(route('milanese'))->assertForbidden();
        $this->artisan('milanese:grant-owner')->assertSuccessful();
        $this->actingAs($luigi->fresh())->get(route('milanese'))->assertOk()->assertSee('data-vue-milanese', false);
        $this->get(route('milanese.data'))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertFalse($other->fresh()->can_learn_milanese);
    }

    public function test_answers_accept_typography_and_listed_variants_without_erasing_distinct_accents(): void
    {
        $checker = new AnswerChecker;
        $this->assertTrue($checker->correct(['type' => 'write', 'answers' => ["l'omm", 'variant']], '  L ’ OMM! '));
        $this->assertTrue($checker->correct(['type' => 'write', 'answers' => ['variant']], 'VARIANT'));
        $this->assertFalse($checker->correct(['type' => 'write', 'answers' => ['sì']], 'si'));
        $this->assertTrue($checker->correct(['type' => 'write', 'answers' => ['café']], "cafe\u{0301}"));
        $this->assertTrue($checker->correct(['type' => 'order', 'answers' => ['test order']], ['test', 'order']));
        $this->assertFalse($checker->correct(['type' => 'order', 'answers' => ['test order']], ['order', 'test']));
        $this->assertTrue($checker->correct(['type' => 'pairs', 'answers' => [['a' => 'x', 'b' => 'y']]], ['b' => 'y', 'a' => 'x']));
        $this->assertFalse($checker->correct(['type' => 'pairs', 'answers' => [['a' => 'x', 'b' => 'y']]], ['a' => 'x']));
        $this->assertTrue($checker->correct(['type' => 'boolean', 'answers' => ['true']], true));
    }

    public function test_import_is_idempotent_updates_content_and_preserves_user_progress(): void
    {
        $user = $this->learner();
        $importer = new ContentImporter;
        $catalog = $this->fixture();
        $importer->import($catalog);
        DB::table('milanese_progress')->insert(['user_id' => $user->id, 'content_id' => 'test.word', 'attempts' => 3, 'correct' => 2, 'errors' => 1, 'favorite' => true]);
        $catalog['records'][1]['body']['italian'] = 'updated-test';
        $importer->import($catalog);
        $this->assertSame(24, DB::table('milanese_contents')->count());
        $this->assertDatabaseHas('milanese_progress', ['user_id' => $user->id, 'content_id' => 'test.word', 'attempts' => 3, 'favorite' => true]);
        $catalog['records'] = [];
        $importer->import($catalog);
        $this->assertSame(0, DB::table('milanese_contents')->where('published', true)->count());
        $this->assertSame(1, DB::table('milanese_progress')->count());
    }

    public function test_incomplete_ambiguous_and_duplicated_lessons_are_rejected_before_import(): void
    {
        $catalog = $this->fixture();
        $catalog['records'][] = $catalog['records'][2];
        $catalog['records'][3]['body']['prompt'] = $catalog['records'][2]['body']['prompt'];
        $catalog['records'][4]['body']['options'] = ['test-answer', 'test-answer'];
        unset($catalog['records'][12]['body']['theory']);
        $errors = (new ContentImporter)->validate($catalog);
        $this->assertStringContainsString('duplicato', implode(' ', $errors));
        $this->assertStringContainsString('ambigue', implode(' ', $errors));
        $this->assertStringContainsString('incompleta', implode(' ', $errors));
        $this->assertSame(0, DB::table('milanese_contents')->count());
    }

    public function test_lessons_unlock_only_after_server_graded_passing_and_xp_is_not_farmable(): void
    {
        $user = $this->learner();
        (new ContentImporter)->import($this->fixture());
        $this->actingAs($user)->postJson(route('milanese.start'), ['lesson_id' => 'test.lesson.2'])->assertForbidden();
        $engine = app(LearningEngine::class);
        $session = $engine->start($user->id, 'test.lesson.1');
        $this->assertArrayNotHasKey('answers', $session['exercise']);
        $this->assertArrayNotHasKey('explanation', $session['exercise']);
        for ($n = 0; $n < 10; $n++) {
            $result = $engine->answer($user->id, $session['id'], $n, 'test-answer', 0);
        }
        $this->assertTrue($result['session']['completed']);
        $this->assertSame(90, $result['session']['xp']);
        $this->assertDatabaseHas('milanese_progress', ['user_id' => $user->id, 'content_id' => 'test.word', 'mastery' => 1]);
        $this->assertTrue(collect($engine->lessons($user->id))->firstWhere('id', 'test.lesson.2')['unlocked']);
        $duplicate = $engine->answer($user->id, $session['id'], 9, 'wrong', 0);
        $this->assertSame(90, $duplicate['session']['xp']);
        $repeat = $engine->start($user->id, 'test.lesson.1');
        for ($n = 0; $n < 10; $n++) {
            $engine->answer($user->id, $repeat['id'], $n, 'test-answer', 0);
        }
        $this->assertSame(90, DB::table('milanese_profiles')->where('user_id', $user->id)->value('xp'));
        $this->assertSame(1, DB::table('milanese_profiles')->where('user_id', $user->id)->value('streak'));
    }

    public function test_wrong_answers_are_requeued_without_unlock_and_review_intervals_progress(): void
    {
        $user = $this->learner();
        (new ContentImporter)->import($this->fixture());
        $engine = app(LearningEngine::class);
        $session = $engine->start($user->id, 'test.lesson.1');
        $result = $engine->answer($user->id, $session['id'], 0, 'wrong', 0);
        $this->assertSame(11, $result['session']['total']);
        $this->assertFalse($result['feedback']['correct']);
        $this->assertSame(0, $result['session']['xp']);
        $this->assertDatabaseHas('milanese_progress', ['content_id' => 'test.exercise.1.1', 'mastery' => 0, 'errors' => 1]);
        $this->travel(1)->days();
        $review = $engine->start($user->id, null);
        $engine->answer($user->id, $review['id'], 0, 'test-answer', 0);
        $progress = DB::table('milanese_progress')->where('content_id', 'test.exercise.1.1')->first();
        $this->assertSame(1, $progress->mastery);
        $this->assertSame(now()->addDay()->toDateTimeString(), Carbon::parse($progress->next_review_at)->toDateTimeString());
        $this->travel(1)->days();
        $review = $engine->start($user->id, null);
        $engine->answer($user->id, $review['id'], 0, 'test-answer', 0);
        $progress = DB::table('milanese_progress')->where('content_id', 'test.exercise.1.1')->first();
        $this->assertSame(2, $progress->mastery);
        $this->assertSame(now()->addDays(3)->toDateTimeString(), Carbon::parse($progress->next_review_at)->toDateTimeString());
        $previousInterval = 3;
        foreach ([7, 15, 30, 60, 60] as $interval) {
            $this->travel($previousInterval)->days();
            $review = $engine->start($user->id, null);
            $engine->answer($user->id, $review['id'], 0, 'test-answer', 0);
            $progress = DB::table('milanese_progress')->where('content_id', 'test.exercise.1.1')->first();
            $this->assertSame(now()->addDays($interval)->toDateTimeString(), Carbon::parse($progress->next_review_at)->toDateTimeString());
            $previousInterval = $interval;
        }
    }

    public function test_sessions_preferences_and_favorites_are_private_and_server_validated(): void
    {
        $user = $this->learner();
        (new ContentImporter)->import($this->fixture());
        $engine = app(LearningEngine::class);
        $session = $engine->start($user->id, 'test.lesson.1');
        $other = $this->learner('Other');
        $this->actingAs($other)->getJson(route('milanese.session', $session['id']))->assertForbidden();
        $this->actingAs($user)->patchJson(route('milanese.preferences'), ['daily_goal' => 999])->assertUnprocessable();
        $this->patchJson(route('milanese.preferences'), ['daily_goal' => 15])->assertOk();
        $this->putJson(route('milanese.favorite', 'test.word'), ['favorite' => true])->assertOk();
        $this->getJson(route('milanese.catalog', ['kind' => 'vocabulary', 'q' => 'test-word']))->assertOk()->assertJsonPath('data.0.favorite', true);
        $this->getJson(route('milanese.catalog', ['kind' => 'vocabulary', 'q' => '%']))->assertOk()->assertJsonPath('total', 0);
        $this->postJson(route('milanese.answer', $session['id']), ['position' => 999, 'answer' => 'test-answer', 'active_seconds' => 0])->assertConflict();
        $this->assertSame(0, DB::table('milanese_progress')->where('content_id', 'test.word')->value('attempts'));
    }

    public function test_reopening_a_lesson_from_the_path_resumes_the_learners_open_session(): void
    {
        $user = $this->learner();
        (new ContentImporter)->import($this->fixture());
        $engine = app(LearningEngine::class);
        $session = $engine->start($user->id, 'test.lesson.1');
        $engine->answer($user->id, $session['id'], 0, 'test-answer', 0);

        $this->actingAs($user)->postJson(route('milanese.start'), ['lesson_id' => 'test.lesson.1'])
            ->assertOk()->assertJsonPath('id', $session['id'])->assertJsonPath('position', 1)
            ->assertJsonMissingPath('exercise.answers');
        $this->assertDatabaseCount('milanese_sessions', 1);
    }

    public function test_import_updates_do_not_change_or_break_an_existing_session(): void
    {
        $user = $this->learner();
        $importer = new ContentImporter;
        $catalog = $this->fixture();
        $importer->import($catalog);
        $engine = app(LearningEngine::class);
        $session = $engine->start($user->id, 'test.lesson.1');
        $catalog['records'][2]['body']['answers'] = ['new-answer'];
        $importer->import($catalog);
        $this->assertTrue($engine->answer($user->id, $session['id'], 0, 'test-answer', 0)['feedback']['correct']);
        $importer->import(['sources' => [], 'records' => []]);
        $this->assertNotNull($engine->session($user->id, $session['id'])['exercise']);
        $this->assertTrue($engine->answer($user->id, $session['id'], 1, 'test-answer', 0)['feedback']['correct']);
    }

    public function test_course_check_accepts_the_catalog_and_rejects_a_missing_grammar_card(): void
    {
        $this->artisan('milanese:import --check')->assertSuccessful();
        $this->artisan('milanese:import')->assertSuccessful();
        $this->artisan('milanese:verify-course')->assertSuccessful();
        DB::table('milanese_contents')->where('id', 'grammar.focus.40')->update(['published' => false]);
        $this->assertSame(['grammar' => 1], (new ContentImporter)->readiness()['missing']);
        $this->artisan('milanese:verify-course')->assertFailed();
    }

    public function test_real_catalog_excludes_historical_vocabulary_from_course_readiness(): void
    {
        $importer = new ContentImporter;
        $catalog = $importer->read();
        $this->assertSame([], $importer->validate($catalog));
        $counts = $importer->import($catalog);
        $report = $importer->readiness();

        $historical = array_filter($catalog['records'], fn ($record) => $record['kind'] === 'vocabulary'
            && ($record['body']['scope'] ?? null) === 'historical-reference'
            && $record['published']);
        $this->assertCount(44, array_filter($historical, fn ($record) => str_starts_with($record['id'], 'historical.cherubini.')));
        $this->assertSame($counts['vocabulary'] - count($historical), $report['curriculum_counts']['vocabulary']);
        $this->assertTrue($report['ready']);
        $this->assertSame([], $report['missing']);
        $this->assertSame(1000, $report['curriculum_counts']['vocabulary']);
        $this->assertSame(40, $report['curriculum_counts']['grammar']);
        $this->assertSame(100, $report['curriculum_counts']['idiom']);
        $this->actingAs($this->learner());
        foreach ([
            ['vocabulary', 'vintün', 'italian', 'ventuno'],
            ['vocabulary', 'novanta', 'milanese', 'nuanta'],
            ['grammar', 'Centinaia', 'examples.2.italian', 'trecento'],
            ['idiom', 'caval donato', 'category', 'Proverbio storico'],
            ['idiom', 'mennà per el nas', 'category', 'Espressione letteraria'],
        ] as [$kind, $q, $field, $expected]) {
            $this->getJson(route('milanese.catalog', compact('kind', 'q')))
                ->assertOk()->assertJsonPath('data.0.body.'.$field, $expected);
        }
        $this->assertSame(132, $counts['lesson']);
        $this->assertSame(120, $report['curriculum_counts']['lesson']);
        $this->assertSame(12, $report['curriculum_counts']['unit_test']);
        $this->assertSame(12, $counts['unit']);
        $this->assertGreaterThanOrEqual(1500, $counts['exercise']);
        $this->assertSame([], $report['integrity']);
        foreach ($historical as $record) {
            $this->assertNotEmpty($record['body']['source_locator']);
            $this->assertNull($record['body']['audio'] ?? null);
        }
    }

    public function test_dialogues_are_distinct_and_reference_published_words(): void
    {
        $records = collect((new ContentImporter)->read()['records'])->where('published', true)->keyBy('id');
        $dialogues = $records->where('kind', 'dialogue');
        $this->assertGreaterThanOrEqual(50, $dialogues->count());
        $this->assertCount($dialogues->count(), $dialogues->unique(fn ($row) => array_column($row['body']['lines'], 'milanese')));

        foreach ($dialogues as $id => $dialogue) {
            $body = $dialogue['body'];
            $this->assertGreaterThanOrEqual(2, count(array_unique(array_column($body['lines'], 'speaker'))), $id);
            if (str_starts_with($id, 'dialogue.scena.')) {
                $this->assertNotEmpty($body['source_locator'], $id);
                $this->assertNotEmpty($body['vocabulary_ids'], $id);
                foreach ($body['vocabulary_ids'] as $word) {
                    $this->assertSame('vocabulary', $records[$word]['kind'] ?? null, $id);
                }
            }
        }
    }

    public function test_pilot_lessons_can_be_completed_in_sequence_through_the_course_api(): void
    {
        $importer = new ContentImporter;
        $importer->import($importer->read());
        $this->actingAs($this->learner());

        $lessons = [
            'lesson.01.leggere-i-suoni' => ['oeu', 'uovo', '/f/', 'oeu', 'true', 'sciura', 'sciura', '/u/', 'signore', 'cœur'],
            'lesson.01.bon-e-minga' => ['È gustoso.', 'capace', 'Subito dopo l’è.', 'minga', 'non sa scrivere', 'de', 'false', 'bun', 'Sulla prima.', ['l’è', 'propi', 'bon']],
            'lesson.01.saluti-in-porta' => [
                'bon dì', 'buon anno e buon giorno', 'dì', 's’ciavo', 'Ciao', "s'ciavo", 'sciura',
                ['bon', 'dì,', 'sciura'], 'true', 'buongiorno signora',
            ],
            'lesson.01.riconoscere-el-milanes' => [
                'La lingua milanese.', 'el', 'con il milanese', ['con', 'el', 'milanes'], 'animai',
                'la fattoria degli animali', 'animai',
                ['el milanes' => 'il milanese', 'la fattoria' => 'la fattoria', 'animai' => 'animali'],
                'la fattoria', 'Animai compare nel titolo di una traduzione milanese.',
            ],
            'lesson.01.douve-vou' => [
                'Chi parla.', 'mì', 'a spàs', ['mì', 'voù', 'a', 'spàs'], 'Il luogo verso cui andare.',
                'dove vado', 'true', 'voù', 'doùve', 'Punto interrogativo',
            ],
            'lesson.01.varda-le-chi' => [
                'Invita a guardare.', 'vàrda', 'La parola viene ripetuta.', 'guarda, guarda', 'chì',
                'chì', 'false', ['l’è', 'chì'], 'Sulla i.', 'è qui',
            ],
            'lesson.01.salutare-e-dire-un-nome' => [
                'bon dì', 'u', 'si chiama Marco', 'A un’altra persona.', 'se', ['El', 'se', 'ciama', 'Marco'],
                'Giuseppe', 'Il suono iniziale di «ciao».', 'el se ciama Marco', 'true',
            ],
            'lesson.01.dove-vai' => [
                'dove vai', 'A chi ascolta.', 'te veː', 'ː', 'Doùve voù?', 'true',
                ['in ˈdue te veː' => 'Dove vai?', 'Doùve voù?' => 'Dove vado?'],
                'Un luogo.', ['Doùve', 'voù?'], 'Una risposta orale al questionario.',
            ],
            'lesson.01.chiedere-di-aspettare' => [
                'Di aspettare un po’.', 'spetta un moment', 'un', 'un moment', 'Quella che contiene [ɛ].',
                '[um]', 'true', ['Spetta un moment!' => 'Aspettare', 'Vàrda!' => 'Guardare'],
                'spetta un moment', 'aspetta un attimo',
            ],
            'lesson.01.dialogo-alla-porta' => [
                'Bon dì, sciura!', 'Chiede una breve attesa.', 'La padrona di casa.', 'bon dì',
                'Alla persona che il visitatore aspetta.', 'guarda, è qua', ['Vàrda,', 'l’è', 'chì!'],
                ['Apertura' => 'Bon dì, sciura!', 'Attesa' => 'Spetta un moment.', 'Arrivo' => 'Vàrda, l’è chì!'],
                'true', 'È un esempio didattico composto a partire da forme documentate.',
            ],
            'lesson.01.test-finale' => [
                'oeuv e coeur', 'Che la vocale è lunga.', 'bon de scriv', ['l’è', 'minga', 'bon', 'de', 'scriv'],
                'Bon dì', ['el milanes' => 'il milanese', 'animai' => 'animali'], 'Doùve voù?',
                'Sull’interlocutore.', 'el se ciama Luca', 'Spetta un moment.', 'chì', '[in ˈdue te veː]',
            ],
            'lesson.02.articoli-el-la-i' => [
                'el', 'la', 'il dito', 'le dita', 'i diit', 'diit', 'true',
                ['el coeur' => 'il cuore', 'la man' => 'la mano', 'i diit' => 'le dita'],
                'Una sola vocale lunga.', 'el cœur',
            ],
            'lesson.02.pronomi-mi-ti-lu' => [
                'mì', 'ti', 'lui', 'te', 'el',
                ['mi ˈvedi' => 'io vedo', 'ti te ˈvedet' => 'tu vedi', 'ly el veːt' => 'lui vede'],
                'el coeur', 'false', 'lü', 'Arrotondo le labbra.',
            ],
            'lesson.02.articoli-un-una' => [
                'un', 'un dente', 'una', ['una', 'bella', 'sciura'], 'la sciura',
                ['un mantell' => 'un mantello', 'un dent' => 'un dente', 'una bella sciura' => 'una bella signora'],
                'Sulla seconda sillaba.', 'un dent', 'un mantell', 'true',
            ],
            'lesson.02.dire-che-ce' => [
                'gh’è', 'c’è poco pane', 'pan', ['Gh’è', 'un', 'mantell'],
                'Che la quantità di pane è piccola.', "gh'è", 'C’è una macchia.',
                'La g di «gatto».', 'true', 'gh’è poc pan',
            ],
            'lesson.02.non-capisco-con-minga' => [
                'Capissi minga.', 'capissi minga', 'capissi', 'capissi minga', 'Non ho mangiato.',
                'La forma corrispondente a «ho».', 'false', 'La sillaba con pi.',
                ['capissi minga' => 'non capisco', '[ʊ ˈmiŋɡɐ manˈdʒaː]' => 'non ho mangiato'],
                'La forma corrispondente a «mangiato».',
            ],
            'lesson.02.domande-di-motivo-e-luogo' => [
                'perchè', 'come mai taci', 'te', ['Perchè', 'te', 'taset?'], '[in ˈdue te veː]',
                ['Perchè te taset?' => 'Il motivo', '[in ˈdue te veː]' => 'La destinazione'],
                'true', 'A chi ascolta.', '[ɛ], una e aperta.', 'taset',
            ],
            'lesson.02.nostra-e-vostra' => [
                'la nostra nonna', 'vostra nipote', 'vostra', ['la', 'nostra', 'nonna'],
                '[v]', 'Chi parla.', 'la vostra neuda', 'Sulla u.', 'nostra', 'vostra',
            ],
            'lesson.02.el-voster-i-voster' => [
                'i voster neud', 'il vostro nipote', 'i', ['el', 'voster', 'neud'],
                'voster neud', 'i voster neud', 'No, serve l’articolo.', 'voster',
                'la vostra neuda', 'el voster neud',
            ],
            'lesson.02.mi-dormi-lu-el-dorma' => [
                'Chi parla.', 'lui dorme', 'el', ['lü', 'el', 'dòrma'], 'dòrmi',
                'io dormo', '[ɔ]', 'dorma', 'el dòrma', 'mì dòrmi',
            ],
            'lesson.02.negare-con-mai' => [
                'Dòrmi mai.', 'non dormo mai', 'mai', ['lü', 'el', 'dòrma', 'mai'],
                'mai', 'lui non dorme mai', 'Una.', 'minga', 'Lui dorme.', 'dormi mai',
            ],
            'lesson.02.test-finale' => [
                'i', 'te', 'un mantell', ['gh’è', 'poc', 'pan'], 'non capisco',
                'Il motivo del silenzio.', 'nostra', 'i vostri nipoti', 'Mì dòrmi.',
                ['lü', 'el', 'dòrma'], 'dòrmi mai', '[in ˈdue te veː]',
            ],
            'lesson.03.uno-e-due' => [
                'Uno.', 'due uomini', 'dò', 'voeuna',
                ['dò donn' => 'due donne', 'dü òmen' => 'due uomini'],
                'dü', 'dò donn', 'due donne', 'vün e voeuna', 'dò donn',
            ],
            'lesson.03.tre-e-quattro' => [
                'tri', 'quattro', 'tri', ['vün', 'dü', 'tri', 'quater'], 'trè',
                ['dü' => '2', 'trè' => '3', 'quater' => '4'],
                'Su qua.', 'quater', ['quater', 'trè', 'dü', 'vün'], 'trè',
            ],
            'lesson.03.da-cinque-a-sette' => [
                'cinch', ['cinch' => '5', 'sètt' => '7', 'sés' => '6'], 'cinch', 'sés',
                ['quater', 'cinch', 'sés', 'sètt'], 'sette', 'sés', 'cinch', 'sètt',
                ['sètt', 'sés', 'cinch', 'quater'],
            ],
            'lesson.03.da-otto-a-dieci' => [
                'vòtt', 'nove', ['sètt', 'vòtt', 'noeuf', 'dés'], 'dés', 'Otto giorni fa.', 'vott',
                ['dés' => '10', 'vòtt' => '8', 'noeuf' => '9'], ['vòtt', 'dì', 'fa'], 'noeuf', 'dés',
            ],
            'lesson.03.ieri-oggi-domani' => [
                'incoeu', ['ier' => 'ieri', 'dumàn' => 'domani', 'incoeu' => 'oggi'],
                ['ier', 'incoeu', 'dumàn'], 'Il 13.', 'ieri', 'ier', 'incoeu', 'incoeu', 'incoeu', 'dumàn',
            ],
            'lesson.03.giorni-della-settimana' => [
                ['lünedì' => 'lunedì', 'martedì' => 'martedì', 'merculdì' => 'mercoledì'],
                'giuedì', 'sabato', ['martedì', 'merculdì', 'giuedì', 'venerdì'],
                'sabet', 'dumènica', 'sabet', 'lünedì', 'sabet', ['sabet', 'dumènica', 'lünedì', 'martedì'],
            ],
            'lesson.03.da-gennaio-a-giugno' => [
                ['genar' => 'gennaio', 'marz' => 'marzo', 'febrar' => 'febbraio'],
                'febrar', 'giugno', ['marz', 'april', 'magg', 'giügn'], 'magg', 'april', 'marz', 'genar',
                ['giügn' => '06', 'april' => '04', 'magg' => '05'], 'magg',
            ],
            'lesson.03.da-luglio-a-dicembre' => [
                'lüi', ['lüi' => '12/07', 'agust' => '12/08', 'setember' => '12/09'],
                'ottobre', ['setember', 'utuber', 'nuember', 'dicember'], 'nuember',
                'agust', 'dicember', 'nuember', ['nuember', 'dicember', 'genar'], 'genar',
            ],
            'lesson.03.parti-del-giorno' => [
                'la matina', ['el mezdì' => '12:00', 'la sera' => '21:00', 'el dòpu mezdì' => '15:00'],
                'il pomeriggio', 'dòpu', '12:00', ['el', 'dòpu', 'mezdì'], 'mezdì',
                'la matina', 'la sera', 'el mezdì',
            ],
            'lesson.03.prima-fino-dopo' => [
                'undici', '22:50',
                ['fina mezanòtt' => 'fino a mezzanotte', 'dü minüt dòpu' => 'due minuti dopo', 'prima di vündes ur' => 'prima delle undici'],
                'fina', '11:01', ['prima', 'di', 'vündes', 'ur'], 'minüt',
                'fino a mezzanotte', 'dü minüt dòpu', '00:00',
            ],
            'lesson.03.test-finale' => [
                'dò donn', 'quater', ['cinch', 'sés', 'sètt'], 'otto giorni fa', 'dumàn', 'lünedì',
                'febrar', ['nuember', 'dicember', 'genar'], 'el dòpu mezdì',
                'prima delle undici', '00:00', '1 gennaio alle 00:01',
            ],
            'lesson.04.genitori-e-figli' => [
                ['pader' => 'padre', 'fioeu' => 'figlio', 'mader' => 'madre'],
                'el pader', 'a sua madre', 'mè', ['el', 'mè', 'fioeu'],
                'Una.', 'mader', 'Luca.', 'mio figlio', 'el pader',
            ],
            'lesson.04.fratelli-e-sorelle' => [
                'tò fradell', ['fradell' => 'fradei', 'surela' => 'surei'], 'tua sorella',
                'i', ['i', 'tò', 'surei'], 'Tua diventa tò.', 'i tò fradei', 'surei',
                'i tuoi fratelli', 'tua surela',
            ],
            'lesson.04.nonni-e-nipoti' => [
                'el noster nonno', 'i nostri nipoti', 'noster',
                ['el noster nonno' => 'Il padre della mamma', 'la nostra nonna' => 'La madre della mamma', 'i noster neud' => 'Anna e Luca visti dai nonni'],
                'Una u.', ['i', 'noster', 'neud'], 'la nostra nonna', 'noster', 'i', 'el noster nonno',
            ],
            'lesson.04.cugini-e-cugine' => [
                'mia cüsina', 'mio cugino', 'mia', 'Le mie cugine.', ['i', 'mè', 'cüsin'],
                'le mie cugine', 'cüsina', 'mè cüsin', 'Ci sono più persone.', 'mia cüsina',
            ],
            'lesson.04.zii-e-zie' => [
                'el sò ziu', 'la loro zia', 'sò',
                ['el sò ziu' => 'Il fratello della mamma', 'la sua zia' => 'La sorella della mamma'],
                'La u.', ['i', 'sò', 'zii'], 'Le loro zie.', 'i loro zii', 'i sò zii', 'el sò ziu',
            ],
            'lesson.04.nozze-e-coniugi' => [
                'el spusalisi', 'mio marito', 'sua', ['el', 'mè', 'marì'],
                ['el mè marì' => 'mio marito', 'la sua mié' => 'sua moglie', 'el spusalisi' => 'le nozze'],
                'el', 'li', 'sua moglie', 'marì', 'el spusalisi',
            ],
            'lesson.04.cognati-e-cognate' => [
                'el sò cügnà', ['el sò cügnà' => 'i sò cügnà', 'la sua cügnada' => 'i sò cugnad'],
                'sua cognata', 'i', 'cugnad', ['i', 'sò', 'cugnad'], 'L’articolo.',
                'i sò cügnà', 'i sò cugnad', 'la sua cügnada',
            ],
            'lesson.04.suoceri-genero-nuora' => [
                'el sòcero', 'el gèner',
                ['la sòcera' => 'La madre di sua moglie', 'el sòcero' => 'Il padre di sua moglie', 'la noeura' => 'La moglie di suo figlio'],
                'la nuora', 'el', 'noeura', 'la sòcera', 'la noeura', 'il genero', 'noeura',
            ],
            'lesson.04.bambini-e-ragazzi' => [
                'la tusa', ['el fioeu' => 'il ragazzo', 'la vostra tusetta' => 'la vostra bambina piccola', 'i fiulit' => 'i bambini'],
                'mè', 'i bambini', 'tusetta', 'tusetta', ['la', 'vostra', 'tusetta'], 'il ragazzo', 'la tosa', 'i fiulit',
            ],
            'lesson.04.chiedere-eta' => [
                'L’età.', 'quanti anni hai', 'ann', ['Quanti', 'ann', 'te', 'ghé?'],
                ['l’ann' => 'l’anno', 'i ann' => 'gli anni'], 'La g di gatto.', 'i ann', 'te', 'l’ann', 'Quanti ann te ghé?',
            ],
            'lesson.04.test-finale' => [
                'mader', 'tuo fratello', ['el', 'noster', 'nonno'], 'i mè cüsin', 'el sò ziu',
                'le nozze', 'marì', 'i sò cugnad', 'el gèner', 'la ragazza', 'fiulit', ['Quanti ann', 'te', 'ghé?'],
            ],
            'lesson.05.casa-e-stanze' => [
                'cà', ['la nostra cà' => 'Tutta la casa', 'la nostra cüsina' => 'La stanza dove cuciniamo', 'la camera da lètt' => 'La stanza dove dormiamo'],
                'la nostra cucina', 'lètt', 'Mia cugina.', ['la', 'camera', 'da', 'lètt'],
                'Una.', 'sulla nostra casa', 'Nella seconda.', 'la nostra cüsina',
            ],
            'lesson.05.apri-la-porta' => [
                'Dèrva la porta!', 'aprite la porta',
                ['Dèrva la porta!' => 'Solo ad Anna', 'Dervì la porta!' => 'Ad Anna e Luca insieme'],
                'porta', 'finestra', ['Dervì', 'la', 'porta!'], 'la finestra', 'la porta', 'dervì', 'Dèrva la porta!',
            ],
            'lesson.05.chiavi-e-lucchetto' => [
                'la ciaf', ['i ciaf' => 'le chiavi', 'el lüchètt' => 'il lucchetto', 'la ciaf' => 'la chiave'],
                'chiudere a chiave', 'i', '[f]', ['sara', 'sü', 'a', 'ciaf'],
                'sara sü a ciaf', 'el lüchètt', 'Sulla e aperta.', 'la ciaf',
            ],
            'lesson.05.tavola-sedia-cassetto' => [
                'una cadrega', 'la tavola',
                ['la taula' => 'La apparecchi', 'una cadrega' => 'Ti ci siedi', 'el cassètt' => 'Lo apri per prendere le posate'],
                'una', 'cadrega', 'el cassett', 'una cadrega', 'una seggiola', 'el cassètt', 'la taula',
            ],
        ];
        // Exercise the remaining lessons with the same payload formats as the client.
        $records = collect($importer->read()['records'])->keyBy('id');
        foreach ($records->where('kind', 'lesson')->sortBy('position') as $id => $lesson) {
            if (isset($lessons[$id])) {
                continue;
            }
            foreach ($lesson['body']['exercise_ids'] as $exerciseId) {
                $exercise = $records[$exerciseId]['body'];
                $answer = $exercise['answers'][0];
                if ($exercise['type'] === 'choice') {
                    $this->assertContains($answer, $exercise['options']);
                }
                if ($exercise['type'] === 'order') {
                    $remaining = $answer;
                    $answer = [];
                    $tokens = $exercise['tokens'];
                    while ($tokens) {
                        foreach ($tokens as $index => $token) {
                            if ($remaining === $token || str_starts_with($remaining, $token.' ')) {
                                $answer[] = $token;
                                $remaining = ltrim(substr($remaining, strlen($token)));
                                unset($tokens[$index]);
                                continue 2;
                            }
                        }
                        $this->fail($exerciseId);
                    }
                    $this->assertSame('', $remaining);
                }
                $lessons[$id][] = $answer;
            }
        }
        foreach ([
            5 => 'la nostra cüsina', 'un tuchèll de pan', 'nün sèmm', 'a Milàn',
            'la sarta', 'hoo vist', 'Scolta! Pìchen!', 'ambrosian',
        ] as $unit => $firstAnswer) {
            $this->assertSame($firstAnswer, $lessons[sprintf('lesson.%02d.test-finale', $unit)][0]);
        }
        $steps = array_keys($lessons);
        $this->assertCount(132, $steps);
        $this->getJson(route('milanese.data'))
            ->assertOk()
            ->assertJsonStructure(['unit_titles' => array_map(fn ($unit) => sprintf('unit.%02d', $unit), range(1, 12))]);

        foreach (array_slice(array_keys($lessons), 1) as $lockedLesson) {
            $this->postJson(route('milanese.start'), ['lesson_id' => $lockedLesson])->assertForbidden();
        }

        foreach ($lessons as $lessonId => $answers) {
            $session = $this->postJson(route('milanese.start'), ['lesson_id' => $lessonId])
                ->assertOk()->assertJsonPath('total', count($answers))->assertJsonMissingPath('exercise.answers');
            if (str_ends_with($lessonId, '.test-finale')) {
                $session->assertJsonPath('lesson.unit_test', true)->assertJsonMissingPath('lesson.vocabulary');
            }
            $next = $steps[array_search($lessonId, $steps, true) + 1] ?? null;
            if ($next !== null) {
                $this->postJson(route('milanese.start'), ['lesson_id' => $next])->assertForbidden();
            }
            foreach ($answers as $position => $answer) {
                $result = $this->postJson('/impara-milanese/sessioni/'.$session->json('id').'/risposte', [
                    'position' => $position, 'answer' => $answer, 'active_seconds' => 0,
                ])->assertOk()->assertJsonPath('feedback.correct', true);
            }
            $result->assertJsonPath('session.completed', true)->assertJsonPath('session.score', 100);
        }
    }
}
