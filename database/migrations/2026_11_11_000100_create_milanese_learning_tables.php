<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->boolean('can_learn_milanese')->default(false));
        Schema::create('milanese_contents', function (Blueprint $table) {
            $table->string('id', 100)->primary();
            $table->string('kind', 20)->index();
            $table->string('parent_id', 100)->nullable()->index();
            $table->unsignedInteger('position')->default(0);
            $table->json('body');
            $table->text('search_text');
            $table->boolean('published')->default(false)->index();
            $table->string('version', 64);
            $table->timestamps();
        });
        Schema::create('milanese_profiles', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('xp')->default(0);
            $table->unsignedSmallInteger('daily_goal')->default(10);
            $table->unsignedInteger('streak')->default(0);
            $table->unsignedInteger('longest_streak')->default(0);
            $table->date('last_study_on')->nullable();
            $table->timestamps();
        });
        Schema::create('milanese_progress', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('content_id', 100);
            $table->foreign('content_id')->references('id')->on('milanese_contents')->restrictOnDelete();
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedInteger('correct')->default(0);
            $table->unsignedInteger('errors')->default(0);
            $table->unsignedTinyInteger('mastery')->default(0);
            $table->timestamp('last_practised_at')->nullable();
            $table->timestamp('next_review_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->boolean('favorite')->default(false);
            $table->timestamps();
            $table->primary(['user_id', 'content_id']);
            $table->index(['user_id', 'next_review_at']);
        });
        Schema::create('milanese_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('lesson_id', 100)->nullable();
            $table->json('queue');
            $table->json('results');
            $table->json('snapshot');
            $table->unsignedInteger('position')->default(0);
            $table->unsignedInteger('seconds')->default(0);
            $table->unsignedInteger('xp')->default(0);
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('last_answer_at');
            $table->timestamps();
            $table->index(['user_id', 'completed_at']);
        });
        Schema::create('milanese_activity', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->unsignedInteger('seconds')->default(0);
            $table->unsignedInteger('xp')->default(0);
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedInteger('correct')->default(0);
            $table->primary(['user_id', 'day']);
        });
    }

    public function down(): void
    {
        foreach (['milanese_activity', 'milanese_sessions', 'milanese_progress', 'milanese_profiles', 'milanese_contents'] as $name) {
            Schema::dropIfExists($name);
        }
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('can_learn_milanese'));
    }
};
