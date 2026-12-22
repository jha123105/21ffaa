<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\ForumAttachment;
use App\Models\ForumCategory;
use App\Models\ForumPost;
use App\Models\ForumThread;
use App\Models\User;
use App\Services\HubStorageService;
use App\Support\UploadLimits;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

class ForumController extends Controller
{
    private const ALLOWED_COLORS = ['emerald', 'sky', 'amber', 'rose', 'indigo', 'slate'];

    private const MAX_ATTACHMENTS = 10;

    public function index(Request $request): Response
    {
        $user = $request->user();
        $canModerate = $this->canModerate($user);
        $canPost = $this->canPost($user);
        $search = trim((string) $request->query('search', ''));
        $categorySlug = trim((string) $request->query('category', ''));

        $categories = ForumCategory::query()
            ->withCount('threads')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $activeCategory = $categorySlug !== ''
            ? $categories->firstWhere('slug', $categorySlug)
            : null;

        $postableCategories = $categories
            ->filter(fn (ForumCategory $cat) => $canModerate || ($canPost && ! $cat->admin_only_threads))
            ->values();

        $canCreateThread = $activeCategory !== null
            ? ($canModerate || ($canPost && ! $activeCategory->admin_only_threads))
            : $postableCategories->isNotEmpty();

        $threads = ForumThread::query()
            ->with([
                'category:id,name,slug,color,admin_only_threads',
                'author:id,name,avatar_path,avatar_updated_at',
                'author.roles:id,name',
            ])
            ->withCount(['posts', 'allAttachments as attachments_count'])
            ->when($activeCategory !== null, fn ($query) => $query->where('category_id', $activeCategory->id))
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($sub) use ($search) {
                    $sub->where('title', 'like', "%{$search}%")
                        ->orWhere('body', 'like', "%{$search}%")
                        ->orWhereHas('posts', fn ($postQuery) => $postQuery->where('body', 'like', "%{$search}%"));
                });
            })
            ->orderByDesc('is_pinned')
            ->orderByDesc('last_activity_at')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString()
            ->through(function (ForumThread $thread) {
                $authorRole = $thread->author?->roles->first()?->name;

                return [
                    'id' => $thread->id,
                    'title' => $thread->title,
                    'excerpt' => Str::limit(preg_replace('/\s+/', ' ', $thread->body) ?? '', 170),
                    'is_pinned' => $thread->is_pinned,
                    'is_locked' => $thread->is_locked,
                    'is_edited' => $thread->edited_at !== null,
                    'posts_count' => $thread->posts_count,
                    'attachments_count' => $thread->attachments_count,
                    'category' => $thread->category ? [
                        'id' => $thread->category->id,
                        'name' => $thread->category->name,
                        'slug' => $thread->category->slug,
                        'color' => $thread->category->color,
                    ] : null,
                    'author_name' => $thread->author?->name ?? 'Deleted User',
                    'author_avatar_url' => $thread->author?->avatarUrl(),
                    'author_role' => $authorRole,
                    'author_role_label' => $authorRole ? (UserRole::tryFrom($authorRole)?->label() ?? 'Member') : null,
                    'created_at_human' => $thread->created_at?->diffForHumans(),
                    'created_at_full' => $thread->created_at?->format('M j, Y g:i A'),
                    'last_activity_human' => $thread->last_activity_at?->diffForHumans(),
                    'last_activity_full' => $thread->last_activity_at?->format('M j, Y g:i A'),
                ];
            });

        return Inertia::render('Forum/Index', [
            'canModerate' => $canModerate,
            'canManageCategories' => $canModerate,
            'canCreateThread' => $canCreateThread,
            'search' => $search,
            'activeCategory' => $activeCategory ? $this->formatCategory($activeCategory) : null,
            'categories' => $categories->map(fn (ForumCategory $cat) => $this->formatCategory($cat))->values(),
            'postableCategories' => $postableCategories->map(fn (ForumCategory $cat) => $this->formatCategory($cat))->values(),
            'threads' => $threads,
            'colorOptions' => self::ALLOWED_COLORS,
            ...$this->uploadProps(),
        ]);
    }

    public function show(Request $request, ForumThread $thread): Response
    {
        $user = $request->user();
        $canModerate = $this->canModerate($user);
        $canPost = $this->canPost($user);

        $thread->load([
            'category:id,name,slug,color,admin_only_threads',
            'author:id,name,avatar_path,avatar_updated_at',
            'author.roles:id,name',
            'attachments' => fn ($query) => $query->orderBy('id'),
        ]);

        $posts = $thread->posts()
            ->with([
                'author:id,name,avatar_path,avatar_updated_at',
                'author.roles:id,name',
                'attachments' => fn ($query) => $query->orderBy('id'),
            ])
            ->orderBy('created_at')
            ->orderBy('id')
            ->paginate(20)
            ->withQueryString()
            ->through(function (ForumPost $post) use ($user, $canModerate, $thread) {
                $authorRole = $post->author?->roles->first()?->name;
                $isOwner = $post->user_id !== null && $post->user_id === $user->id;

                return [
                    'id' => $post->id,
                    'body' => $post->body,
                    'author_name' => $post->author?->name ?? 'Deleted User',
                    'author_avatar_url' => $post->author?->avatarUrl(),
                    'author_role' => $authorRole,
                    'author_role_label' => $authorRole ? (UserRole::tryFrom($authorRole)?->label() ?? 'Member') : null,
                    'is_edited' => $post->edited_at !== null,
                    'can_edit' => $canModerate || ($isOwner && ! $thread->is_locked),
                    'can_delete' => $canModerate || $isOwner,
                    'created_at_human' => $post->created_at?->diffForHumans(),
                    'created_at_full' => $post->created_at?->format('M j, Y g:i A'),
                    'edited_at_full' => $post->edited_at?->format('M j, Y g:i A'),
                    'attachments' => $post->attachments
                        ->map(fn (ForumAttachment $attachment) => $this->formatAttachment($attachment))
                        ->values(),
                ];
            });

        $isThreadOwner = $thread->user_id !== null && $thread->user_id === $user->id;
        $threadAuthorRole = $thread->author?->roles->first()?->name;

        return Inertia::render('Forum/Show', [
            'canModerate' => $canModerate,
            'canReply' => $canModerate || ($canPost && ! $thread->is_locked),
            'canEditThread' => $canModerate || ($isThreadOwner && ! $thread->is_locked),
            'canDeleteThread' => $canModerate || $isThreadOwner,
            'categories' => $canModerate
                ? ForumCategory::query()->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'slug'])
                : [],
            'thread' => [
                'id' => $thread->id,
                'category_id' => $thread->category_id,
                'title' => $thread->title,
                'body' => $thread->body,
                'is_pinned' => $thread->is_pinned,
                'is_locked' => $thread->is_locked,
                'is_edited' => $thread->edited_at !== null,
                'category' => $thread->category ? [
                    'id' => $thread->category->id,
                    'name' => $thread->category->name,
                    'slug' => $thread->category->slug,
                    'color' => $thread->category->color,
                ] : null,
                'author_name' => $thread->author?->name ?? 'Deleted User',
                'author_avatar_url' => $thread->author?->avatarUrl(),
                'author_role' => $threadAuthorRole,
                'author_role_label' => $threadAuthorRole ? (UserRole::tryFrom($threadAuthorRole)?->label() ?? 'Member') : null,
                'created_at_human' => $thread->created_at?->diffForHumans(),
                'created_at_full' => $thread->created_at?->format('M j, Y g:i A'),
                'edited_at_full' => $thread->edited_at?->format('M j, Y g:i A'),
                'posts_count' => $thread->posts()->count(),
                'attachments' => $thread->attachments
                    ->map(fn (ForumAttachment $attachment) => $this->formatAttachment($attachment))
                    ->values(),
            ],
            'posts' => $posts,
            ...$this->uploadProps(),
        ]);
    }

    public function storeCategory(Request $request): RedirectResponse
    {
        abort_unless($this->canModerate($request->user()), 403, 'Only Admins can manage forum categories.');

        $request->merge([
            'name' => trim((string) $request->input('name', '')),
            'description' => trim((string) $request->input('description', '')) ?: null,
        ]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:255'],
            'color' => ['required', Rule::in(self::ALLOWED_COLORS)],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
            'admin_only_threads' => ['boolean'],
        ]);

        ForumCategory::create([
            'name' => $validated['name'],
            'slug' => $this->makeUniqueSlug($validated['name']),
            'description' => $validated['description'],
            'color' => $validated['color'],
            'sort_order' => (int) ($validated['sort_order'] ?? 0),
            'admin_only_threads' => (bool) ($validated['admin_only_threads'] ?? false),
        ]);

        return back()->with('success', "Created category \"{$validated['name']}\".");
    }

    public function updateCategory(Request $request, ForumCategory $category): RedirectResponse
    {
        abort_unless($this->canModerate($request->user()), 403, 'Only Admins can manage forum categories.');

        $request->merge([
            'name' => trim((string) $request->input('name', '')),
            'description' => trim((string) $request->input('description', '')) ?: null,
        ]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:255'],
            'color' => ['required', Rule::in(self::ALLOWED_COLORS)],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
            'admin_only_threads' => ['boolean'],
        ]);

        $category->update([
            'name' => $validated['name'],
            'slug' => $this->makeUniqueSlug($validated['name'], $category->id),
            'description' => $validated['description'],
            'color' => $validated['color'],
            'sort_order' => (int) ($validated['sort_order'] ?? 0),
            'admin_only_threads' => (bool) ($validated['admin_only_threads'] ?? false),
        ]);

        return back()->with('success', "Updated category \"{$category->name}\".");
    }

    public function destroyCategory(Request $request, ForumCategory $category): RedirectResponse
    {
        abort_unless($this->canModerate($request->user()), 403, 'Only Admins can manage forum categories.');

        if ($category->threads()->exists()) {
            return back()->with('error', "Move or delete all threads in \"{$category->name}\" before deleting this category.");
        }

        if (ForumCategory::count() <= 1) {
            return back()->with('error', 'Keep at least one forum category.');
        }

        $name = $category->name;
        $category->delete();

        return redirect()->route('forum.index')->with('success', "Deleted category \"{$name}\".");
    }

    public function storeThread(Request $request, HubStorageService $storage): RedirectResponse
    {
        $user = $request->user();
        $canModerate = $this->canModerate($user);

        abort_unless($canModerate || $this->canPost($user), 403, 'You do not have permission to create forum threads.');

        $request->merge([
            'title' => trim((string) $request->input('title', '')),
            'body' => trim((string) $request->input('body', '')),
        ]);

        $validated = $request->validate(
            [
                'category_id' => ['required', 'integer', 'exists:forum_categories,id'],
                'title' => ['required', 'string', 'max:180'],
                'body' => ['required', 'string', 'max:15000'],
                'is_pinned' => ['boolean'],
                ...$this->attachmentValidationRules(self::MAX_ATTACHMENTS),
            ],
            $this->attachmentValidationMessages(self::MAX_ATTACHMENTS)
        );

        $category = ForumCategory::query()->findOrFail($validated['category_id']);

        if ($category->admin_only_threads && ! $canModerate) {
            abort(403, "Only Admins can start new threads in {$category->name}.");
        }

        $rawFiles = $request->file('attachments', []);
        $uploadedFiles = is_array($rawFiles) ? array_values(array_filter($rawFiles)) : [];
        $storedDiskItems = [];

        try {
            $thread = DB::transaction(function () use ($category, $user, $canModerate, $validated, $uploadedFiles, $storage, &$storedDiskItems) {
                $thread = ForumThread::create([
                    'category_id' => $category->id,
                    'user_id' => $user->id,
                    'title' => $validated['title'],
                    'body' => $validated['body'],
                    'is_pinned' => $canModerate && (bool) ($validated['is_pinned'] ?? false),
                    'is_locked' => false,
                    'last_activity_at' => now(),
                ]);

                $this->persistAttachments($uploadedFiles, $thread, null, $user, $storage, $storedDiskItems);

                return $thread;
            });
        } catch (\Throwable $e) {
            foreach ($storedDiskItems as $item) {
                $storage->deleteStored($item['storage_root'], $item['stored_path']);
            }

            if ($e instanceof \RuntimeException) {
                return back()->withInput()->with('error', $e->getMessage());
            }

            throw $e;
        }

        return redirect()->route('forum.threads.show', $thread)->with('success', 'Thread published.');
    }

    public function updateThread(Request $request, ForumThread $thread, HubStorageService $storage): RedirectResponse
    {
        $user = $request->user();
        $canModerate = $this->canModerate($user);
        $isOwner = $thread->user_id !== null && $thread->user_id === $user->id;

        abort_unless($canModerate || ($isOwner && ! $thread->is_locked), 403, 'You cannot edit this thread.');

        $request->merge([
            'title' => trim((string) $request->input('title', '')),
            'body' => trim((string) $request->input('body', '')),
        ]);

        $remaining = max(0, self::MAX_ATTACHMENTS - $thread->attachments()->count());
        $limitMsg = $remaining === 0
            ? 'This thread already has the maximum of '.self::MAX_ATTACHMENTS.' attachments.'
            : "You can add up to {$remaining} more attachment(s) (max ".self::MAX_ATTACHMENTS.' total).';

        $rules = [
            'title' => ['required', 'string', 'max:180'],
            'body' => ['required', 'string', 'max:15000'],
            ...$this->attachmentValidationRules($remaining),
        ];

        if ($canModerate && $request->has('category_id')) {
            $rules['category_id'] = ['required', 'integer', 'exists:forum_categories,id'];
        }

        $validated = $request->validate(
            $rules,
            $this->attachmentValidationMessages($remaining, $limitMsg)
        );

        $rawFiles = $request->file('attachments', []);
        $uploadedFiles = is_array($rawFiles) ? array_values(array_filter($rawFiles)) : [];
        $storedDiskItems = [];

        try {
            DB::transaction(function () use ($thread, $canModerate, $validated, $uploadedFiles, $user, $storage, &$storedDiskItems) {
                $thread->fill([
                    'title' => $validated['title'],
                    'body' => $validated['body'],
                    'edited_at' => now(),
                ]);

                if ($canModerate && isset($validated['category_id'])) {
                    $thread->category_id = $validated['category_id'];
                }

                $thread->save();

                $this->persistAttachments($uploadedFiles, $thread, null, $user, $storage, $storedDiskItems);
            });
        } catch (\Throwable $e) {
            foreach ($storedDiskItems as $item) {
                $storage->deleteStored($item['storage_root'], $item['stored_path']);
            }

            if ($e instanceof \RuntimeException) {
                return back()->withInput()->with('error', $e->getMessage());
            }

            throw $e;
        }

        return back()->with('success', 'Thread updated.');
    }

    public function togglePin(Request $request, ForumThread $thread): RedirectResponse
    {
        abort_unless($this->canModerate($request->user()), 403, 'Only moderators can pin threads.');

        $thread->timestamps = false;
        $thread->is_pinned = ! $thread->is_pinned;
        $thread->save();

        return back()->with('success', $thread->is_pinned ? 'Thread pinned to top.' : 'Thread unpinned.');
    }

    public function toggleLock(Request $request, ForumThread $thread): RedirectResponse
    {
        abort_unless($this->canModerate($request->user()), 403, 'Only moderators can lock threads.');

        $thread->timestamps = false;
        $thread->is_locked = ! $thread->is_locked;
        $thread->save();

        return back()->with('success', $thread->is_locked ? 'Thread locked.' : 'Thread unlocked.');
    }

    public function destroyThread(Request $request, ForumThread $thread, HubStorageService $storage): RedirectResponse
    {
        $user = $request->user();
        $isOwner = $thread->user_id !== null && $thread->user_id === $user->id;

        abort_unless($this->canModerate($user) || $isOwner, 403, 'You cannot delete this thread.');

        $filesToDelete = $thread->allAttachments()->get(['storage_root', 'stored_path']);
        $categorySlug = $thread->category?->slug;

        $thread->delete();

        foreach ($filesToDelete as $file) {
            $storage->deleteStored($file->storage_root, (string) $file->stored_path);
        }

        return redirect()
            ->route('forum.index', $categorySlug ? ['category' => $categorySlug] : [])
            ->with('success', 'Thread deleted.');
    }

    public function storePost(Request $request, ForumThread $thread, HubStorageService $storage): RedirectResponse
    {
        $user = $request->user();
        $canModerate = $this->canModerate($user);

        abort_unless($canModerate || ($this->canPost($user) && ! $thread->is_locked), 403, 'This thread is locked or you cannot reply.');

        $request->merge([
            'body' => trim((string) $request->input('body', '')),
        ]);

        $validated = $request->validate(
            [
                'body' => ['required', 'string', 'max:10000'],
                ...$this->attachmentValidationRules(self::MAX_ATTACHMENTS),
            ],
            $this->attachmentValidationMessages(self::MAX_ATTACHMENTS)
        );

        $rawFiles = $request->file('attachments', []);
        $uploadedFiles = is_array($rawFiles) ? array_values(array_filter($rawFiles)) : [];
        $storedDiskItems = [];

        try {
            DB::transaction(function () use ($thread, $user, $validated, $uploadedFiles, $storage, &$storedDiskItems) {
                $post = $thread->posts()->create([
                    'user_id' => $user->id,
                    'body' => $validated['body'],
                ]);

                $this->persistAttachments($uploadedFiles, $thread, $post, $user, $storage, $storedDiskItems);

                $thread->timestamps = false;
                $thread->last_activity_at = $post->created_at ?? now();
                $thread->save();
            });
        } catch (\Throwable $e) {
            foreach ($storedDiskItems as $item) {
                $storage->deleteStored($item['storage_root'], $item['stored_path']);
            }

            if ($e instanceof \RuntimeException) {
                return back()->withInput()->with('error', $e->getMessage());
            }

            throw $e;
        }

        $lastPage = max(1, (int) ceil($thread->posts()->count() / 20));

        return redirect()
            ->route('forum.threads.show', ['thread' => $thread->id, 'page' => $lastPage])
            ->with('success', 'Reply posted.');
    }

    public function updatePost(Request $request, ForumPost $post, HubStorageService $storage): RedirectResponse
    {
        $user = $request->user();
        $canModerate = $this->canModerate($user);
        $isOwner = $post->user_id !== null && $post->user_id === $user->id;
        $thread = $post->thread;

        abort_unless($canModerate || ($isOwner && ! $thread->is_locked), 403, 'You cannot edit this reply.');

        $request->merge([
            'body' => trim((string) $request->input('body', '')),
        ]);

        $remaining = max(0, self::MAX_ATTACHMENTS - $post->attachments()->count());
        $limitMsg = $remaining === 0
            ? 'This reply already has the maximum of '.self::MAX_ATTACHMENTS.' attachments.'
            : "You can add up to {$remaining} more attachment(s) (max ".self::MAX_ATTACHMENTS.' total).';

        $validated = $request->validate(
            [
                'body' => ['required', 'string', 'max:10000'],
                ...$this->attachmentValidationRules($remaining),
            ],
            $this->attachmentValidationMessages($remaining, $limitMsg)
        );

        $rawFiles = $request->file('attachments', []);
        $uploadedFiles = is_array($rawFiles) ? array_values(array_filter($rawFiles)) : [];
        $storedDiskItems = [];

        try {
            DB::transaction(function () use ($post, $thread, $user, $validated, $uploadedFiles, $storage, &$storedDiskItems) {
                $post->update([
                    'body' => $validated['body'],
                    'edited_at' => now(),
                ]);

                $this->persistAttachments($uploadedFiles, $thread, $post, $user, $storage, $storedDiskItems);
            });
        } catch (\Throwable $e) {
            foreach ($storedDiskItems as $item) {
                $storage->deleteStored($item['storage_root'], $item['stored_path']);
            }

            if ($e instanceof \RuntimeException) {
                return back()->withInput()->with('error', $e->getMessage());
            }

            throw $e;
        }

        return back()->with('success', 'Reply updated.');
    }

    public function destroyPost(Request $request, ForumPost $post, HubStorageService $storage): RedirectResponse
    {
        $user = $request->user();
        $isOwner = $post->user_id !== null && $post->user_id === $user->id;

        abort_unless($this->canModerate($user) || $isOwner, 403, 'You cannot delete this reply.');

        $filesToDelete = $post->attachments()->get(['storage_root', 'stored_path']);
        $thread = $post->thread;

        $post->delete();

        foreach ($filesToDelete as $file) {
            $storage->deleteStored($file->storage_root, (string) $file->stored_path);
        }

        $latestPostAt = $thread->posts()->max('created_at');
        $thread->timestamps = false;
        $thread->last_activity_at = $latestPostAt ?? $thread->created_at ?? now();
        $thread->save();

        return back()->with('success', 'Reply deleted.');
    }

    public function downloadAttachment(ForumAttachment $attachment, HubStorageService $storage): BinaryFileResponse
    {
        /** @var FilesystemAdapter $disk */
        $disk = $storage->diskForRecord($attachment);
        abort_unless($disk->exists($attachment->stored_path), 404, 'Attachment file not found on disk.');

        [$cleanName, $asciiFallback] = $this->sanitizeFilename($attachment->original_name);
        $disposition = HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            $cleanName,
            $asciiFallback
        );

        return response()->file($disk->path($attachment->stored_path), [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => $disposition,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function previewAttachment(ForumAttachment $attachment, HubStorageService $storage): BinaryFileResponse
    {
        abort_if($attachment->previewKind() === null, 404, 'Preview not available for this file type.');

        /** @var FilesystemAdapter $disk */
        $disk = $storage->diskForRecord($attachment);
        abort_unless($disk->exists($attachment->stored_path), 404, 'Attachment file not found on disk.');

        [$cleanName, $asciiFallback] = $this->sanitizeFilename($attachment->original_name);
        $disposition = HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_INLINE,
            $cleanName,
            $asciiFallback
        );

        return response()->file($disk->path($attachment->stored_path), [
            'Content-Type' => $this->safeInlineMime($attachment),
            'Content-Disposition' => $disposition,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    public function destroyAttachment(Request $request, ForumAttachment $attachment, HubStorageService $storage): RedirectResponse
    {
        $attachment->loadMissing(['thread', 'post']);

        $user = $request->user();
        $canModerate = $this->canModerate($user);
        $thread = $attachment->thread;
        $post = $attachment->post;

        $isOwner = $post !== null
            ? ($post->user_id !== null && $post->user_id === $user->id)
            : ($thread->user_id !== null && $thread->user_id === $user->id);

        abort_unless($canModerate || ($isOwner && ! $thread->is_locked), 403, 'You cannot remove this attachment.');

        $storageRoot = $attachment->storage_root;
        $storedPath = (string) $attachment->stored_path;

        $attachment->delete();
        $storage->deleteStored($storageRoot, $storedPath);

        return back()->with('success', 'Attachment removed.');
    }

    private function uploadProps(): array
    {
        $maxUploadBytes = UploadLimits::chatEffectiveMaxBytes();
        $postMaxBytes = UploadLimits::phpPostMaxBytes();

        return [
            'maxAttachments' => self::MAX_ATTACHMENTS,
            'maxUploadBytes' => $maxUploadBytes,
            'maxUploadLabel' => UploadLimits::chatEffectiveLabel(),
            'maxRequestBytes' => $postMaxBytes > 0 ? $postMaxBytes : null,
            'maxRequestLabel' => $postMaxBytes > 0 ? UploadLimits::formatBytes($postMaxBytes) : null,
        ];
    }

    private function attachmentValidationRules(int $maxCount): array
    {
        $maxKb = UploadLimits::chatEffectiveMaxKb();

        return [
            'attachments' => ['nullable', 'array', "max:{$maxCount}"],
            'attachments.*' => ['required', 'file', "max:{$maxKb}"],
        ];
    }

    private function attachmentValidationMessages(int $maxCount, ?string $customMaxMessage = null): array
    {
        $maxLabel = UploadLimits::chatEffectiveLabel();

        return [
            'attachments.max' => $customMaxMessage ?? "You can attach up to {$maxCount} files at a time.",
            'attachments.*.max' => "Each attachment must be {$maxLabel} or smaller.",
            'attachments.*.uploaded' => "One of the attachments failed to upload (server limit is {$maxLabel}).",
        ];
    }

    /**
     * @param  array<int, UploadedFile>  $uploadedFiles
     * @param  array<int, array{stored_path: string, storage_root: string|null}>  $storedDiskItems
     */
    private function persistAttachments(
        array $uploadedFiles,
        ForumThread $thread,
        ?ForumPost $post,
        User $user,
        HubStorageService $storage,
        array &$storedDiskItems
    ): void {
        foreach ($uploadedFiles as $uploaded) {
            if (! $uploaded instanceof UploadedFile) {
                continue;
            }

            $originalName = Str::limit(basename($uploaded->getClientOriginalName()), 240, '');
            $extension = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', (string) $uploaded->getClientOriginalExtension()));
            $storedFilename = (string) Str::uuid().($extension !== '' ? ".{$extension}" : '');

            $stored = $storage->store('forum', $uploaded, $storedFilename);
            if ($stored === false) {
                throw new \RuntimeException("Failed to store \"{$originalName}\" on disk.");
            }

            $storedDiskItems[] = $stored;

            ForumAttachment::create([
                'thread_id' => $thread->id,
                'post_id' => $post?->id,
                'user_id' => $user->id,
                'original_name' => $originalName !== '' ? $originalName : $storedFilename,
                'stored_path' => $stored['stored_path'],
                'storage_root' => $stored['storage_root'],
                'disk' => 'local',
                'mime_type' => Str::limit((string) ($uploaded->getMimeType() ?: 'application/octet-stream'), 150, ''),
                'size' => (int) ($uploaded->getSize() ?: 0),
            ]);
        }
    }

    private function formatAttachment(ForumAttachment $attachment): array
    {
        $previewKind = $attachment->previewKind();

        return [
            'id' => $attachment->id,
            'original_name' => $attachment->original_name,
            'mime_type' => $attachment->mime_type,
            'size' => (int) $attachment->size,
            'size_label' => $attachment->humanSize(),
            'extension' => $attachment->extension(),
            'preview_kind' => $previewKind,
            'download_url' => route('forum.attachments.download', $attachment, false),
            'preview_url' => $previewKind !== null ? route('forum.attachments.preview', $attachment, false) : null,
        ];
    }

    private function safeInlineMime(ForumAttachment $attachment): string
    {
        $kind = $attachment->previewKind();
        if ($kind === 'text') {
            return 'text/plain; charset=UTF-8';
        }
        if ($kind === 'pdf') {
            return 'application/pdf';
        }

        $extMap = [
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'bmp' => 'image/bmp',
            'avif' => 'image/avif',
            'mp4' => 'video/mp4',
            'm4v' => 'video/mp4',
            'webm' => 'video/webm',
            'mov' => 'video/quicktime',
            'ogv' => 'video/ogg',
            'mp3' => 'audio/mpeg',
            'm4a' => 'audio/mp4',
            'wav' => 'audio/wav',
            'ogg' => 'audio/ogg',
            'oga' => 'audio/ogg',
            'flac' => 'audio/flac',
            'opus' => 'audio/ogg',
            'aac' => 'audio/aac',
        ];

        return $extMap[$attachment->extension()] ?? 'application/octet-stream';
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function sanitizeFilename(string $name): array
    {
        $base = basename(str_replace(['\\', '/'], '/', $name));
        $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $base));
        $clean = str_replace(['/', '\\', '%'], '_', $clean);
        if ($clean === '' || $clean === '.' || $clean === '..') {
            $clean = 'attachment';
        }

        $asciiFallback = (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $clean);
        if ($asciiFallback === '' || $asciiFallback === '.' || $asciiFallback === '..') {
            $asciiFallback = 'attachment';
        }

        return [$clean, $asciiFallback];
    }

    private function canModerate(User $user): bool
    {
        return $user->hasAnyRole([
            UserRole::SuperAdmin->value,
            UserRole::Admin->value,
        ]) || $user->can('forum.moderate');
    }

    private function canPost(User $user): bool
    {
        return $this->canModerate($user) || $user->can('forum.post');
    }

    private function formatCategory(ForumCategory $category): array
    {
        return [
            'id' => $category->id,
            'name' => $category->name,
            'slug' => $category->slug,
            'description' => $category->description,
            'color' => $category->color,
            'sort_order' => $category->sort_order,
            'admin_only_threads' => $category->admin_only_threads,
            'threads_count' => $category->threads_count ?? 0,
        ];
    }

    private function makeUniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name);
        if ($base === '') {
            $base = 'category';
        }

        $slug = $base;
        $suffix = 2;

        while (
            ForumCategory::query()
                ->where('slug', $slug)
                ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->exists()
        ) {
            $slug = "{$base}-{$suffix}";
            $suffix++;
        }

        return $slug;
    }
}
