<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PortalNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PortalNotificationRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role,string $name): User
    {
        return User::create(['name'=>$name,'email'=>Str::uuid().'@example.test','password'=>'test-password','role'=>$role]);
    }

    public function test_registered_and_signed_in_user_notifies_admin_only_once_per_event_and_keeps_private_data_out(): void
    {
        $admin=$this->user('admin','Admin');
        $registered=$this->postJson('/api/auth/register',['name'=>'New learner','email'=>'new@example.test','password'=>'test-password','password_confirmation'=>'test-password'])->assertCreated();
        $id=$registered->json('user.id');
        $this->postJson('/api/auth/login',['email'=>'new@example.test','password'=>'test-password'])->assertOk();
        $this->postJson('/api/auth/login',['email'=>'new@example.test','password'=>'incorrect'])->assertUnprocessable();
        Sanctum::actingAs($admin);
        $this->getJson('/api/notifications')->assertOk()->assertJsonPath('unreadCount',2)->assertJsonCount(2,'items')->assertJsonMissing(['password'=>'test-password']);
        $this->getJson('/api/admin/users/'.$id.'/activity')->assertOk()->assertJsonCount(2,'items');
        $this->postJson('/api/notifications/read-all')->assertOk()->assertJsonPath('unreadCount',0);
        $this->assertDatabaseCount('portal_notification_events',2);
    }

    public function test_mute_is_per_admin_and_never_removes_recorded_activity(): void
    {
        $one=$this->user('admin','Admin one');
        $two=$this->user('admin','Admin two');
        $learner=$this->user('user','Learner');
        Sanctum::actingAs($one);
        $this->putJson('/api/admin/users/'.$learner->id.'/notification-mute',['category'=>'all','duration'=>'forever'])->assertOk();
        $service=app(PortalNotificationService::class);
        $service->record($learner,'assessment_submitted','fixture-submission:1','Submitted','Test submitted');
        $service->record($learner,'assessment_submitted','fixture-submission:1','Submitted','Test submitted');
        $this->getJson('/api/notifications')->assertOk()->assertJsonPath('unreadCount',0);
        $this->getJson('/api/admin/users/'.$learner->id.'/activity')->assertOk()->assertJsonCount(1,'items');
        Sanctum::actingAs($two);
        $notification=$this->getJson('/api/notifications')->assertOk()->assertJsonPath('unreadCount',1)->json('items.0.id');
        Sanctum::actingAs($learner);
        $this->postJson('/api/notifications/'.$notification.'/read')->assertNotFound();
        $this->getJson('/api/admin/users/'.$learner->id.'/activity')->assertForbidden();
        $this->assertDatabaseCount('portal_notification_events',1);
    }

    public function test_manual_send_requires_preview_and_is_idempotent(): void
    {
        $admin=$this->user('admin','Admin');
        $learner=$this->user('user','Learner');
        $other=$this->user('user','Other');
        Sanctum::actingAs($admin);
        $selection=['mode'=>'selected','user_ids'=>[$learner->id]];
        $hash=$this->postJson('/api/admin/notifications/preview',$selection)->assertOk()->assertJsonPath('recipientCount',1)->json('recipientHash');
        $payload=$selection+['request_id'=>(string)Str::uuid(),'recipient_hash'=>$hash,'title'=>'Training reminder','message'=>'Complete your training.','priority'=>'important'];
        $this->postJson('/api/admin/notifications/send',array_replace($payload,['recipient_hash'=>str_repeat('0',64)]))->assertConflict();
        $this->postJson('/api/admin/notifications/send',$payload)->assertCreated()->assertJsonPath('recipientCount',1);
        $this->postJson('/api/admin/notifications/send',$payload)->assertOk()->assertJsonPath('recovered',true);
        $this->postJson('/api/admin/notifications/send',array_replace($payload,['message'=>'Changed']))->assertConflict();
        Sanctum::actingAs($other);
        $this->getJson('/api/notifications')->assertOk()->assertJsonPath('unreadCount',0);
        Sanctum::actingAs($learner);
        $id=$this->getJson('/api/notifications')->assertOk()->assertJsonPath('unreadCount',1)->json('items.0.id');
        $this->postJson('/api/notifications/'.$id.'/read')->assertOk()->assertJsonPath('unreadCount',0);
        $this->postJson('/api/admin/notifications/send',$payload)->assertForbidden();
        $this->assertDatabaseCount('portal_notifications',1);
    }
}
