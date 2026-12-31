<?php

namespace App\Models;

use App\Casts\JsonArray;
use Illuminate\Database\Eloquent\Model;

class TrainingQuestion extends Model
{
    protected $fillable = [
        'training_test_id', 'question', 'question_type', 'options', 'correct_answer', 'points', 'sort_order',
    ];

    protected function casts(): array
    {
        return ['options' => JsonArray::class, 'points' => 'integer', 'sort_order' => 'integer'];
    }

    public function displayOptions(): array
    {
        if ($this->question_type === 'true_false') {
            return ['True', 'False'];
        }

        $options = $this->aiDetails() ? ($this->options['choices'] ?? []) : $this->options;
        return is_array($options)
            ? array_values(array_filter($options, static fn ($option): bool => is_string($option)))
            : [];
    }

    public function normalizeAnswer(string $answer): string
    {
        $answer = trim(mb_convert_encoding($answer, 'UTF-8', 'UTF-8'));
        if (in_array($this->question_type, ['short_answer','fill_blank'], true)) {
            $answer = preg_replace('/\s+/u', ' ', $answer) ?? $answer;
        }

        return mb_strtolower($answer, 'UTF-8');
    }

    /** Return the actual choice text, never a guessed option index or letter. */
    public function canonicalChoice(string $answer): ?string
    {
        $normalized = $this->normalizeAnswer($answer);
        foreach ($this->displayOptions() as $option) {
            if ($this->normalizeAnswer($option) === $normalized) {
                return $option;
            }
        }

        return null;
    }

    public function aiDetails(): array
    {
        return ($this->options['format'] ?? null)==='zd-ai-v1' ? $this->options : [];
    }

    public function requiresReview(): bool
    {
        return in_array($this->question_type, \App\Services\AiAssessmentSettings::MANUAL, true);
    }

    public function acceptedAnswers(): array
    {
        if ($this->question_type==='multiple_select') {
            $values=json_decode((string)$this->correct_answer,true);
            return is_array($values)&&array_is_list($values)?$values:[];
        }
        $details=$this->aiDetails();
        $values=$details['accepted_answers']??[];
        return array_values(array_unique(array_filter(array_merge([(string)$this->correct_answer], is_array($values)?$values:[]),'is_string')));
    }

    public function answerConfigurationValid(): bool
    {
        $type=$this->question_type;
        if(!in_array($type,\App\Services\AiAssessmentSettings::TYPES,true)||!is_string($this->question)||trim($this->question)===''||!is_string($this->correct_answer)||trim($this->correct_answer)===''||$this->points<1||$this->points>100)return false;
        if(in_array($type,['multiple_choice','multiple_select','true_false'],true)){
            $options=$this->displayOptions();
            $normalized=array_map($this->normalizeAnswer(...),$options);
            if(count($options)<2||count($options)>10||in_array('',$normalized,true)||count(array_unique($normalized))!==count($options))return false;
            if($type==='multiple_select'){
                $answers=$this->acceptedAnswers();
                if(count($answers)<2||count($answers)>=count($options))return false;
                $keys=[];
                foreach($answers as $answer){if(!is_string($answer)||($canonical=$this->canonicalChoice($answer))===null)return false;$keys[]=$canonical;}
                return count(array_unique($keys))===count($keys);
            }
            return $this->canonicalChoice($this->correct_answer)!==null;
        }
        if($this->requiresReview())return trim((string)($this->aiDetails()['rubric']??''))!=='';
        return true;
    }

    /** Native JSON lists for multi-answer submissions are stored canonically as strings,
     * preserving the existing answer-lock and historical JSON contracts. */
    public function canonicalSubmission(string $submitted): ?string
    {
        if($this->question_type==='multiple_select'){
            $values=json_decode($submitted,true);
            if(!is_array($values)||!array_is_list($values)||!$values||count($values)>10)return null;
            $choices=[];
            foreach($values as $value){if(!is_string($value)||($choice=$this->canonicalChoice($value))===null||in_array($choice,$choices,true))return null;$choices[]=$choice;}
            sort($choices,SORT_STRING);
            return json_encode($choices,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        }
        if(in_array($this->question_type,['multiple_choice','true_false'],true))return $this->canonicalChoice($submitted);
        return trim($submitted)!==''?trim($submitted):null;
    }

    public function evaluate(string $submitted,array $approvedAliases=[]): array
    {
        if($this->requiresReview())return ['correct'=>null,'points'=>null,'answer'=>$this->correct_answer];
        if($this->question_type==='multiple_select'){
            $selected=json_decode($submitted,true);
            $keys=array_map(fn($answer)=>$this->canonicalChoice($answer),$this->acceptedAnswers());
            $hits=count(array_intersect($selected,$keys));
            $wrong=count(array_diff($selected,$keys));
            $correct=$hits===count($keys)&&$wrong===0;
            $points=$correct?$this->points:0;
            if(!$correct&&($this->aiDetails()['partial_credit']??false))$points=intdiv(max(0,$hits-$wrong)*$this->points,count($keys));
            return ['correct'=>$correct,'points'=>$points,'answer'=>json_encode($keys,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)];
        }
        $values=$this->acceptedAnswers();
        if(in_array($this->question_type,['short_answer','fill_blank'],true))$values=array_merge($values,$approvedAliases);
        $accepted=array_map($this->normalizeAnswer(...),$values);
        $correct=in_array($this->normalizeAnswer($submitted),$accepted,true);
        return ['correct'=>$correct,'points'=>$correct?$this->points:0,'answer'=>$this->correct_answer];
    }

    public function test()
    {
        return $this->belongsTo(TrainingTest::class, 'training_test_id');
    }
}
