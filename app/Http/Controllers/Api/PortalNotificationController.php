<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TrainingCourse;
use App\Models\TrainingProgress;
use App\Models\User;
use App\Services\PortalNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PortalNotificationController extends Controller
{
    public function __construct(private readonly PortalNotificationService $notifications) {}

    private function requireReady(): void
    {
        abort_unless($this->notifications->ready(),503,'Notifications are not prepared on this server. An administrator must run the additive notification migration.');
    }

    private function json(array $body,int $status=200): JsonResponse
    {
        return response()->json($body,$status,['Cache-Control'=>'private, no-store'],JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_UNICODE);
    }

    private function unread(int $id): int
    {
        return DB::table('portal_notifications')->where('recipient_id',$id)->whereNull('read_at')->count();
    }

    public function index(Request $request): JsonResponse
    {
        $this->requireReady();
        $id=$request->user()->id;
        $data=$request->validate(['page'=>'sometimes|integer|min:1|max:10000']);
        $page=DB::table('portal_notifications as n')->join('portal_notification_events as e','e.id','=','n.event_id')
            ->where('n.recipient_id',$id)->select('n.id','n.action_url','n.read_at','n.created_at','e.actor_id','e.category','e.title','e.message','e.priority')
            ->orderByDesc('n.id')->simplePaginate(20,['*'],'page',$data['page']??1);
        return $this->json(['items'=>$page->items(),'unreadCount'=>$this->unread($id),'hasMore'=>$page->hasMorePages(),'page'=>$page->currentPage()]);
    }

    public function read(Request $request,int $id): JsonResponse
    {
        $this->requireReady();
        $query=DB::table('portal_notifications')->where('recipient_id',$request->user()->id)->where('id',$id);
        abort_unless((clone $query)->exists(),404);
        $query->whereNull('read_at')->update(['read_at'=>now()]);
        return $this->json(['unreadCount'=>$this->unread($request->user()->id)]);
    }

    public function readAll(Request $request): JsonResponse
    {
        $this->requireReady();
        DB::table('portal_notifications')->where('recipient_id',$request->user()->id)->whereNull('read_at')->update(['read_at'=>now()]);
        return $this->json(['unreadCount'=>$this->unread($request->user()->id)]);
    }

    public function preferences(Request $request): JsonResponse
    {
        $this->requireReady();
        return $this->json(['preferences'=>$this->notifications->preferences($request->user()->id)]);
    }

    public function savePreference(Request $request): JsonResponse
    {
        $this->requireReady();
        $data=$request->validate(['category'=>['required',Rule::in(PortalNotificationService::CATEGORIES)],'enabled'=>'required|boolean']);
        abort_if($data['category']==='system_error',422,'Critical system notices cannot be muted.');
        DB::table('portal_notification_preferences')->upsert([['user_id'=>$request->user()->id,'category'=>$data['category'],'enabled'=>$data['enabled']]],['user_id','category'],['enabled']);
        return $this->preferences($request);
    }

    public function muteState(Request $request,int $userId): JsonResponse
    {
        $this->requireReady();
        User::findOrFail($userId);
        return $this->json(['mutes'=>DB::table('portal_notification_mutes')->where('admin_id',$request->user()->id)->where('actor_id',$userId)
            ->where(fn($q)=>$q->whereNull('muted_until')->orWhere('muted_until','>',now()))->get(['category','muted_until'])]);
    }

    public function mute(Request $request,int $userId): JsonResponse
    {
        $this->requireReady();
        User::findOrFail($userId);
        $data=$request->validate(['category'=>['required',Rule::in(array_merge(['all'],PortalNotificationService::CATEGORIES))],'duration'=>['required',Rule::in(['none','hour','day','week','forever'])]]);
        abort_if($data['category']==='system_error',422,'Critical system notices cannot be muted.');
        $keys=['admin_id'=>$request->user()->id,'actor_id'=>$userId,'category'=>$data['category']];
        if ($data['duration']==='none') DB::table('portal_notification_mutes')->where($keys)->delete();
        else {
            $until=match($data['duration']) {'hour'=>now()->addHour(),'day'=>now()->addDay(),'week'=>now()->addWeek(),default=>null};
            DB::table('portal_notification_mutes')->upsert([$keys+['muted_until'=>$until]],['admin_id','actor_id','category'],['muted_until']);
        }
        return $this->muteState($request,$userId);
    }

    public function activity(Request $request,int $userId): JsonResponse
    {
        $this->requireReady();
        User::findOrFail($userId);
        $data=$request->validate(['page'=>'sometimes|integer|min:1|max:10000']);
        $events=DB::table('portal_notification_events')->where('actor_id',$userId)->where('category','!=','announcement');
        $logins=(clone $events)->where('category','login');
        $page=(clone $events)->orderByDesc('id')->simplePaginate(25,['id','category','title','message','created_at'],'page',$data['page']??1);
        return $this->json(['items'=>$page->items(),'hasMore'=>$page->hasMorePages(),'page'=>$page->currentPage(),
            'firstRecordedLogin'=>(clone $logins)->min('created_at'),'lastRecordedLogin'=>(clone $logins)->max('created_at'),
            'lastLearningActivity'=>TrainingProgress::where('user_id',$userId)->max('last_activity_at')]);
    }

    private function recipients(Request $request): array
    {
        $data=$request->validate([
            'mode'=>['required',Rule::in(['selected','all','role','module','incomplete','pending_review','failed_attempt'])],
            'user_ids'=>'required_if:mode,selected|array|max:5000','user_ids.*'=>'integer|distinct|exists:users,id',
            'role_id'=>'required_if:mode,role|integer|exists:training_roles,id',
            'module_id'=>'required_if:mode,module,incomplete|integer|exists:training_courses,id',
        ]);
        $mode=$data['mode'];
        $query=User::query()->orderBy('id');
        if ($mode==='selected') $query->whereIn('id',$data['user_ids']);
        if ($mode==='role') $query->whereHas('roles',fn($q)=>$q->where('training_roles.id',$data['role_id']));
        if (in_array($mode,['pending_review','failed_attempt'],true)) {
            $query->whereIn('id',DB::table('training_test_attempts')->select('user_id')->where('status',$mode==='pending_review'?'pending_review':'completed')
                ->when($mode==='failed_attempt',fn($q)=>$q->where('passed',false)));
        }
        $ids=[];
        if (in_array($mode,['module','incomplete'],true)) {
            $course=TrainingCourse::findOrFail($data['module_id']);
            abort_unless($course->is_active,422,'Choose an active module.');
            $training=app(TrainingController::class);
            foreach ($query->where('role','!=','admin')->cursor() as $learner) {
                $training->resetAccessCache();
                if (!$training->courseAccessible($learner,$course)) continue;
                if ($mode==='incomplete') {
                    $passed=(bool)TrainingProgress::where('user_id',$learner->id)->where('course_id',$course->id)->where('scope_key','course')->value('test_passed');
                    if ($training->isCourseCompleted($course,$training->courseSeconds($learner,$course),$passed,$learner)) continue;
                }
                $ids[]=(int)$learner->id;
                abort_if(count($ids)>5000,422,'Choose a smaller recipient group (maximum 5000).');
            }
        } else $ids=$query->limit(5001)->pluck('id')->map(fn($id)=>(int)$id)->all();
        abort_if(count($ids)>5000,422,'Choose a smaller recipient group (maximum 5000).');
        sort($ids,SORT_NUMERIC);
        return $ids;
    }

    private function recipientHash(array $ids): string
    {
        return hash('sha256',implode(',',$ids));
    }

    public function preview(Request $request): JsonResponse
    {
        $this->requireReady();
        $ids=$this->recipients($request);
        return $this->json(['recipientCount'=>count($ids),'recipientHash'=>$this->recipientHash($ids)]);
    }

    public function send(Request $request): JsonResponse
    {
        $this->requireReady();
        $ids=$this->recipients($request);
        $data=$request->validate(['request_id'=>'required|uuid','recipient_hash'=>'required|string|size:64','title'=>'required|string|max:190',
            'message'=>'required|string|max:4000','priority'=>['required',Rule::in(['normal','important','urgent'])],
            'related_module_id'=>'sometimes|nullable|integer|exists:training_courses,id']);
        abort_unless(count($ids)>0,422,'Choose at least one recipient.');
        abort_unless(hash_equals($this->recipientHash($ids),$data['recipient_hash']),409,'Recipients changed. Preview and confirm again.');
        $data['action_url']=!empty($data['related_module_id'])?'/training/'.rawurlencode((string)TrainingCourse::findOrFail($data['related_module_id'])->slug):null;
        $result=$this->notifications->manual($request->user(),$ids,$data);
        return $this->json($result,$result['recovered']?200:201);
    }

    public function sent(Request $request): JsonResponse
    {
        $this->requireReady();
        $page=DB::table('portal_notification_events')->where('actor_id',$request->user()->id)->where('category','announcement')->orderByDesc('id')->simplePaginate(20);
        $items=collect($page->items())->map(fn($event)=>[
            'id'=>$event->id,'title'=>$event->title,'message'=>$event->message,'priority'=>$event->priority,'created_at'=>$event->created_at,
            'recipientCount'=>DB::table('portal_notifications')->where('event_id',$event->id)->count(),
            'readCount'=>DB::table('portal_notifications')->where('event_id',$event->id)->whereNotNull('read_at')->count(),
        ])->all();
        return $this->json(['items'=>$items,'page'=>$page->currentPage(),'hasMore'=>$page->hasMorePages()]);
    }
}
