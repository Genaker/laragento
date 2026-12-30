<?php

namespace Laragento\Blog\Http;

use App\Admin\Panel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laragento\Blog\Admin\PostGrid;
use Laragento\Blog\Editor;
use Laragento\Blog\Images;

/** The blog in the admin panel of the store, for the admins who may edit the pages of Magento */
class AdminBlogController
{
    public function __construct(protected Editor $editor, protected Panel $panel, protected Images $images) {}

    public function createPost(Request $request): RedirectResponse
    {
        $this->allow();
        $fields = $request->validate(['title' => 'required|string|max:255']);

        return redirect()->route('admin.show', ['blog-posts', $this->editor->savePost(null, $fields + ['author' => $this->panel->admin()->firstname.' '.$this->panel->admin()->lastname])]);
    }

    public function savePost(Request $request, int $id): RedirectResponse
    {
        $this->allow();
        abort_unless(DB::table('laragento_blog_post')->where('id', $id)->exists(), 404);
        $fields = $request->validate([
            'title' => 'required|string|max:255', 'url_key' => 'nullable|string|max:200', 'store_id' => 'required|integer|min:0|max:65535', 'short_content' => 'nullable|string|max:5000',
            'content' => 'nullable|string|max:2000000', 'image' => 'nullable|string|max:500', 'image_file' => 'nullable|'.Images::RULE, 'author' => 'nullable|string|max:255', 'is_active' => 'required|boolean',
            'published_at' => 'required|date', 'meta_title' => 'nullable|string|max:255', 'meta_description' => 'nullable|string|max:500',
            'categories' => 'array', 'categories.*' => 'integer', 'tags' => 'nullable|string|max:1000', 'skus' => 'nullable|string|max:5000',
        ]);
        if ($request->hasFile('image_file')) {
            $fields['image'] = $this->images->store($request->file('image_file'));
        }
        unset($fields['image_file']);
        $list = fn (?string $text) => array_values(array_filter(array_map('trim', preg_split('/[,\n]/', (string) $text))));
        $this->editor->savePost($id, ['published_at' => date('Y-m-d H:i:s', strtotime($fields['published_at'])), 'tags' => $list($fields['tags'] ?? ''), 'skus' => $list($fields['skus'] ?? '')] + $fields);

        return back();
    }

    /** A picture from the editor of a post, in the form that SunEditor sends and reads */
    public function upload(Request $request): JsonResponse
    {
        $this->allow();
        $checked = validator($request->allFiles(), ['file-0' => 'required|'.Images::RULE]);
        if ($checked->fails()) {
            return response()->json(['errorMessage' => $checked->errors()->first()], 422);
        }
        $file = $request->file('file-0');

        return response()->json(['result' => [['url' => $this->images->store($file), 'name' => $file->getClientOriginalName(), 'size' => $file->getSize()]]]);
    }

    public function removePost(int $id): RedirectResponse
    {
        $this->allow();
        $this->editor->removePost($id);

        return redirect()->route('admin.grid', 'blog-posts');
    }

    public function createCategory(Request $request): RedirectResponse
    {
        $this->allow();

        return redirect()->route('admin.show', ['blog-categories', $this->editor->saveCategory(null, $request->validate(['name' => 'required|string|max:255']))]);
    }

    public function saveCategory(Request $request, int $id): RedirectResponse
    {
        $this->allow();
        abort_unless(DB::table('laragento_blog_category')->where('id', $id)->exists(), 404);
        $this->editor->saveCategory($id, $request->validate(['name' => 'required|string|max:255', 'url_key' => 'nullable|string|max:200', 'position' => 'required|integer|between:-100000,100000',
            'is_active' => 'required|boolean', 'meta_title' => 'nullable|string|max:255', 'meta_description' => 'nullable|string|max:500']));

        return back();
    }

    public function removeCategory(int $id): RedirectResponse
    {
        $this->allow();
        $this->editor->removeCategory($id);

        return redirect()->route('admin.grid', 'blog-categories');
    }

    protected function allow(): void
    {
        abort_unless($this->panel->isAllowed(app(PostGrid::class)->resource()), 403);
    }
}
