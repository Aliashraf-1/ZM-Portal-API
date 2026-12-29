<?php

namespace App\Services;

use App\Models\Quiz;
use App\Models\TrainingCourse;

/**
 * Compatibility access for existing applicant quizzes.
 *
 * Reading an applicant quiz must never create or replace questions. New AI
 * assessments belong to the explicit PDF/video training-test draft workflow.
 */
class QuizGenerator
{
    public function ensureQuiz(TrainingCourse $course): Quiz
    {
        $quiz = $course->quiz()->with('questions')->first();
        if (! $quiz || $quiz->questions->isEmpty()) {
            abort(409, 'This training does not have a prepared application test. You can apply without a test or ask an administrator.');
        }

        return $quiz;
    }

    public function regenerate(TrainingCourse $course): never
    {
        abort(409, 'Automatic application-quiz regeneration is no longer available. Create a new test draft from selected PDFs or video transcripts in the training editor (/admin/trainings/'.$course->id.'). Existing application quizzes are separate and have not been changed.');
    }
}
