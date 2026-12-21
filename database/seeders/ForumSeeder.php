<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\ForumCategory;
use App\Models\ForumThread;
use App\Models\User;
use Illuminate\Database\Seeder;

class ForumSeeder extends Seeder
{
    public function run(): void
    {
        $announcements = ForumCategory::firstOrCreate(
            ['slug' => 'announcements'],
            [
                'name' => 'Announcements',
                'description' => 'Important updates and notices from Admins and Super Admins.',
                'color' => 'amber',
                'sort_order' => 1,
                'admin_only_threads' => true,
            ]
        );

        ForumCategory::firstOrCreate(
            ['slug' => 'general-discussion'],
            [
                'name' => 'General Discussion',
                'description' => 'Open conversations, planning, and updates for everyone on the tailnet.',
                'color' => 'emerald',
                'sort_order' => 2,
                'admin_only_threads' => false,
            ]
        );

        ForumCategory::firstOrCreate(
            ['slug' => 'files-and-help'],
            [
                'name' => 'Files & Tech Help',
                'description' => 'Ask for Drive folder access, file requests, or Tailscale device help.',
                'color' => 'sky',
                'sort_order' => 3,
                'admin_only_threads' => false,
            ]
        );

        $superAdmin = User::role(UserRole::SuperAdmin->value)->first() ?? User::first();

        if ($superAdmin !== null) {
            ForumThread::firstOrCreate(
                [
                    'category_id' => $announcements->id,
                    'title' => 'Welcome to the Cavern of Gianne Forum',
                ],
                [
                    'user_id' => $superAdmin->id,
                    'body' => "Use this forum for announcements, organized discussions, and Drive file requests so important topics do not get buried in live chat.\n\nNeed upload access to a specific Drive folder? Post a request in Files & Tech Help and an Admin will review it.",
                    'is_pinned' => true,
                    'is_locked' => false,
                    'last_activity_at' => now(),
                ]
            );
        }
    }
}
