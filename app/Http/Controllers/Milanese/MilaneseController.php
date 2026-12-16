<?php

namespace App\Http\Controllers\Milanese;

use App\Http\Controllers\Controller;
use App\Support\Milanese\ContentImporter;
use App\Support\Milanese\LearningEngine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MilaneseController extends Controller
{
    public function index()
    {
        return response()->view('milanese.index')->header('Cache-Control', 'no-store, private');
    }

    public function dashboard(Request $request, LearningEngine $engine, ContentImporter $importer)
    {
        return response()->json($engine->dashboard($request->user()->id) + ['catalog' => $importer->readiness(), 'sources' => $importer->read()['sources']])->header('Cache-Control', 'no-store, private');
    }

    public function catalog(Request $request)
    {
        $data = $request->validate(['kind' => 'required|in:vocabulary,grammar,idiom,dialogue,unit', 'q' => 'nullable|string|max:100', 'page' => 'nullable|integer|min:1', 'favorites' => 'nullable|boolean']);
        $query = DB::table('milanese_contents as c')->leftJoin('milanese_progress as p', function ($join) use ($request) {
            $join->on('c.id', '=', 'p.content_id')->where('p.user_id', $request->user()->id);
        })->where('c.kind', $data['kind'])->where('c.published', true);
        if (! empty($data['q'])) {
            $text = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], Str::lower(Str::ascii($data['q'])));
            $query->whereRaw("c.search_text LIKE ? ESCAPE '!'", ['%'.$text.'%']);
        }
        if (! empty($data['favorites'])) {
            $query->where('p.favorite', true);
        }
        $rows = $query->orderBy('c.position')->orderBy('c.id')->paginate(30, ['c.id', 'c.body', 'p.favorite', 'p.mastery']);
        $rows->through(fn ($row) => ['id' => $row->id, 'body' => json_decode($row->body, true), 'favorite' => (bool) $row->favorite, 'mastery' => $row->mastery ?? 0]);

        return response()->json($rows)->header('Cache-Control', 'no-store, private');
    }

    public function start(Request $request, LearningEngine $engine)
    {
        $data = $request->validate(['lesson_id' => 'nullable|string|max:100', 'errors_only' => 'sometimes|boolean']);

        return response()->json($engine->start($request->user()->id, $data['lesson_id'] ?? null, $data['errors_only'] ?? false));
    }

    public function session(Request $request, string $session, LearningEngine $engine)
    {
        return response()->json($engine->session($request->user()->id, $session))->header('Cache-Control', 'no-store, private');
    }

    public function answer(Request $request, string $session, LearningEngine $engine)
    {
        $data = $request->validate(['position' => 'required|integer|min:0|max:1000', 'answer' => 'required', 'active_seconds' => 'required|integer|min:0|max:120']);
        abort_if(strlen(json_encode($data['answer'])) > 4096, 422);

        return response()->json($engine->answer($request->user()->id, $session, $data['position'], $data['answer'], $data['active_seconds']));
    }

    public function preferences(Request $request)
    {
        $data = $request->validate(['daily_goal' => 'required|integer|in:5,10,15,20']);
        DB::table('milanese_profiles')->updateOrInsert(['user_id' => $request->user()->id], $data + ['updated_at' => now()]);

        return response()->json(['saved' => true]);
    }

    public function favorite(Request $request, string $content, LearningEngine $engine)
    {
        $engine->content($content, 'vocabulary');
        $data = $request->validate(['favorite' => 'required|boolean']);
        DB::table('milanese_progress')->updateOrInsert(['user_id' => $request->user()->id, 'content_id' => $content], ['favorite' => $data['favorite'], 'updated_at' => now()]);

        return response()->json(['saved' => true]);
    }
}
