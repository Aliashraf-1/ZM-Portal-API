<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TrainingCourse;
use App\Models\TrainingProgress;
use App\Models\TrainingResource;
use App\Models\TrainingSubsection;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TrainingController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $courses = TrainingCourse::query()
            ->where('is_active', true)
            ->with(['resources', 'subsections.resources'])
            ->orderBy('sort_order')
            ->get();

        return response()->json([
            'courses' => $courses->map(fn (TrainingCourse $course): array => $this->serializeCourse($course, $user, false)),
        ]);
    }

    public function show(Request $request, string $slug): JsonResponse
    {
        $user = $request->user();
        $course = TrainingCourse::query()
            ->where('slug', $slug)
            ->where('is_active', true)
            ->with(['resources', 'subsections.resources'])
            ->firstOrFail();

        if (!$this->isUnlocked($user, $course)) {
            return response()->json(['message' => 'Complete the previous training time target to unlock this course.'], 403);
        }

        return response()->json(['course' => $this->serializeCourse($course, $user, true)]);
    }

    public function progress(Request $request): JsonResponse
    {
        $user = $request->user();
        $rows = $user->trainingProgress()->with(['course', 'subsection'])->get();
        $courses = TrainingCourse::where('is_active', true)->orderBy('sort_order')->get();
        $result = [];
        foreach ($courses as $course) {
            $courseRows = $rows->where('course_id', $course->id);
            $sectionTimes = [];
            foreach ($courseRows->whereNotNull('subsection_id') as $row) {
                if ($row->subsection) $sectionTimes[$row->subsection->slug] = (int) $row->seconds_spent;
            }
            $seconds = (int) $courseRows->sum('seconds_spent');
            $result[$course->slug] = [
                'seconds' => $seconds,
                'estimatedSeconds' => (int) $course->estimated_minutes * 60,
                'completed' => $seconds >= (int) $course->estimated_minutes * 60,
                'sections' => $sectionTimes,
            ];
        }
        return response()->json([
            'courses' => $result,
            'totalTrainingSeconds' => (int) $rows->sum('seconds_spent'),
        ]);
    }

    public function isUnlocked(User $user, TrainingCourse $course): bool
    {
        $previous = TrainingCourse::query()
            ->where('is_active', true)
            ->where('sort_order', '<', $course->sort_order)
            ->orderByDesc('sort_order')
            ->first();

        if (!$previous) return true;
        $seconds = TrainingProgress::query()
            ->where('user_id', $user->id)
            ->where('course_id', $previous->id)
            ->sum('seconds_spent');
        return (int) $seconds >= (int) $previous->estimated_minutes * 60;
    }

    public function courseSeconds(User $user, TrainingCourse $course): int
    {
        return (int) TrainingProgress::query()
            ->where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->sum('seconds_spent');
    }

    private function serializeCourse(TrainingCourse $course, User $user, bool $withSections): array
    {
        $seconds = $this->courseSeconds($user, $course);
        $unlocked = $this->isUnlocked($user, $course);
        $data = [
            'id' => $course->id,
            'slug' => $course->slug,
            'title' => $course->title,
            'icon' => $course->icon,
            'shortDesc' => $course->short_description,
            'heroHeading' => $course->hero_heading ?: $course->title,
            'heroDescription' => $course->hero_description ?: $course->overview,
            'overview' => $course->overview,
            'estimatedMinutes' => (int) $course->estimated_minutes,
            'sortOrder' => (int) $course->sort_order,
            'progressSeconds' => $seconds,
            'isUnlocked' => $unlocked,
            'isCompleted' => $seconds >= (int) $course->estimated_minutes * 60,
            'resources' => $course->resources->map(fn (TrainingResource $resource): array => $this->serializeResource($resource))->values(),
        ];

        if ($withSections) {
            $data['subsections'] = $course->subsections
                ->where('is_active', true)
                ->values()
                ->map(function (TrainingSubsection $section) use ($user): array {
                    $seconds = (int) TrainingProgress::query()
                        ->where('user_id', $user->id)
                        ->where('course_id', $section->course_id)
                        ->where('subsection_id', $section->id)
                        ->sum('seconds_spent');
                    return [
                        'id' => $section->id,
                        'slug' => $section->slug,
                        'title' => $section->title,
                        'content' => $section->content,
                        'estimatedMinutes' => (int) $section->estimated_minutes,
                        'progressSeconds' => $seconds,
                        'isCompleted' => $seconds >= (int) $section->estimated_minutes * 60,
                        'resources' => $section->resources->map(fn (TrainingResource $resource): array => $this->serializeResource($resource))->values(),
                    ];
                });
        }

        return $data;
    }

    private function serializeResource(TrainingResource $resource): array
    {
        return [
            'id' => $resource->id,
            'type' => $resource->type,
            'title' => $resource->title,
            'url' => $resource->file_path ? '/storage/'.$resource->file_path : $resource->url,
            'sortOrder' => (int) $resource->sort_order,
            'mimeType' => $resource->mime_type,
            'metadata' => $resource->metadata,
        ];
    }
}
