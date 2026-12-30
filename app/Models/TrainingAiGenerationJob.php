<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TrainingAiGenerationJob extends Model
{
    protected $table = 'training_ai_generation_jobs';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $fillable = ['id','user_id','course_id','test_id','status','settings','sources','plan','state'];
    protected $casts = ['settings'=>'array','sources'=>'array','plan'=>'array','state'=>'array'];
    public function test() { return $this->belongsTo(TrainingTest::class); }
}
