<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TrainingQuestion extends Model
{
    protected $fillable = [
        'training_test_id', 'question', 'question_type', 'options', 'correct_answer', 'points', 'sort_order',
    ];

    protected function casts(): array
    {
        return ['options' => 'array', 'points' => 'integer', 'sort_order' => 'integer'];
    }

    public function test()
    {
        return $this->belongsTo(TrainingTest::class, 'training_test_id');
    }
}
