<?php

namespace Database\Seeders;

use App\Models\TrainingCourse;
use Illuminate\Database\Seeder;

class TrainingCourseSeeder extends Seeder
{
    public function run(): void
    {
        $courses = [
            [
                'slug' => 'about-job', 'title' => 'About Job', 'icon' => 'briefcase',
                'short_description' => 'Get clear on the role, responsibilities, and standards of a Zameen Dost property professional.',
                'hero_heading' => 'Your role. Your impact.',
                'hero_description' => 'Start with the people behind every property decision. Learn how to represent clients and Zameen Dost with care.',
                'overview' => 'Welcome to Zameen Dost. This orientation explains the purpose of the role, how to represent clients and the company, and what a professional day-to-day workflow looks like. Start with the client’s needs, keep records accurate, communicate clearly, and escalate questions rather than guessing.',
                'estimated_minutes' => 15, 'sort_order' => 1, 'is_active' => true,
            ],
            [
                'slug' => 'short-mba-real-estate', 'title' => 'Short MBA in Real Estate', 'icon' => 'graduation-cap',
                'short_description' => 'Build a practical foundation in property markets, valuation, documentation, and client service.',
                'hero_heading' => 'Understand the business of property.',
                'hero_description' => 'A concise, practical foundation for confident real-estate conversations and better client service.',
                'overview' => 'A practical introduction to the real-estate business: market research, property types, pricing, due diligence, transaction documentation, negotiation, and after-sale service. Use the material as a working foundation and confirm legal or financial requirements with the appropriate professional for each transaction.',
                'estimated_minutes' => 20, 'sort_order' => 2, 'is_active' => true,
            ],
            [
                'slug' => 'our-projects', 'title' => 'Our Projects', 'icon' => 'building-2',
                'short_description' => 'Learn the workflows behind towns, rentals, general property, and our operating program.',
                'hero_heading' => 'Explore how we work.',
                'hero_description' => 'Four practical playbooks for understanding projects, serving clients, and keeping each hand-off clear.',
                'overview' => 'Explore the four operating areas in this module. Each section introduces a repeatable workflow, the information to verify, and the hand-off points where accurate records protect both the client and the business.',
                'estimated_minutes' => 30, 'sort_order' => 3, 'is_active' => true,
                'subsections' => [
                    ['slug' => 'towns', 'title' => 'Towns', 'estimated_minutes' => 12, 'content' => 'Learn to present a planned community clearly: understand the approved master plan and phase boundaries, verify plot or unit details against current records, explain amenities and access without promising unconfirmed features, and record every client enquiry and follow-up. Before a site visit, confirm availability, route, visitor details, and the latest project material with the responsible team.'],
                    ['slug' => 'rental', 'title' => 'Rental', 'estimated_minutes' => 10, 'content' => 'Follow the rental journey from listing intake through handover. Confirm the owner’s authority, property condition, rent and deposit terms, included utilities, and availability dates. Match requirements before arranging a visit, document feedback, verify both parties’ details, and make sure the final written agreement reflects the terms actually accepted.'],
                    ['slug' => 'general-property', 'title' => 'General Property', 'estimated_minutes' => 10, 'content' => 'For a general sale or purchase, capture the client’s brief, verify the property’s location and identifiers, compare recent market information, and arrange due-diligence checks before any commitment. Keep negotiation notes factual, share documents through approved channels, and refer title, tax, or legal questions to qualified professionals.'],
                    ['slug' => 'program', 'title' => 'Program', 'estimated_minutes' => 8, 'content' => 'Use the program workflow to keep work visible and consistent: set a clear objective, assign an owner and due date, record evidence of completion, and communicate blockers early. Close the loop with the client or colleague, update the system of record, and review lessons that can improve the next cycle.'],
                ],
            ],
            [
                'slug' => 'sops-and-kpis', 'title' => 'SOPs and KPIs', 'icon' => 'chart-no-axes-combined',
                'short_description' => 'Follow consistent operating procedures and understand the measures that matter.',
                'hero_heading' => 'Consistency you can measure.',
                'hero_description' => 'Use clear procedures and responsible metrics to create reliable client experiences.',
                'overview' => 'Standard operating procedures make important work repeatable; key performance indicators help the team spot progress and bottlenecks. Learn to use the current approved checklist, keep source data up to date, and review both activity and quality rather than optimizing for volume alone.',
                'estimated_minutes' => 20, 'sort_order' => 4, 'is_active' => true,
            ],
            [
                'slug' => 'digital-tools-training', 'title' => 'Digital Tools Training', 'icon' => 'monitor',
                'short_description' => 'Use the team’s digital workflow to organize leads, listings, follow-ups, and reporting.',
                'hero_heading' => 'Make the tools work for you.',
                'hero_description' => 'Practice a clean digital workflow that keeps leads, property details, and follow-ups organized.',
                'overview' => 'This module is for the digital tools used in daily work. Practice entering complete lead and property information, setting follow-up reminders, keeping notes professional, and using shared reports. Never store client credentials or sensitive documents in an unapproved location.',
                'estimated_minutes' => 25, 'sort_order' => 5, 'is_active' => true,
            ],
        ];

        foreach ($courses as $attributes) {
            $subsections = $attributes['subsections'] ?? [];
            unset($attributes['subsections']);
            $course = TrainingCourse::firstOrCreate(['slug' => $attributes['slug']], $attributes);
            foreach ($subsections as $subIndex => $section) {
                $course->subsections()->firstOrCreate(
                    ['slug' => $section['slug']],
                    $section + ['sort_order' => $subIndex + 1, 'is_active' => true],
                );
            }
        }
    }
}
