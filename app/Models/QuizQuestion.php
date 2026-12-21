<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class QuizQuestion extends Model
{
    use HasFactory;

    protected $fillable = ['quiz_id', 'question_text', 'options', 'correct_option_index', 'explanation', 'sort_order'];

    protected function casts(): array
    {
        return ['options' => 'array', 'correct_option_index' => 'integer', 'sort_order' => 'integer'];
    }

    public function quiz()
    {
        return $this->belongsTo(Quiz::class, 'quiz_id');
    }
}
