<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\ArticleResource;
use App\Models\Article;
use App\Traits\ApiResponse;
use App\Traits\FileUpload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ArticleController extends Controller
{
    use ApiResponse, FileUpload;

    public function index(Request $request)
    {
        $query = Article::with(['author', 'type'])->withTrashed()->latest();

        if ($request->filled('search')) {
            $term = $request->search;
            $query->where(fn($q) => $q->where('title', 'like', "%{$term}%")
                ->orWhere('short_description', 'like', "%{$term}%")
                ->orWhere('body', 'like', "%{$term}%"));
        }

        if ($request->filled('type_id')) {
            $query->where('type_id', $request->type_id);
        }

        if ($request->filled('is_published')) {
            $query->where('is_published', $request->boolean('is_published'));
        }

        if ($request->filled('author_id')) {
            $query->where('author_id', $request->author_id);
        }

        // Filter: only archived
        if ($request->boolean('archived')) {
            $query->onlyTrashed();
        } elseif (!$request->boolean('with_archived')) {
            $query->withoutTrashed();
        }

        $articles = $query->paginate((int) $request->input('per_page', 15));

        return $this->successResponse(
            ArticleResource::collection($articles)->response()->getData(true),
            'Articles retrieved successfully'
        );
    }

    public function show($id)
    {
        $article = Article::with(['author', 'type'])->withTrashed()->findOrFail($id);
        return $this->successResponse(new ArticleResource($article), 'Article retrieved successfully');
    }

    public function store(Request $request)
    {
        // Auto-generate slug if not provided
        if (empty($request->slug) && $request->filled('title')) {
            $request->merge(['slug' => 'article-' . time() . '-' . Str::random(6)]);
        }

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'slug' => 'required|string|unique:articles,slug|max:255',
            'short_description' => 'nullable|string|max:500',
            'body' => 'required|string', // نص المقالة
            'excerpt' => 'nullable|string|max:1000',
            'author_id' => 'required|exists:authors,id',
            'type_id' => 'nullable|exists:article_types,id',
            'read_time' => 'nullable|integer|min:1',
            'is_published' => 'nullable|boolean',
            'published_at' => 'nullable|date',
            'cover_image' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:5120',
            'cover_image_path' => 'nullable|string',
        ]);

        // Set published_at if publishing now
        if (!empty($validated['is_published']) && empty($validated['published_at'])) {
            $validated['published_at'] = now();
        }

        unset($validated['cover_image']);
        $uploadedPaths = [];

        try {
            if ($request->hasFile('cover_image')) {
                $this->ensureEnoughStorage($request->file('cover_image')->getSize());
                $path = $this->uploadFile($request->file('cover_image'), 'covers');
                $validated['cover_image_path'] = $path;
                $uploadedPaths[] = $path;
            }

            $article = Article::create($validated);
        } catch (\RuntimeException $e) {
            foreach ($uploadedPaths as $p) {
                $this->deleteFile($p);
            }

            return response()->json(['message' => $e->getMessage()], 507);
        } catch (\Throwable $e) {
            foreach ($uploadedPaths as $p) {
                $this->deleteFile($p);
            }

            throw $e;
        }

        $article->load(['author', 'type']);

        return $this->successResponse(new ArticleResource($article), 'Article created successfully', 201);
    }

    public function update(Request $request, $id)
    {
        $article = Article::withTrashed()->findOrFail($id);

        $validated = $request->validate([
            'title' => 'sometimes|string|max:255',
            'slug' => 'sometimes|string|unique:articles,slug,' . $article->id . '|max:255',
            'short_description' => 'nullable|string|max:500',
            'body' => 'sometimes|string', // تعديل نص المقالة
            'excerpt' => 'nullable|string|max:1000',
            'author_id' => 'sometimes|exists:authors,id',
            'type_id' => 'nullable|exists:article_types,id',
            'read_time' => 'nullable|integer|min:1',
            'is_published' => 'nullable|boolean',
            'published_at' => 'nullable|date',
            'cover_image' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:5120',
            'cover_image_path' => 'nullable|string',
        ]);

        // Set published_at if publishing for the first time
        if (!empty($validated['is_published']) && !$article->published_at) {
            $validated['published_at'] = now();
        }

        unset($validated['cover_image']);
        $newPaths = [];
        $oldPaths = [];

        try {
            if ($request->hasFile('cover_image')) {
                $this->ensureEnoughStorage($request->file('cover_image')->getSize());
                $path = $this->uploadFile($request->file('cover_image'), 'covers');
                $validated['cover_image_path'] = $path;
                $newPaths[] = $path;

                if ($article->cover_image_path) {
                    $oldPaths[] = $article->cover_image_path;
                }
            }

            $article->update($validated);
        } catch (\RuntimeException $e) {
            foreach ($newPaths as $p) {
                $this->deleteFile($p);
            }

            return response()->json(['message' => $e->getMessage()], 507);
        } catch (\Throwable $e) {
            foreach ($newPaths as $p) {
                $this->deleteFile($p);
            }

            throw $e;
        }

        foreach ($oldPaths as $p) {
            $this->deleteCoverFile($p);
        }

        $article->load(['author', 'type']);

        return $this->successResponse(new ArticleResource($article), 'Article updated successfully');
    }

    public function destroy($id)
    {
        $article = Article::findOrFail($id);
        $article->delete(); // SoftDelete

        return $this->successResponse(null, 'Article archived successfully');
    }

    public function restore($id)
    {
        $article = Article::onlyTrashed()->findOrFail($id);
        $article->restore();
        $article->load(['author', 'type']);

        return $this->successResponse(new ArticleResource($article), 'Article restored successfully');
    }

    public function forceDelete($id)
    {
        $article = Article::onlyTrashed()->findOrFail($id);

        // Delete cover image from storage
        if ($article->cover_image_path) {
            $this->deleteCoverFile($article->cover_image_path);
        }

        $article->forceDelete();

        return $this->successResponse(null, 'Article permanently deleted');
    }

    /**
     * Delete cover image from public_direct (and legacy public disk if present).
     */
    protected function deleteCoverFile(string $path): void
    {
        if (!$this->deleteFile($path) && Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);
        }
    }

    public function archived()
    {
        $articles = Article::with(['author', 'type'])
            ->onlyTrashed()
            ->latest()
            ->paginate(15);

        return $this->successResponse(
            ArticleResource::collection($articles)->response()->getData(true),
            'Archived articles retrieved successfully'
        );
    }

    public function togglePublish($id)
    {
        $article = Article::withTrashed()->findOrFail($id);
        $article->is_published = !$article->is_published;

        if ($article->is_published && !$article->published_at) {
            $article->published_at = now();
        }

        $article->save();
        $article->load(['author', 'type']);

        $status = $article->is_published ? 'published' : 'unpublished';

        return $this->successResponse(new ArticleResource($article), "Article {$status} successfully");
    }
}
