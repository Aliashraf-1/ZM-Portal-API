<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class PortalNotificationService
{
    public const CATEGORIES = ['registration','login','training_started','resource_started','resource_completed','section_completed','module_completed','assessment_started','assessment_submitted','assessment_result','attempts_exhausted','announcement','system_error'];
    private const DEFAULT_OFF = ['training_started','resource_started','assessment_started'];
    private ?bool $available = null;

    public function ready(): bool
    {
        return $this->available ??= Schema::hasTable('portal_notification_events')
            && Schema::hasTable('portal_notifications')
            && Schema::hasTable('portal_notification_mutes')
            && Schema::hasTable('portal_notification_preferences');
    }

    public function preferences(int $userId): array
    {
        $saved = DB::table('portal_notification_preferences')->where('user_id',$userId)->pluck('enabled','category');
        return collect(self::CATEGORIES)->mapWithKeys(fn($key) => [$key=>$saved->has($key) ? (bool)$saved[$key] : !in_array($key,self::DEFAULT_OFF,true)])->all();
    }

    // All calls are made only after the related LMS operation commits. A missing
    // optional schema or notification failure must never undo a successful login,
    // assessment submission, or learning credit. Record the event even if muted.
    public function record(User $actor, string $category, string $key, string $title, string $message, ?string $learnerUrl = null): void
    {
        try {
            if (!$this->ready()) return;
            $this->persistAutomatic($actor,$category,$key,$title,$message,$learnerUrl);
        } catch (\Throwable $e) {
            try { Log::warning('portal_notification_event_failed',['category'=>$category,'error_type'=>get_class($e)]); } catch (\Throwable) {}
        }
    }

    private function persistAutomatic(User $actor,string $category,string $key,string $title,string $message,?string $learnerUrl): void
    {
        if (!in_array($category,self::CATEGORIES,true)) return;
        DB::transaction(function () use ($actor,$category,$key,$title,$message,$learnerUrl): void {
            $now=now();
            $inserted=DB::table('portal_notification_events')->insertOrIgnore([
                'event_key'=>$key,'actor_id'=>$actor->id,'category'=>$category,'title'=>mb_substr($title,0,190),
                'message'=>mb_substr($message,0,4000),'priority'=>'normal','created_at'=>$now,
            ]);
            if (!$inserted) return;
            $event=DB::table('portal_notification_events')->where('event_key',$key)->value('id');
            $adminIds=User::where('role','admin')->where('id','!=',$actor->id)->pluck('id')->all();
            $muted=DB::table('portal_notification_mutes')->whereIn('admin_id',$adminIds)->where('actor_id',$actor->id)
                ->whereIn('category',['all',$category])->where(fn($q)=>$q->whereNull('muted_until')->orWhere('muted_until','>',$now))
                ->pluck('admin_id')->map(fn($id)=>(int)$id)->all();
            $disabled=DB::table('portal_notification_preferences')->whereIn('user_id',$adminIds)->where('category',$category)->where('enabled',false)->pluck('user_id')->map(fn($id)=>(int)$id)->all();
            $enabled=in_array($category,self::DEFAULT_OFF,true)
                ? DB::table('portal_notification_preferences')->whereIn('user_id',$adminIds)->where('category',$category)->where('enabled',true)->pluck('user_id')->map(fn($id)=>(int)$id)->all()
                : null;
            $rows=[];
            foreach ($adminIds as $id) {
                if ($category!=='system_error' && (in_array((int)$id,$muted,true)||in_array((int)$id,$disabled,true)||($enabled!==null&&!in_array((int)$id,$enabled,true)))) continue;
                $rows[]=['event_id'=>$event,'recipient_id'=>$id,'action_url'=>'/admin/users?user='.$actor->id,'created_at'=>$now];
            }
            if ($learnerUrl!==null && $actor->role!=='admin' && ($this->preferences($actor->id)[$category]??true)) {
                $rows[]=['event_id'=>$event,'recipient_id'=>$actor->id,'action_url'=>$learnerUrl,'created_at'=>$now];
            }
            foreach (array_chunk($rows,200) as $batch) DB::table('portal_notifications')->insertOrIgnore($batch);
        },3);
    }

    public function submission(User $actor, int $attemptId, string $testTitle, array $result): void
    {
        $pending=($result['status']??'')==='pending_review';
        $description=$actor->name.' submitted '.$testTitle.'.';
        $this->record($actor,'assessment_submitted','assessment-submitted:'.$attemptId,'Assessment submitted',
            $description.($pending?' Awaiting manual review.':''),null);
        if (!$pending) $this->result($actor,$attemptId,$testTitle,$result);
        if (($result['attemptsRemaining']??null)===0 && ($result['passed']??null)!==true) {
            $this->record($actor,'attempts_exhausted','assessment-exhausted:'.$attemptId,'Assessment attempts exhausted',$description,'/my-assessments');
        }
    }

    public function result(User $actor,int $attemptId,string $testTitle,array $result): void
    {
        if (($result['status']??'')!=='completed') return;
        $earned=$result['earnedPoints']??$result['earned_points']??null;
        $total=$result['totalPoints']??$result['total_points']??null;
        $passed=($result['passed']??false)===true;
        $this->record($actor,'assessment_result','assessment-result:'.$attemptId,$passed?'Assessment passed':'Assessment result',
            $actor->name.' completed '.$testTitle.'. '.($earned!==null&&$total!==null?$earned.'/'.$total.' points. ':'').($passed?'Passed.':'Not passed.'),'/history#assessment-history');
    }

    public function manual(User $sender,array $ids,array $data): array
    {
        $key='announcement:'.$sender->id.':'.strtolower($data['request_id']);
        $hash=hash('sha256',json_encode([$ids,$data['title'],$data['message'],$data['priority'],$data['action_url']??null],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
        return DB::transaction(function () use ($sender,$ids,$data,$key,$hash): array {
            User::whereKey($sender->id)->lockForUpdate()->firstOrFail();
            $existing=DB::table('portal_notification_events')->where('event_key',$key)->first();
            if ($existing) {
                abort_unless(hash_equals((string)$existing->payload_hash,$hash),409,'This notification reference was used for a different message or recipient list.');
                return ['eventId'=>$existing->id,'recipientCount'=>DB::table('portal_notifications')->where('event_id',$existing->id)->count(),'recovered'=>true];
            }
            $now=now();
            $event=DB::table('portal_notification_events')->insertGetId([
                'event_key'=>$key,'actor_id'=>$sender->id,'category'=>'announcement','title'=>$data['title'],
                'message'=>$data['message'],'priority'=>$data['priority'],'payload_hash'=>$hash,'created_at'=>$now,
            ]);
            foreach(array_chunk($ids,200) as $batch) {
                DB::table('portal_notifications')->insert(array_map(fn($id)=>[
                    'event_id'=>$event,'recipient_id'=>$id,'action_url'=>$data['action_url']??null,'created_at'=>$now,
                ],$batch));
            }
            return ['eventId'=>$event,'recipientCount'=>count($ids),'recovered'=>false];
        },3);
    }
}
