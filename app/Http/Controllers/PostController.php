<?php

namespace App\Http\Controllers;

use App\Models\Claim;
use App\Models\Comment;
use App\Models\Notification;
use App\Models\Post;
use App\Models\SavedPost;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class PostController extends Controller
{
    /**
     * Display a paginated listing of posts with search and filter support.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Post::query()
            ->with(['user', 'images'])
            ->withCount(['comments', 'claims']);

        $this->applyFilters($query, $request);

        $limit = max(1, min(100, (int) $request->input('limit', 10)));
        $paginator = $query->paginate($limit);

        /** @var User|null $currentUser */
        $currentUser = auth('sanctum')->user();
        $postIds = collect($paginator->items())->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $savedPostIds = $this->getSavedPostIds($currentUser, $postIds);
        $myClaimsByPostId = $this->getMyClaimsByPostId($currentUser, $postIds);

        $data = collect($paginator->items())
            ->map(fn (Post $post): array => $post->toApiArray($currentUser, $savedPostIds, $myClaimsByPostId))
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'message' => 'Berhasil mengambil daftar laporan',
            'data' => $data,
            'meta' => [
                'page' => $paginator->currentPage(),
                'limit' => $paginator->perPage(),
                'total' => $paginator->total(),
                'total_pages' => $paginator->lastPage(),
            ],
        ]);
    }

    /**
     * Display a paginated listing of posts created by the authenticated user.
     */
    public function myPosts(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $query = Post::query()
            ->where('user_id', $user->id)
            ->with(['user', 'images'])
            ->withCount(['comments', 'claims']);

        $this->applyFilters($query, $request);

        $limit = max(1, min(100, (int) $request->input('limit', 10)));
        $paginator = $query->paginate($limit);

        $postIds = collect($paginator->items())->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $savedPostIds = $this->getSavedPostIds($user, $postIds);

        $data = collect($paginator->items())
            ->map(fn (Post $post): array => $post->toApiArray($user, $savedPostIds, []))
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'message' => 'Berhasil mengambil daftar laporan saya',
            'data' => $data,
            'meta' => [
                'page' => $paginator->currentPage(),
                'limit' => $paginator->perPage(),
                'total' => $paginator->total(),
                'total_pages' => $paginator->lastPage(),
            ],
        ]);
    }

    /**
     * Display soft-deleted posts belonging to the authenticated user (or all for admin).
     */
    public function trashed(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $query = Post::onlyTrashed()
            ->with(['user', 'images'])
            ->withCount(['comments', 'claims'])
            ->latest('deleted_at');

        if ($user->role !== 'admin') {
            $query->where('user_id', $user->id);
        }

        $posts = $query->get()
            ->map(fn (Post $post): array => $post->toApiArray($user, [], []))
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'message' => 'Berhasil mengambil daftar laporan terhapus',
            'data' => $posts,
        ]);
    }

    /**
     * Store a newly created post along with uploaded images.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'string', 'in:kehilangan,ditemukan'],
            'title' => ['required', 'string', 'max:150'],
            'category' => ['required', 'string', 'max:80'],
            'location' => ['required', 'string', 'max:120'],
            'incident_date' => ['required', 'date'],
            'description' => ['required', 'string'],
            'images' => ['nullable', 'array', 'max:3'],
            'images.*' => ['file', 'mimes:jpeg,jpg,png', 'max:2048'],
            'image' => ['nullable', 'file', 'mimes:jpeg,jpg,png', 'max:2048'],
        ]);

        /** @var User $user */
        $user = $request->user();

        $post = Post::create([
            'user_id' => $user->id,
            'type' => $validated['type'],
            'status' => 'open',
            'title' => $validated['title'],
            'category' => $validated['category'],
            'location' => $validated['location'],
            'incident_date' => $validated['incident_date'],
            'description' => $validated['description'],
        ]);

        $this->storeUploadedImages($request, $post);

        Notification::create([
            'user_id' => $user->id,
            'actor_id' => $user->id,
            'post_id' => $post->id,
            'type' => 'post_created',
            'message' => "Laporan Anda \"{$post->title}\" berhasil dipublikasikan.",
            'is_read' => false,
        ]);

        $post->load(['user', 'images'])->loadCount('comments');

        return response()->json([
            'success' => true,
            'message' => 'Laporan berhasil dibuat',
            'data' => $post->toApiArray($user, []),
        ], 201);
    }

    /**
     * Display the specified post detail including images and comments.
     */
    public function show(Post $post): JsonResponse
    {
        $post->load([
            'user',
            'images',
            'comments' => fn ($query) => $query
                ->whereNull('parent_id')
                ->with(['user', 'replies.user'])
                ->orderBy('created_at'),
        ])->loadCount(['comments', 'claims']);

        /** @var User|null $currentUser */
        $currentUser = auth('sanctum')->user();
        $savedPostIds = $this->getSavedPostIds($currentUser, [$post->id]);
        $myClaimsByPostId = $this->getMyClaimsByPostId($currentUser, [$post->id]);

        $data = $post->toApiArray($currentUser, $savedPostIds, $myClaimsByPostId);
        $data['comments'] = $post->comments
            ->map(fn (Comment $comment): array => $comment->toApiArray())
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'message' => 'Berhasil mengambil detail laporan',
            'data' => $data,
        ]);
    }

    /**
     * Update the specified post data or status (open / selesai / resolved).
     */
    public function update(Request $request, Post $post): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($post->user_id !== $user->id && $user->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk mengubah laporan ini',
            ], 403);
        }

        $validated = $request->validate([
            'type' => ['sometimes', 'required', 'string', 'in:kehilangan,ditemukan'],
            'status' => ['sometimes', 'required', 'string', 'in:open,selesai,resolved'],
            'title' => ['sometimes', 'required', 'string', 'max:150'],
            'category' => ['sometimes', 'required', 'string', 'max:80'],
            'location' => ['sometimes', 'required', 'string', 'max:120'],
            'incident_date' => ['sometimes', 'required', 'date'],
            'description' => ['sometimes', 'required', 'string'],
            'images' => ['nullable', 'array', 'max:3'],
            'images.*' => ['file', 'mimes:jpeg,jpg,png', 'max:2048'],
            'image' => ['nullable', 'file', 'mimes:jpeg,jpg,png', 'max:2048'],
            'existing_images' => ['nullable', 'array', 'max:3'],
            'existing_images.*' => ['string'],
            'sync_images' => ['nullable', 'boolean'],
        ]);

        $previousStatus = $post->status;

        $post->fill(collect($validated)->only([
            'type',
            'status',
            'title',
            'category',
            'location',
            'incident_date',
            'description',
        ])->all());
        $post->save();

        $this->syncPostImagesOnUpdate($request, $post);

        $this->notifyPostUpdate($post, $user, $previousStatus);

        $post->load(['user', 'images'])->loadCount('comments');

        return response()->json([
            'success' => true,
            'message' => 'Laporan berhasil diperbarui',
            'data' => $post->toApiArray($user),
        ]);
    }

    /**
     * Soft-delete the specified post (can be restored later).
     */
    public function destroy(Request $request, Post $post): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($post->user_id !== $user->id && $user->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk menghapus laporan ini',
            ], 403);
        }

        $post->delete();

        return response()->json([
            'success' => true,
            'message' => 'Laporan berhasil dipindahkan ke sampah (soft delete)',
            'data' => [
                'id' => $post->id,
                'deleted_at' => $post->deleted_at?->toISOString(),
            ],
        ]);
    }

    /**
     * Restore a soft-deleted post.
     */
    public function restore(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $post = Post::onlyTrashed()->findOrFail($id);

        if ($post->user_id !== $user->id && $user->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk memulihkan laporan ini',
            ], 403);
        }

        $post->restore();
        $post->load(['user', 'images'])->loadCount(['comments', 'claims']);

        return response()->json([
            'success' => true,
            'message' => 'Laporan berhasil dipulihkan',
            'data' => $post->toApiArray($user, [], []),
        ]);
    }

    /**
     * Apply search, filter, and sorting query parameters to the Post query.
     *
     * @param  Builder<Post>  $query
     */
    private function applyFilters(Builder $query, Request $request): void
    {
        if ($request->filled('search')) {
            $search = mb_strtolower($request->string('search')->trim()->toString());
            if ($search !== '') {
                $pattern = "%{$search}%";
                $query->where(function (Builder $subQuery) use ($pattern): void {
                    $subQuery->whereRaw('LOWER(title) LIKE ?', [$pattern])
                        ->orWhereRaw('LOWER(description) LIKE ?', [$pattern])
                        ->orWhereRaw('LOWER(location) LIKE ?', [$pattern])
                        ->orWhereRaw('LOWER(category) LIKE ?', [$pattern]);
                });
            }
        }

        if ($request->filled('type')) {
            $type = strtolower($request->string('type')->trim()->toString());
            if ($type !== '' && $type !== 'semua') {
                $query->where('type', $type);
            }
        }

        if ($request->filled('category')) {
            $category = $request->string('category')->trim()->toString();
            if ($category !== '' && strtolower($category) !== 'semua kategori' && strtolower($category) !== 'semua') {
                $query->where('category', $category);
            }
        }

        if ($request->filled('location')) {
            $location = mb_strtolower($request->string('location')->trim()->toString());
            if ($location !== '' && $location !== 'semua') {
                $query->whereRaw('LOWER(location) LIKE ?', ["%{$location}%"]);
            }
        }

        if ($request->filled('status')) {
            $status = strtolower($request->string('status')->trim()->toString());
            if (in_array($status, ['selesai', 'resolved'], true)) {
                $query->whereIn('status', ['selesai', 'resolved']);
            } elseif ($status !== '' && $status !== 'semua') {
                $query->where('status', $status);
            }
        }

        if ($request->input('sort') === 'oldest') {
            $query->orderBy('created_at', 'asc')->orderBy('id', 'asc');
        } else {
            $query->orderBy('created_at', 'desc')->orderBy('id', 'desc');
        }
    }

    /**
     * Resolve the configured upload disk (`public` locally, or `s3` on cloud/Supabase Storage).
     */
    private function uploadDisk(): string
    {
        $configured = (string) config('filesystems.default', 'public');

        return $configured === 'local' ? 'public' : $configured;
    }

    /**
     * Delete a stored file URL from the active public/s3 disk if it belongs to our storage.
     */
    private function deleteStoredFileUrl(?string $imageUrl): void
    {
        if ($imageUrl === null || $imageUrl === '') {
            return;
        }

        if (str_starts_with($imageUrl, '/storage/')) {
            $relativePath = substr($imageUrl, strlen('/storage/'));
            Storage::disk('public')->delete($relativePath);

            return;
        }

        $disk = $this->uploadDisk();
        $baseUrl = rtrim((string) config("filesystems.disks.{$disk}.url", ''), '/');

        if ($baseUrl !== '' && str_starts_with($imageUrl, $baseUrl.'/')) {
            $relativePath = substr($imageUrl, strlen($baseUrl) + 1);
            Storage::disk($disk)->delete($relativePath);
        }
    }

    /**
     * Store uploaded images (`images[]` or single `image`) for a post.
     */
    private function storeUploadedImages(Request $request, Post $post, int $startOrder = 0): void
    {
        $files = $this->extractUploadedFiles($request);
        $disk = $this->uploadDisk();

        foreach (array_values($files) as $index => $file) {
            $storedPath = $file->store('posts', $disk);
            $post->images()->create([
                'image_url' => Storage::disk($disk)->url($storedPath),
                'sort_order' => $startOrder + $index,
            ]);
        }
    }

    /**
     * Preserve kept `existing_images[]` and append newly uploaded `images[]` on post update.
     */
    private function syncPostImagesOnUpdate(Request $request, Post $post): void
    {
        $hasExistingParam = $request->has('existing_images') || $request->boolean('sync_images');
        $newFiles = $this->extractUploadedFiles($request);

        if (! $hasExistingParam && $newFiles === []) {
            return;
        }

        $post->load('images');
        $nextOrder = 0;

        if ($hasExistingParam) {
            $keptPaths = collect($request->input('existing_images', []))
                ->map(fn ($url): string => $this->normalizeImagePath((string) $url))
                ->filter()
                ->values()
                ->all();

            if (count($keptPaths) + count($newFiles) > 3) {
                throw ValidationException::withMessages([
                    'images' => ['Maksimal 3 foto per laporan.'],
                ]);
            }

            foreach ($post->images as $existingImage) {
                $normalizedExisting = $this->normalizeImagePath($existingImage->image_url);
                if (in_array($normalizedExisting, $keptPaths, true)) {
                    $existingImage->update(['sort_order' => $nextOrder]);
                    $nextOrder++;
                } else {
                    $this->deleteStoredFileUrl($existingImage->image_url);
                    $existingImage->delete();
                }
            }
        } else {
            if ($post->images->count() + count($newFiles) > 3) {
                throw ValidationException::withMessages([
                    'images' => ['Maksimal 3 foto per laporan.'],
                ]);
            }
            $nextOrder = $post->images->count();
        }

        if ($newFiles !== []) {
            $this->storeUploadedImages($request, $post, $nextOrder);
        }
    }

    /**
     * Extract uploaded image files from `images[]` or single `image`.
     *
     * @return array<int, UploadedFile>
     */
    private function extractUploadedFiles(Request $request): array
    {
        $files = [];

        if ($request->hasFile('images')) {
            $uploadedImages = $request->file('images');
            $files = is_array($uploadedImages) ? $uploadedImages : [$uploadedImages];
        } elseif ($request->hasFile('image')) {
            $singleImage = $request->file('image');
            if ($singleImage instanceof UploadedFile) {
                $files = [$singleImage];
            }
        }

        return array_values(array_filter($files, fn ($f): bool => $f instanceof UploadedFile));
    }

    /**
     * Normalize full URL or relative path to comparable path (e.g. `/storage/posts/abc.jpg`).
     */
    private function normalizeImagePath(string $url): string
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return '';
        }

        $parsedPath = parse_url($trimmed, PHP_URL_PATH);

        return is_string($parsedPath) && $parsedPath !== '' ? $parsedPath : $trimmed;
    }

    /**
     * Delete physical image files associated with a post from public/s3 disk.
     */
    private function deletePostImagesFromStorage(Post $post): void
    {
        $post->loadMissing('images');

        foreach ($post->images as $image) {
            $this->deleteStoredFileUrl($image->image_url);
        }
    }

    /**
     * Get IDs of posts saved by the given user among the provided post IDs.
     *
     * @param  array<int, int>  $postIds
     * @return array<int, int>
     */
    private function getSavedPostIds(?User $user, array $postIds): array
    {
        if ($user === null || $postIds === []) {
            return [];
        }

        return SavedPost::query()
            ->where('user_id', $user->id)
            ->whereIn('post_id', $postIds)
            ->pluck('post_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Batch-fetch the current user's claims for a set of posts to avoid N+1 queries.
     *
     * @param  array<int, int>  $postIds
     * @return array<int, array<string, mixed>>
     */
    private function getMyClaimsByPostId(?User $user, array $postIds): array
    {
        if ($user === null || $postIds === []) {
            return [];
        }

        return Claim::query()
            ->where('claimer_id', $user->id)
            ->whereIn('post_id', $postIds)
            ->with('owner:id,whatsapp')
            ->latest('id')
            ->get()
            ->unique('post_id')
            ->mapWithKeys(fn (Claim $claim): array => [
                $claim->post_id => [
                    'id' => $claim->id,
                    'status' => $claim->status,
                    'owner_whatsapp' => $claim->status === 'accepted' ? $claim->owner?->whatsapp : null,
                ],
            ])
            ->all();
    }

    /**
     * Create notifications when a post or its status is updated.
     */
    private function notifyPostUpdate(Post $post, User $actor, string $previousStatus): void
    {
        $statusChanged = $previousStatus !== $post->status;
        $isResolved = in_array($post->status, ['selesai', 'resolved'], true);
        $statusLabel = $isResolved ? 'selesai' : $post->status;

        $ownerMessage = $statusChanged
            ? ($actor->id === $post->user_id
                ? "Status laporan Anda \"{$post->title}\" telah diubah menjadi {$statusLabel}."
                : "{$actor->name} mengubah status laporan Anda \"{$post->title}\" menjadi {$statusLabel}.")
            : ($actor->id === $post->user_id
                ? "Laporan Anda \"{$post->title}\" berhasil diperbarui."
                : "{$actor->name} memperbarui laporan Anda \"{$post->title}\".");

        Notification::create([
            'user_id' => $post->user_id,
            'actor_id' => $actor->id,
            'post_id' => $post->id,
            'type' => $statusChanged ? 'status_update' : 'post_updated',
            'message' => $ownerMessage,
            'is_read' => false,
        ]);

        if ($statusChanged) {
            $commenterIds = Comment::query()
                ->where('post_id', $post->id)
                ->pluck('user_id')
                ->all();

            $bookmarkerIds = SavedPost::query()
                ->where('post_id', $post->id)
                ->pluck('user_id')
                ->all();

            $interestedUserIds = array_unique(array_merge($commenterIds, $bookmarkerIds));

            foreach ($interestedUserIds as $recipientId) {
                $recipientId = (int) $recipientId;
                if ($recipientId === $post->user_id || $recipientId === $actor->id) {
                    continue;
                }

                Notification::create([
                    'user_id' => $recipientId,
                    'actor_id' => $actor->id,
                    'post_id' => $post->id,
                    'type' => 'status_update',
                    'message' => "Laporan \"{$post->title}\" yang Anda ikuti kini berstatus {$statusLabel}.",
                    'is_read' => false,
                ]);
            }
        }
    }
}
