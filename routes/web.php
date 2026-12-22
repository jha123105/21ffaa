<?php

use App\Enums\UserRole;
use App\Http\Controllers\Admin\IpControlController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\DriveController;
use App\Http\Controllers\AvatarController;
use App\Http\Controllers\ForumController;
use App\Http\Controllers\MountedDirectoryController;
use App\Models\IpAccessLog;
use App\Models\IpRule;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Auth::check()
        ? redirect()->route('dashboard')
        : redirect()->route('login');
})->name('home');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'create'])->name('login');
    Route::post('/login', [AuthController::class, 'store'])->name('login.store');
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'destroy'])->name('logout');

    Route::get('/users/{user}/avatar', [AvatarController::class, 'show'])->name('users.avatar');

    Route::prefix('settings')->name('settings.')->group(function () {
        Route::get('/', [SettingsController::class, 'index'])->name('index');
        Route::patch('/profile', [SettingsController::class, 'updateProfile'])->name('profile.update');
        Route::post('/avatar', [SettingsController::class, 'updateAvatar'])->name('avatar.update');
        Route::delete('/avatar', [SettingsController::class, 'destroyAvatar'])->name('avatar.destroy');
        Route::put('/password', [SettingsController::class, 'updatePassword'])->name('password.update');
        Route::delete('/sessions/{sessionId}', [SettingsController::class, 'destroySession'])
            ->where('sessionId', '[A-Za-z0-9_-]+')
            ->name('sessions.destroy');
        Route::post('/sessions/revoke-others', [SettingsController::class, 'revokeOtherSessions'])
            ->name('sessions.revoke-others');
        Route::put('/hub', [SettingsController::class, 'updateHub'])
            ->middleware('role:super-admin')
            ->name('hub.update');
        Route::put('/storage', [SettingsController::class, 'updateStorageDirectory'])
            ->middleware('role:super-admin')
            ->name('storage.update');
        Route::post('/storage/move', [SettingsController::class, 'moveStorageFiles'])
            ->middleware('role:super-admin')
            ->name('storage.move');
        Route::put('/uploads', [SettingsController::class, 'updateUploadSettings'])
            ->middleware('role:super-admin')
            ->name('uploads.update');
        Route::post('/mounts', [MountedDirectoryController::class, 'storeMount'])
            ->middleware('role:super-admin')
            ->name('mounts.store');
        Route::patch('/mounts/{mountedDirectory}', [MountedDirectoryController::class, 'updateMount'])
            ->middleware('role:super-admin')
            ->name('mounts.update');
        Route::delete('/mounts/{mountedDirectory}', [MountedDirectoryController::class, 'destroyMount'])
            ->middleware('role:super-admin')
            ->name('mounts.destroy');
        Route::put('/mounts/{mountedDirectory}/permissions', [MountedDirectoryController::class, 'savePermission'])
            ->middleware('role:super-admin')
            ->name('mounts.permissions.save');
        Route::delete('/mounts/{mountedDirectory}/permissions/{permission}', [MountedDirectoryController::class, 'destroyPermission'])
            ->middleware('role:super-admin')
            ->name('mounts.permissions.destroy');
    });

    Route::get('/dashboard', function (Request $request, \App\Services\DriveAccessService $access) {
        $user = $request->user();
        $isAdmin = $user->hasAnyRole([UserRole::SuperAdmin->value, UserRole::Admin->value]);
        $isSuperAdmin = $user->hasRole(UserRole::SuperAdmin->value);

        $recentThreads = \App\Models\ForumThread::query()
            ->with(['category:id,name,slug,color', 'author:id,name,username'])
            ->withCount('posts')
            ->orderByDesc('is_pinned')
            ->orderByDesc('last_activity_at')
            ->limit(4)
            ->get()
            ->map(fn ($thread) => [
                'id' => $thread->id,
                'title' => $thread->title,
                'is_pinned' => (bool) $thread->is_pinned,
                'is_locked' => (bool) $thread->is_locked,
                'posts_count' => (int) $thread->posts_count,
                'category_name' => $thread->category?->name ?? 'General',
                'category_color' => $thread->category?->color ?? 'emerald',
                'author_name' => $thread->author?->name ?? 'Deleted User',
                'last_activity_human' => $thread->last_activity_at?->diffForHumans() ?? '',
            ]);

        $recentFiles = \App\Models\DriveFile::query()
            ->with(['folder:id,name', 'uploader:id,name,username'])
            ->latest('created_at')
            ->limit(40)
            ->get()
            ->filter(fn ($file) => $access->canViewFile($user, $file))
            ->take(4)
            ->values()
            ->map(fn ($file) => [
                'id' => $file->id,
                'folder_id' => $file->folder_id,
                'folder_name' => $file->folder?->name ?? 'My Drive',
                'original_name' => $file->original_name,
                'extension' => strtoupper(pathinfo($file->original_name, PATHINFO_EXTENSION) ?: 'FILE'),
                'preview_kind' => $file->previewKind(),
                'size_human' => $file->humanSize(),
                'created_at_human' => $file->created_at?->diffForHumans() ?? '',
                'download_url' => route('drive.files.download', $file),
            ]);

        return Inertia::render('Dashboard', [
            'recentThreads' => $recentThreads,
            'recentFiles' => $recentFiles,
            'stats' => [
                'usersCount' => $isAdmin ? User::count() : null,
                'ipMode' => $isSuperAdmin ? Setting::getValue('ip_mode', 'blocklist') : null,
                'allowedIpsCount' => $isSuperAdmin ? IpRule::where('status', 'allowed')->count() : null,
                'blockedIpsCount' => $isSuperAdmin ? IpRule::where('status', 'blocked')->count() : null,
                'deniedLogsCount' => $isSuperAdmin ? IpAccessLog::count() : null,
            ],
        ]);
    })->name('dashboard');

    Route::prefix('drive')->name('drive.')->group(function () {
        Route::get('/', [DriveController::class, 'index'])->name('index');

        Route::post('/folders', [DriveController::class, 'storeFolder'])->name('folders.store');
        Route::patch('/folders/{folder}', [DriveController::class, 'updateFolder'])->name('folders.update');
        Route::delete('/folders/{folder}', [DriveController::class, 'destroyFolder'])->name('folders.destroy');

        Route::put('/folders/{folder}/permissions', [DriveController::class, 'savePermission'])->name('folders.permissions.save');
        Route::delete('/folders/{folder}/permissions/{permission}', [DriveController::class, 'destroyPermission'])->name('folders.permissions.destroy');

        Route::post('/files', [DriveController::class, 'storeFiles'])->name('files.store');
        Route::get('/files/{driveFile}/download', [DriveController::class, 'download'])->name('files.download');
        Route::get('/files/{driveFile}/preview', [DriveController::class, 'preview'])->name('files.preview');
        Route::get('/files/{driveFile}/thumbnail', [DriveController::class, 'thumbnail'])->name('files.thumbnail');
        Route::patch('/files/{driveFile}', [DriveController::class, 'updateFile'])->name('files.update');
        Route::delete('/files/{driveFile}', [DriveController::class, 'destroyFile'])->name('files.destroy');

        Route::prefix('mounts')
            ->name('mounts.')
            ->group(function () {
                Route::get('/{mountedDirectory}', [MountedDirectoryController::class, 'show'])->name('show');
                Route::get('/{mountedDirectory}/stream', [MountedDirectoryController::class, 'stream'])->name('stream');
                Route::get('/{mountedDirectory}/download', [MountedDirectoryController::class, 'download'])->name('download');
                Route::get('/{mountedDirectory}/thumbnail', [MountedDirectoryController::class, 'thumbnail'])->name('thumbnail');
                Route::post('/{mountedDirectory}/folders', [MountedDirectoryController::class, 'storeFolder'])->name('folders.store');
                Route::post('/{mountedDirectory}/files', [MountedDirectoryController::class, 'storeFiles'])->name('files.store');
                Route::patch('/{mountedDirectory}/rename', [MountedDirectoryController::class, 'rename'])->name('rename');
                Route::delete('/{mountedDirectory}/item', [MountedDirectoryController::class, 'destroyItem'])->name('item.destroy');
            });
    });

    Route::prefix('forum')->name('forum.')->group(function () {
        Route::get('/', [ForumController::class, 'index'])->name('index');

        Route::post('/categories', [ForumController::class, 'storeCategory'])->name('categories.store');
        Route::patch('/categories/{category}', [ForumController::class, 'updateCategory'])->name('categories.update');
        Route::delete('/categories/{category}', [ForumController::class, 'destroyCategory'])->name('categories.destroy');

        Route::post('/threads', [ForumController::class, 'storeThread'])->name('threads.store');
        Route::get('/threads/{thread}', [ForumController::class, 'show'])->name('threads.show');
        Route::patch('/threads/{thread}', [ForumController::class, 'updateThread'])->name('threads.update');
        Route::delete('/threads/{thread}', [ForumController::class, 'destroyThread'])->name('threads.destroy');
        Route::post('/threads/{thread}/pin', [ForumController::class, 'togglePin'])->name('threads.pin');
        Route::post('/threads/{thread}/lock', [ForumController::class, 'toggleLock'])->name('threads.lock');

        Route::post('/threads/{thread}/posts', [ForumController::class, 'storePost'])->name('posts.store');
        Route::patch('/posts/{post}', [ForumController::class, 'updatePost'])->name('posts.update');
        Route::delete('/posts/{post}', [ForumController::class, 'destroyPost'])->name('posts.destroy');

        Route::get('/attachments/{attachment}/download', [ForumController::class, 'downloadAttachment'])->name('attachments.download');
        Route::get('/attachments/{attachment}/preview', [ForumController::class, 'previewAttachment'])->name('attachments.preview');
        Route::delete('/attachments/{attachment}', [ForumController::class, 'destroyAttachment'])->name('attachments.destroy');
    });

    Route::prefix('chat')->name('chat.')->group(function () {
        Route::get('/', [ChatController::class, 'index'])->name('index');
        Route::get('/messages', [ChatController::class, 'messages'])->name('messages.index');
        Route::post('/messages', [ChatController::class, 'store'])
            ->middleware('throttle:30,1')
            ->name('messages.store');
        Route::patch('/messages/{chatMessage}', [ChatController::class, 'update'])->name('messages.update');
        Route::delete('/messages/{chatMessage}', [ChatController::class, 'destroy'])->name('messages.destroy');

        Route::post('/conversations/direct', [ChatController::class, 'startDirect'])->name('conversations.direct');
        Route::post('/conversations/group', [ChatController::class, 'createGroup'])->name('conversations.group');
        Route::get('/conversations/{conversation}', [ChatController::class, 'showConversation'])->name('conversations.show');
        Route::patch('/conversations/{conversation}', [ChatController::class, 'updateGroup'])->name('conversations.update');
        Route::post('/conversations/{conversation}/members', [ChatController::class, 'addMembers'])->name('conversations.members');
        Route::post('/conversations/{conversation}/leave', [ChatController::class, 'leaveGroup'])->name('conversations.leave');
        Route::get('/conversations/{conversation}/messages', [ChatController::class, 'conversationMessages'])->name('conversations.messages');
        Route::post('/conversations/{conversation}/read', [ChatController::class, 'markRead'])->name('conversations.read');
        Route::get('/attachments/{attachment}/download', [ChatController::class, 'downloadAttachment'])->name('attachments.download');
        Route::get('/attachments/{attachment}/preview', [ChatController::class, 'previewAttachment'])->name('attachments.preview');
        Route::get('/attachments/{attachment}/thumbnail', [ChatController::class, 'thumbnailAttachment'])->name('attachments.thumbnail');
        Route::get('/attachments/{attachment}/preview-meta', [ChatController::class, 'previewMetaAttachment'])->name('attachments.preview-meta');
        Route::get('/attachments/{attachment}/page/{page}', [ChatController::class, 'previewPageAttachment'])
            ->whereNumber('page')
            ->name('attachments.page');
    });

    Route::middleware('role:super-admin|admin')
        ->prefix('admin/users')
        ->name('admin.users.')
        ->group(function () {
            Route::get('/', [UserController::class, 'index'])->name('index');
            Route::post('/', [UserController::class, 'store'])->name('store');
            Route::patch('/{user}', [UserController::class, 'update'])->name('update');
            Route::post('/{user}/revoke-sessions', [UserController::class, 'revokeSessions'])->name('revoke-sessions');
            Route::delete('/{user}', [UserController::class, 'destroy'])->name('destroy');
        });

    Route::middleware('role:super-admin')
        ->prefix('admin/ip-control')
        ->name('admin.ip-control.')
        ->group(function () {
            Route::get('/', [IpControlController::class, 'index'])->name('index');
            Route::post('/', [IpControlController::class, 'store'])->name('store');
            Route::put('/mode', [IpControlController::class, 'updateMode'])->name('mode');
            Route::post('/allow-current', [IpControlController::class, 'allowCurrent'])->name('allow-current');
            Route::delete('/logs', [IpControlController::class, 'clearLogs'])->name('logs.clear');
            Route::patch('/{ipRule}', [IpControlController::class, 'update'])->name('update');
            Route::delete('/{ipRule}', [IpControlController::class, 'destroy'])->name('destroy');
        });
});
