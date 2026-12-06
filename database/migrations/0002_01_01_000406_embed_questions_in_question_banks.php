<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kn_question_banks', function (Blueprint $table): void {
            $table->json('questions')->nullable();
        });

        Schema::table('kn_qualification_answers', function (Blueprint $table): void {
            $table->text('question_image')->nullable();
        });

        DB::table('kn_question_banks')->orderBy('id')->each(function (object $bank): void {
            $questions = DB::table('kn_questions')->where('question_bank_id', $bank->id)
                ->orderBy('sequence')->orderBy('id')->get()->map(function (object $question): array {
                    $options = DB::table('kn_question_options')->where('question_id', $question->id)
                        ->orderBy('sequence')->orderBy('id')->get()->map(fn (object $option): array => [
                            'id' => $option->id,
                            'answer' => $option->answer,
                            'is_correct' => (bool) $option->is_correct,
                            'sequence' => $option->sequence,
                            'created_at' => $option->created_at,
                            'updated_at' => $option->updated_at,
                        ])->all();

                    return [
                        'id' => $question->id,
                        'type' => $question->type,
                        'prompt' => $question->prompt,
                        'image' => null,
                        'explanation' => $question->explanation,
                        'points' => $question->points,
                        'sequence' => $question->sequence,
                        'is_active' => (bool) $question->is_active,
                        'metadata' => $question->metadata === null ? null : json_decode($question->metadata, true, 512, JSON_THROW_ON_ERROR),
                        'created_at' => $question->created_at,
                        'updated_at' => $question->updated_at,
                        'options' => $options,
                    ];
                })->all();

            DB::table('kn_question_banks')->where('id', $bank->id)->update([
                'questions' => json_encode($questions, JSON_THROW_ON_ERROR),
            ]);
        });

        Schema::table('kn_qualification_answers', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('question_id');
        });

        Schema::drop('kn_question_options');
        Schema::drop('kn_questions');
    }

    public function down(): void
    {
        throw new RuntimeException('This migration cannot be rolled back without losing embedded question images. Restore a database backup instead.');
    }
};
