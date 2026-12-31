<?php
namespace Tests\Feature;
use App\Models\TrainingCourse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
class AdminMonitoringRegressionTest extends TestCase
{
    use RefreshDatabase;
    public function test_unstarted_assigned_modules_and_resources_are_visible_without_inventing_completion():void
    {
        $admin=User::create(['name'=>'Admin','email'=>'monitor-admin@example.test','password'=>'test','role'=>'admin']);
        $learner=User::create(['name'=>'Learner','email'=>'monitor-user@example.test','password'=>'test','role'=>'user']);
        $course=TrainingCourse::create(['slug'=>'assigned-module','title'=>'Assigned','estimated_minutes'=>10,'sort_order'=>1,'is_active'=>true]);
        $pdf=$course->allResources()->create(['type'=>'pdf','title'=>'Required PDF','required_minutes'=>5,'sort_order'=>1]);
        $video=$course->allResources()->create(['type'=>'video','title'=>'Required video','required_minutes'=>5,'sort_order'=>2]);
        TrainingCourse::create(['slug'=>'locked-module','title'=>'Locked','estimated_minutes'=>10,'sort_order'=>2,'is_active'=>true]);
        Sanctum::actingAs($admin);
        $this->getJson('/api/admin/users/'.$learner->id)->assertOk()->assertJsonPath('summary.modulesTotal',2)->assertJsonPath('summary.modulesCompleted',0)->assertJsonPath('summary.modulesPending',1)->assertJsonPath('summary.modulesLocked',1)->assertJsonPath('modules.0.status','pending')->assertJsonPath('modules.0.documents.0.id',$pdf->id)->assertJsonPath('modules.0.documents.0.status','pending')->assertJsonPath('modules.0.documents.1.id',$video->id)->assertJsonPath('modules.0.documents.1.status','locked');
        $this->getJson('/api/admin/dashboard')->assertOk()->assertJsonPath('recentLearners',0)->assertJsonPath('recordedModuleCompletions',0);
        $this->assertDatabaseCount('training_progress',0);
        Sanctum::actingAs($learner);
        $this->getJson('/api/admin/users/'.$learner->id)->assertForbidden();
    }
}
