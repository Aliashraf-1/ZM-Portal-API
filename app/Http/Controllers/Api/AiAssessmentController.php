<?php
namespace App\Http\Controllers\Api;

use App\Exceptions\AiGenerationException;
use App\Http\Controllers\Controller;
use App\Models\TrainingAiGenerationJob as Job;
use App\Models\TrainingCourse;
use App\Models\TrainingTest;
use App\Models\User;
use App\Services\AiAssessmentProvider;
use App\Services\AiAssessmentSchema;
use App\Services\AiAssessmentSettings;
use App\Services\TrainingGenerationSource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AiAssessmentController extends Controller
{
    public function configuration(): JsonResponse
    {
        try { [,,$model]=AiAssessmentSettings::provider(); $configured=true; } catch (AiGenerationException) { $configured=false; $model=null; }
        return $this->json(['configured'=>$configured,'model'=>$model,'limits'=>AiAssessmentSettings::limits(),'types'=>AiAssessmentSettings::TYPES]);
    }

    public function probe(Request $request,AiAssessmentProvider $provider): JsonResponse
    {
        $allowed=\Illuminate\Support\Facades\RateLimiter::attempt('zd-ai-probe:'.$request->user()->id.':'.now()->toDateString(),5,fn()=>true,86400);
        abort_unless($allowed,429,'Daily provider connection-check limit reached.');
        try{
            $reply=$provider->complete('Return only JSON {"ok":true} to confirm structured response support. No other content.',['operation'=>'connection_check'],64);
            if(($reply['data']['ok']??null)!==true)return $this->json(['message'=>'The configured model did not return the expected structured response. Check its JSON mode compatibility.'],502);
            return $this->json(['connected'=>true,'model'=>AiAssessmentSettings::provider()[2],'usage'=>$reply['tokens']]);
        }catch(AiGenerationException $e){return $this->failure($e);}
    }

    private function prepare(): void
    {
        try { app(AiAssessmentSchema::class)->ensure(); }
        catch (\Throwable) { abort(503,'AI job storage is not ready. Contact the hosting administrator. Existing assessments are unchanged.'); }
    }

    public function index(Request $request,int $moduleId): JsonResponse
    {
        TrainingCourse::findOrFail($moduleId);
        if (!Schema::hasTable(AiAssessmentSchema::TABLE)) return $this->json(['jobs'=>[]]);
        return $this->json(['jobs'=>Job::where('user_id',$request->user()->id)->where('course_id',$moduleId)->latest()->limit(15)->get()->map(fn($job)=>$this->summary($job,false))->values()]);
    }

    public function start(Request $request,int $moduleId,TrainingGenerationSource $reader): JsonResponse
    {
        $module=TrainingCourse::findOrFail($moduleId);
        $limits=AiAssessmentSettings::limits();
        $data=$request->validate([
            'request_id'=>'required|uuid','title'=>'required|string|max:255','description'=>'nullable|string|max:4000',
            'placement_type'=>'required|in:module,resource,final,section','resource_id'=>'nullable|integer',
            'section_id'=>'nullable|integer','source_resource_ids'=>'present|array|max:10','source_resource_ids.*'=>'required|integer|min:1|distinct',
            'video_transcripts'=>'sometimes|array|max:10','video_transcripts.*'=>'required|array:resource_id,text',
            'video_transcripts.*.resource_id'=>'required|integer|min:1|distinct','video_transcripts.*.text'=>'required|string|max:60000',
            'include_module_text'=>'sometimes|boolean','include_section_text'=>'sometimes|boolean','custom_material'=>'nullable|string|max:60000',
            'count'=>'required|integer|min:1|max:'.$limits['maxQuestions'],
            'distribution'=>'required|array:'.implode(',',AiAssessmentSettings::TYPES),'distribution.*'=>'required|integer|min:0|max:'.$limits['maxQuestions'],
            'difficulty'=>'required|in:easy,medium,hard,mixed','language'=>'required|in:English,Urdu','style'=>'required|in:conceptual,practical,mixed',
            'topic'=>'nullable|string|max:500','instructions'=>'nullable|string|max:2000',
            'points_per_question'=>'required|integer|min:1|max:100','total_marks'=>'nullable|integer|min:1|max:65535',
            'pass_percentage'=>'required|integer|min:1|max:100','duration_minutes'=>'nullable|integer|min:1|max:240','max_attempts'=>'nullable|integer|min:1|max:100',
            'answer_lock_mode'=>'sometimes|in:lock,changeable','partial_credit'=>'sometimes|boolean',
        ]);
        $id=strtolower($data['request_id']);
        $owner=(int)$request->user()->id;
        if (Schema::hasTable(AiAssessmentSchema::TABLE) && ($saved=Job::find($id))) {
            abort_unless($saved->user_id===$owner && $saved->course_id===$moduleId,404);
            return $this->json(['job'=>$this->summary($saved)]);
        }
        try { AiAssessmentSettings::provider(); } catch (AiGenerationException $e) { return $this->failure($e); }
        $count=(int)$data['count']; $dist=$data['distribution'];
        if (array_sum($dist)!==$count) $this->invalid('distribution','The question-type distribution must equal the requested count.');
        $total=(int)($data['total_marks']??($count*$data['points_per_question']));
        if ($total<$count||$total>$count*100||$total>65535) $this->invalid('total_marks','Total marks must permit 1–100 marks per question.');
        $section=isset($data['section_id'])?$module->subsections()->whereKey($data['section_id'])->first():null;
        if (isset($data['section_id'])&&!$section) $this->invalid('section_id','Choose a section belonging to this module.');
        if (($data['include_section_text']??false)||$data['placement_type']==='section') {
            if (!$section) $this->invalid('section_id','Select a section for its text or assessment placement.');
        }
        $placementResource=null;
        if ($data['placement_type']==='resource') {
            $placementResource=$module->allResources()->whereKey($data['resource_id']??0)->whereIn('type',['pdf','video'])->first();
            if (!$placementResource) $this->invalid('resource_id','Choose an uploaded PDF or video from this module.');
        }
        $ids=array_map('intval',$data['source_resource_ids']);
        if ($section&&$ids&&$module->allResources()->where('subsection_id',$section->id)->whereIn('id',$ids)->count()!==count($ids)) $this->invalid('source_resource_ids','All selected resources must belong to the selected section.');
        if (!$ids&&!empty($data['video_transcripts'])) $this->invalid('video_transcripts','Transcripts must belong to selected videos.');
        $sources=[];
        if ($ids) foreach ($reader->collect($module,$ids,$data['video_transcripts']??[],$limits['sourceCharacters'],true) as $source) {
            $sources[]=['id'=>'resource:'.$source['resource_id'],'label'=>$source['title'],'text'=>$source['text']]+(isset($source['analysis'])?['analysis'=>$source['analysis']]:[]);
        }
        if ($data['include_module_text']??false) {
            $sources[]=['id'=>'module:'.$moduleId,'label'=>'Module text','text'=>implode(' ',[$module->short_description,$module->hero_description,$module->overview])];
        }
        if ($data['include_section_text']??false) $sources[]=['id'=>'section:'.$section->id,'label'=>$section->title,'text'=>(string)$section->content];
        if (!empty($data['custom_material'])) $sources[]=['id'=>'custom:1','label'=>'Administrator-provided learning material','text'=>$data['custom_material']];
        $chunks=[]; $characters=0;
        foreach ($sources as $source) {
            $raw=trim(preg_replace('/\s+/u',' ',html_entity_decode(strip_tags($source['text']),ENT_QUOTES|ENT_HTML5,'UTF-8'))??'');
            if (mb_strlen(preg_replace('~https?://\S+~iu','',$raw)??'')<60) $this->invalid('sources','A selected source has insufficient readable educational text.');
            $characters+=mb_strlen($raw);
            // Small overlap preserves evidence spanning adjacent context windows.
            $length=mb_strlen($raw); $start=0; $part=1;
            while ($start<$length) {
                $chunk=mb_substr($raw,$start,10000);
                if ($start+10000<$length && ($last=mb_strrpos($chunk,' '))!==false && $last>8000) $chunk=mb_substr($chunk,0,$last);
                $chunks[]=['id'=>$source['id'].':'.$part++,'label'=>$source['label'],'text'=>$chunk]+(isset($source['analysis'])?['analysis'=>$source['analysis']]:[]);
                if ($start+mb_strlen($chunk)>=$length) break;
                $start+=max(1,mb_strlen($chunk)-250);
            }
        }
        if (!$chunks||$characters>$limits['sourceCharacters']) $this->invalid('sources','Select readable source content within the '.$limits['sourceCharacters'].' character budget. Nothing is silently truncated.');
        $plan=[]; $slot=0;
        // Interleave formats, so every initial batch can make mixed-format progress.
        do {
            $added=false;
            foreach (AiAssessmentSettings::TYPES as $type) {
                if (($dist[$type]??0)<1) continue;
                $dist[$type]--; $added=true; $slot++;
                $plan[]=['slot'=>$slot,'type'=>$type,'points'=>intdiv($total,$count)+($slot<=($total%$count)?1:0)];
            }
        } while ($added);
        $settings=[
            'title'=>$data['title'],'description'=>$data['description']??null,'placement_type'=>$data['placement_type'],
            'resource_id'=>$placementResource?->id,'section_id'=>$section?->id,'count'=>$count,'total_marks'=>$total,
            'pass_percentage'=>(int)$data['pass_percentage'],'duration_minutes'=>$data['duration_minutes']??null,'max_attempts'=>$data['max_attempts']??null,
            'answer_lock_mode'=>$data['answer_lock_mode']??'changeable','difficulty'=>$data['difficulty'],'language'=>$data['language'],
            'style'=>$data['style'],'topic'=>$data['topic']??'','instructions'=>$data['instructions']??'','partial_credit'=>$data['partial_credit']??false,
            'resource_ids'=>$ids,'max_calls'=>(int)ceil($count/$limits['batchSize'])*3+5,
            'batch_size'=>$limits['batchSize'],
        ];
        $this->prepare();
        $job=DB::transaction(function()use($owner,$id,$moduleId,$settings,$chunks,$plan){
            User::whereKey($owner)->lockForUpdate()->firstOrFail();
            if ($saved=Job::find($id)) { abort_unless($saved->user_id===$owner&&$saved->course_id===$moduleId,404); return $saved; }
            abort_if(Job::where('user_id',$owner)->whereIn('status',['ready','running'])->count()>=3,429,'Finish or cancel an existing AI job first.');
            return Job::create(['id'=>$id,'user_id'=>$owner,'course_id'=>$moduleId,'status'=>'ready','settings'=>$settings,'sources'=>$chunks,'plan'=>$plan,'state'=>['completed'=>[],'calls'=>0,'call_dates'=>[],'input_tokens'=>0,'output_tokens'=>0,'unknown_usage_calls'=>0,'message'=>null]]);
        },3);
        return $this->json(['job'=>$this->summary($job)],201);
    }

    public function show(Request $request,string $id): JsonResponse
    {
        return $this->json(['job'=>$this->summary($this->owned($request,$id))]);
    }

    public function cancel(Request $request,string $id): JsonResponse
    {
        $job=$this->owned($request,$id);
        $job=DB::transaction(function()use($job){
            $job=Job::whereKey($job->id)->lockForUpdate()->firstOrFail();
            if ($job->status==='complete') return $job;
            $state=$job->state;
            // In-flight provider responses cannot be aborted server-side, but their
            // lease is invalidated; already committed batches remain untouched.
            unset($state['lease'],$state['lease_until']);
            $state['message']='Generation paused. Validated questions remain in the draft. Resume to finish the requested count.';
            $job->update(['status'=>'paused','state'=>$state]); return $job;
        });
        return $this->json(['job'=>$this->summary($job)]);
    }

    public function step(Request $request,string $id,AiAssessmentProvider $provider): JsonResponse
    {
        $job=$this->owned($request,$id);
        $owner=(int)$request->user()->id;
        try { AiAssessmentSettings::provider(); } catch(AiGenerationException $e) { return $this->failure($e); }
        $claim=DB::transaction(function()use($job,$owner){
            User::whereKey($owner)->lockForUpdate()->firstOrFail();
            $job=Job::whereKey($job->id)->lockForUpdate()->firstOrFail();
            $state=$job->state; $settings=$job->settings;
            if ($job->status==='complete') return ['job'=>$job,'lease'=>null];
            if ($job->status==='running'&&($state['lease_until']??0)>time()) return ['job'=>$job,'lease'=>null];
            // A retry after a lost response gets a new lease, never a duplicate draft.
            // Reserve the billable call BEFORE contacting the provider.
            $today=now()->toDateString(); $calls=0;
            foreach (Job::where('user_id',$owner)->where('updated_at','>=',now()->startOfDay())->cursor() as $item) $calls+=(int)($item->state['call_dates'][$today]??0);
            abort_if($calls>=AiAssessmentSettings::limits()['dailyCalls']||($state['calls']??0)>=$settings['max_calls'],429,'AI call budget reached. Saved drafts are preserved.');
            abort_if(!$job->test_id && !empty($state['completed']),409,'The saved draft was removed. This generation job cannot be resumed.');
            if ($job->test_id) {
                $test=TrainingTest::with('questions')->find($job->test_id);
                abort_unless($test&&!$test->isPublished()&&$test->questions->count()===count($state['completed']),409,'The in-progress draft changed. Preserve it and create a new generation job.');
                abort_unless($test->questions->pluck('id')->map(fn($v)=>(int)$v)->sort()->values()->all()===collect($state['completed'])->map(fn($v)=>(int)$v)->sort()->values()->all(),409,'The draft questions changed during generation.');
            }
            $pending=array_values(array_filter($job->plan,fn($slot)=>!isset($state['completed'][$slot['slot']])));
            $slots=array_slice($pending,0,$settings['batch_size']);
            if (!$slots) { $job->update(['status'=>'complete']); return ['job'=>$job,'lease'=>null]; }
            $lease=(string)Str::uuid();
            $state['lease']=$lease; $state['lease_until']=time()+max(180,(int)config('services.openai.batch_timeout',25)+60);
            $state['calls']++; $state['call_dates'][$today]=($state['call_dates'][$today]??0)+1;
            $state['unknown_usage_calls']++; $state['message']=null;
            $job->update(['status'=>'running','state'=>$state]);
            $all=$job->sources; $start=($state['calls']-1)%count($all);
            $sources=[]; $length=0;
            for($i=0;$i<count($all);$i++){ $src=$all[($start+$i)%count($all)]; if($length+mb_strlen($src['text'])>24000)break; $sources[]=$src; $length+=mb_strlen($src['text']); }
            $previous=$job->test_id?TrainingTest::findOrFail($job->test_id)->questions()->pluck('question')->all():[];
            // Include previous stems without unbounded prompt growth. All are still
            // checked server-side for exact and near-duplicate rejection.
            $avoid=[]; $chars=0;
            foreach(array_reverse($previous) as $stem){ if($chars+mb_strlen($stem)>16000)break; $avoid[]=$stem;$chars+=mb_strlen($stem); }
            return ['job'=>$job,'lease'=>$lease,'slots'=>$slots,'sources'=>$sources,'previous'=>$avoid];
        },3);
        if (!$claim['lease']) return $this->json(['job'=>$this->summary($claim['job'])]);
        $error=null;$generated=null;
        try { $generated=$provider->questions($claim['slots'],$claim['sources'],$claim['job']->settings,$claim['previous']); }
        catch (AiGenerationException $e) { $error=$e; }
        catch (\Throwable) { $error=new AiGenerationException('Generation was interrupted. Previous validated batches remain saved.',502,'ai_unavailable'); }
        $job=DB::transaction(function()use($claim,$generated,$error){
            $job=Job::whereKey($claim['job']->id)->lockForUpdate()->firstOrFail();
            $state=$job->state;
            if (($state['lease']??null)!==$claim['lease']) return $job;
            unset($state['lease'],$state['lease_until']);
            if ($generated&&$generated['tokens']!==null) {
                $state['unknown_usage_calls']=max(0,$state['unknown_usage_calls']-1);
                $state['input_tokens']+=$generated['tokens']['input']; $state['output_tokens']+=$generated['tokens']['output'];
            }
            if ($error) {
                $state['message']=$error->getMessage(); $state['error_code']=$error->errorCode;
                $job->update(['state'=>$state,'status'=>'paused']); return $job;
            }
            $settings=$job->settings;
            $module=TrainingCourse::whereKey($job->course_id)->lockForUpdate()->firstOrFail();
            if (($settings['resource_ids']&&$module->allResources()->whereIn('id',$settings['resource_ids'])->count()!==count($settings['resource_ids']))
                ||($settings['section_id']&&!$module->subsections()->whereKey($settings['section_id'])->exists())
                ||($settings['resource_id']&&!$module->allResources()->whereKey($settings['resource_id'])->exists())) {
                $state['message']='A selected source or placement changed. Existing validated questions are preserved.';
                $job->update(['state'=>$state,'status'=>'paused']); return $job;
            }
            $test=$job->test_id?TrainingTest::whereKey($job->test_id)->lockForUpdate()->with('questions')->first():null;
            if ($job->test_id&&(!$test||$test->isPublished()||$test->questions->count()!==count($state['completed']))) {
                $state['message']='The draft changed during generation. No new questions were saved.';
                $job->update(['state'=>$state,'status'=>'paused']); return $job;
            }
            if ((!$test && !empty($state['completed'])) || ($test && $test->questions->pluck('id')->map(fn($v)=>(int)$v)->sort()->values()->all()!==collect($state['completed'])->map(fn($v)=>(int)$v)->sort()->values()->all())) {
                $state['message']='The saved draft was removed or its questions changed. No new questions were saved.';
                $job->update(['state'=>$state,'status'=>'paused']); return $job;
            }
            $previous=$test?$test->questions->pluck('question')->all():[];
            $beforeCount=count($state['completed']);
            foreach($generated['questions'] as $slot=>$question){
                if(isset($state['completed'][$slot])||AiAssessmentProvider::duplicate($question['question'],$previous))continue;
                if(!$test){
                    $test=$module->trainingTests()->create([
                        'title'=>$settings['title'],'description'=>$settings['description']?:'AI-generated draft. Review all evidence, answers and rubrics before publishing.',
                        'placement_type'=>$settings['placement_type'],'resource_id'=>$settings['resource_id'],'pass_percentage'=>$settings['pass_percentage'],
                        'answer_lock_mode'=>$settings['answer_lock_mode'],'max_attempts'=>$settings['max_attempts']??null,'is_published'=>false,'sort_order'=>(int)$module->trainingTests()->max('sort_order')+1,
                        // New AI drafts only. Existing snapshot values are never changed.
                        'published_snapshot'=>['format'=>'zd-ai-test-v1','generation_job_id'=>$job->id,'section_id'=>$settings['placement_type']==='section'?$settings['section_id']:null,'duration_minutes'=>$settings['duration_minutes'],'requested_count'=>$settings['count'],'requested_marks'=>$settings['total_marks']],
                    ]);
                    $job->test_id=$test->id;
                }
                $created=$test->questions()->create($question);
                $state['completed'][$slot]=$created->id; $previous[]=$question['question'];
            }
            unset($state['error_code']);
            $done=count($state['completed']);
            $status=$done===$settings['count']?'complete':($done===$beforeCount?'paused':'ready');
            $state['message']=$status==='complete'?'Requested question count saved. Review the unpublished draft.':($status==='paused'?'No valid new questions were returned. Check the selected sources before resuming.':'Validated batch saved. Missing or invalid items will be requested in the next batch.');
            $job->fill(['state'=>$state,'status'=>$status])->save();
            return $job;
        },3);
        return $this->json(['job'=>$this->summary($job)],$error?$error->status:200);
    }

    /** Extend an unpublished generated draft without replacing any existing question.
     * This operation is idempotent; provider work is subsequently done by step(). */
    public function extend(Request $request,string $id): JsonResponse
    {
        $job=$this->owned($request,$id);$max=AiAssessmentSettings::limits()['maxQuestions'];
        $data=$request->validate([
            'extension_id'=>'required|uuid','count'=>'required|integer|min:1|max:'.$max,
            'distribution'=>'required|array:'.implode(',',AiAssessmentSettings::TYPES),
            'distribution.*'=>'required|integer|min:0|max:'.$max,'points_per_question'=>'required|integer|min:1|max:100',
        ]);
        if(array_sum($data['distribution'])!==(int)$data['count'])$this->invalid('distribution','The additional distribution must equal its question count.');
        $reference=strtolower($data['extension_id']);
        $job=DB::transaction(function()use($job,$data,$max,$reference){
            User::whereKey($job->user_id)->lockForUpdate()->firstOrFail();
            $job=Job::whereKey($job->id)->lockForUpdate()->firstOrFail();
            $state=$job->state;
            if(isset($state['extensions'][$reference]))return $job;
            abort_unless($job->status==='complete'&&$job->test_id,409,'Finish the original generation first.');
            abort_if(!empty($state['revision_lease'])&&($state['revision_until']??0)>time(),409,'A question regeneration is in progress.');
            $module=TrainingCourse::whereKey($job->course_id)->lockForUpdate()->firstOrFail();
            $test=TrainingTest::whereKey($job->test_id)->lockForUpdate()->with('questions')->firstOrFail();
            abort_unless(!$test->isPublished()&&! \App\Models\TrainingTestAttempt::where('training_test_id',$test->id)->exists(),409,'Only an unpublished draft with no attempts can be extended.');
            $count=$test->questions->count();$total=(int)$test->questions->sum('points');
            if($count+(int)$data['count']>$max||$total+(int)$data['count']*(int)$data['points_per_question']>65535)$this->invalid('count','The extended draft exceeds the configured count or total marks limit.');
            $plan=[];$completed=[];$slot=0;
            foreach($test->questions as $question){
                $slot++;
                $plan[]=['slot'=>$slot,'type'=>$question->question_type,'points'=>$question->points];
                $completed[$slot]=$question->id;
            }
            // Existing questions retain IDs, content, points and sort order.
            $slot=max($slot,(int)$test->questions->max('sort_order'));
            $dist=$data['distribution'];
            do {
                $added=false;
                foreach(AiAssessmentSettings::TYPES as $type){
                    if(($dist[$type]??0)<1)continue;
                    $dist[$type]--;$added=true;$slot++;
                    $plan[]=['slot'=>$slot,'type'=>$type,'points'=>(int)$data['points_per_question']];
                }
            }while($added);
            $settings=$job->settings;
            $settings['count']=$count+(int)$data['count'];
            $settings['total_marks']=$total+(int)$data['count']*(int)$data['points_per_question'];
            $settings['max_calls']+=(int)ceil($data['count']/$settings['batch_size'])*3+5;
            $state['completed']=$completed;
            $state['extensions'][$reference]=['count'=>(int)$data['count'],'at'=>now()->toIso8601String()];
            $state['message']='Additional questions planned. Resume generation to save them.';
            $metadata=$test->aiSettings();$metadata['requested_count']=$settings['count'];$metadata['requested_marks']=$settings['total_marks'];
            $test->update(['published_snapshot'=>$metadata]);
            $job->update(['settings'=>$settings,'plan'=>$plan,'state'=>$state,'status'=>'ready']);
            return $job;
        },3);
        return $this->json(['job'=>$this->summary($job)]);
    }

    /** Explicit administrator action. Only a new, unpublished draft question can
     * be replaced, and its prior data is retained in the generation audit state. */
    public function regenerate(Request $request,string $id,AiAssessmentProvider $provider): JsonResponse
    {
        $job=$this->owned($request,$id);
        $data=$request->validate(['question_id'=>'required|integer|min:1','revision_id'=>'required|uuid']);
        try{AiAssessmentSettings::provider();}catch(AiGenerationException $e){return $this->failure($e);}
        $reference=strtolower($data['revision_id']);
        $claim=DB::transaction(function()use($job,$data,$reference){
            User::whereKey($job->user_id)->lockForUpdate()->firstOrFail();
            $job=Job::whereKey($job->id)->lockForUpdate()->firstOrFail();
            $state=$job->state;$settings=$job->settings;
            if(isset($state['revisions'][$reference]))return ['job'=>$job,'lease'=>null];
            abort_unless($job->status==='complete'&&$job->test_id,409,'Finish generation before replacing a draft question.');
            abort_if(!empty($state['revision_lease'])&&($state['revision_until']??0)>time(),409,'Another question regeneration is running.');
            $test=TrainingTest::whereKey($job->test_id)->lockForUpdate()->with('questions')->firstOrFail();
            abort_unless(!$test->isPublished()&&!\App\Models\TrainingTestAttempt::where('training_test_id',$test->id)->exists(),409,'Published or attempted assessments cannot be regenerated in place.');
            $question=$test->questions->firstWhere('id',(int)$data['question_id']);abort_unless($question,404);
            $today=now()->toDateString();$calls=0;
            foreach(Job::where('user_id',$job->user_id)->where('updated_at','>=',now()->startOfDay())->cursor() as $item)$calls+=(int)($item->state['call_dates'][$today]??0);
            abort_if($calls>=AiAssessmentSettings::limits()['dailyCalls']||($state['calls']??0)>=$settings['max_calls']||count($state['revisions']??[])>=100,429,'AI call or revision budget reached.');
            $lease=(string)Str::uuid();
            $state['revision_lease']=$lease;$state['revision_until']=time()+180;
            $state['calls']++;$state['call_dates'][$today]=($state['call_dates'][$today]??0)+1;$state['unknown_usage_calls']++;
            $job->update(['state'=>$state]);
            $all=$job->sources;$start=($state['calls']-1)%count($all);$sources=[];$length=0;
            for($i=0;$i<count($all);$i++){$source=$all[($start+$i)%count($all)];if($length+mb_strlen($source['text'])>24000)break;$sources[]=$source;$length+=mb_strlen($source['text']);}
            $previous=$test->questions->pluck('question')->all();$avoid=[$question->question];$chars=mb_strlen($question->question);
            foreach(array_reverse($previous) as $stem){if($stem===$question->question)continue;if($chars+mb_strlen($stem)>16000)break;$avoid[]=$stem;$chars+=mb_strlen($stem);}
            return ['job'=>$job,'lease'=>$lease,'original'=>$question->getRawOriginal(),'question_id'=>$question->id,
                'slots'=>[['slot'=>1,'type'=>$question->question_type,'points'=>$question->points]],'sources'=>$sources,'previous'=>$avoid];
        },3);
        if(!$claim['lease'])return $this->json(['job'=>$this->summary($claim['job'])]);
        $generated=null;$error=null;
        try{$generated=$provider->questions($claim['slots'],$claim['sources'],$claim['job']->settings,$claim['previous']);}
        catch(AiGenerationException $e){$error=$e;}
        catch(\Throwable){$error=new AiGenerationException('Regeneration interrupted. The original question is unchanged.',502,'ai_unavailable');}
        $outcome=DB::transaction(function()use($claim,$generated,$error,$reference){
            $job=Job::whereKey($claim['job']->id)->lockForUpdate()->firstOrFail();$state=$job->state;
            if(($state['revision_lease']??null)!==$claim['lease'])return ['job'=>$job,'status'=>409,'message'=>'Regeneration lease expired.'];
            unset($state['revision_lease'],$state['revision_until']);
            if($generated&&$generated['tokens']!==null){$state['unknown_usage_calls']=max(0,$state['unknown_usage_calls']-1);$state['input_tokens']+=$generated['tokens']['input'];$state['output_tokens']+=$generated['tokens']['output'];}
            $candidate=$generated['questions'][1]??null;
            $test=$job->test_id?TrainingTest::whereKey($job->test_id)->lockForUpdate()->with('questions')->first():null;
            $question=$test?->questions->firstWhere('id',$claim['question_id']);
            $safe=$job->status==='complete'&&$test&&!$test->isPublished()&&$question&&$question->getRawOriginal()===$claim['original']&&!\App\Models\TrainingTestAttempt::where('training_test_id',$test->id)->exists();
            if($error||!$candidate||!$safe||AiAssessmentProvider::duplicate($candidate['question'],$test?->questions->pluck('question')->all()??[])){
                $message=$error?->getMessage()??'No valid unique replacement was saved. The original question is unchanged.';
                $state['message']=$message;$job->update(['state'=>$state]);
                return ['job'=>$job,'status'=>$error?->status??409,'message'=>$message];
            }
            $state['revisions'][$reference]=['question_id'=>$question->id,'before'=>$question->only(['question','question_type','options','correct_answer','points','sort_order']),'at'=>now()->toIso8601String()];
            unset($candidate['sort_order']); // preserve the administrator's ordering
            $question->fill($candidate)->save();
            $state['message']='Selected draft question regenerated. Review the new answer and source evidence.';
            $job->update(['state'=>$state]);
            return ['job'=>$job,'status'=>200,'message'=>$state['message']];
        },3);
        return $this->json(['job'=>$this->summary($outcome['job']),'message'=>$outcome['message']],$outcome['status']);
    }

    private function owned(Request $request,string $id): Job
    {
        abort_unless(Str::isUuid($id)&&Schema::hasTable(AiAssessmentSchema::TABLE),404);
        return Job::where('user_id',$request->user()->id)->findOrFail(strtolower($id));
    }
    private function summary(Job $job,bool $includeDraft=true): array
    {
        $state=$job->state; $settings=$job->settings;
        $summary=['id'=>$job->id,'test_id'=>$job->test_id,'status'=>$job->status,'title'=>$settings['title'],'requested'=>$settings['count'],
            'generated'=>count($state['completed']??[]),'total_marks'=>$settings['total_marks'],'calls'=>$state['calls'],'max_calls'=>$settings['max_calls'],
            'input_tokens'=>$state['input_tokens'],'output_tokens'=>$state['output_tokens'],'unknown_usage_calls'=>$state['unknown_usage_calls'],'message'=>$state['message']??null,'error_code'=>$state['error_code']??null,'updated_at'=>$job->updated_at?->toIso8601String()];
        if($includeDraft&&$job->test_id){
            $test=TrainingTest::with('questions')->find($job->test_id);
            if($test)$summary['draft']=app(AdminTrainingModuleController::class)->serializeAiDraft($test);
        }
        return $summary;
    }
    private function invalid(string $field,string $message):never { throw ValidationException::withMessages([$field=>[$message]]); }
    private function failure(AiGenerationException $e):JsonResponse {return $this->json(['message'=>$e->getMessage(),'code'=>$e->errorCode],$e->status);}
    private function json(array $body,int $status=200):JsonResponse {return response()->json($body,$status,['Cache-Control'=>'private, no-store'],JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_UNICODE);}
}
