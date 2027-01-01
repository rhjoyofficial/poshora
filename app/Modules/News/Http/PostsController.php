<?php

namespace App\Modules\News\Http;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Claims;
use App\Modules\Catalogue\PhotoStore;
use App\Modules\News\Post;
use App\Modules\Shopfront\Library;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use App\Support\Stamp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The shop writes its news. */
final class PostsController extends Controller
{
    private const PER_PAGE = 20;

    public function index(Shop $shop): Response
    {
        $page = Post::query()->orderByDesc('for_day')->orderByDesc('id')->simplePaginate(self::PER_PAGE);
        $today = Post::today();

        return Inertia::render('news/index', [
            'rows' => array_map(fn (Post $one) => [
                'id' => $one->id, 'title' => $one->title, 'begins' => $one->begins(), 'day' => $one->for_day,
                'photo' => $one->photo === null ? null : PhotoStore::url($one->photo, 320),
                'state' => ! $one->live ? 'draft' : ($one->for_day > $today ? 'later' : 'live'),
            ], $page->items()),
            'before' => $page->previousPageUrl(), 'after' => $page->nextPageUrl(),
        ]);
    }

    public function create(Shop $shop): Response
    {
        return $this->form(null);
    }

    public function edit(Shop $shop, int $post): Response
    {
        return $this->form(Post::query()->findOrFail($post));
    }

    public function store(Request $request, Shop $shop, Library $library, AuditLog $audit): RedirectResponse
    {
        return $this->keep($request, $shop, null, $library, $audit);
    }

    public function update(Request $request, Shop $shop, int $post, Library $library, AuditLog $audit): RedirectResponse
    {
        return $this->keep($request, $shop, Post::query()->findOrFail($post), $library, $audit);
    }

    public function drop(Shop $shop, int $post, AuditLog $audit): RedirectResponse
    {
        $one = Post::query()->findOrFail($post);
        $audit->write('post.deleted', $one, ['title' => $one->title, 'live' => $one->live]);
        $one->delete();

        return to_route('posts', $shop)->with('note', __('seller.post_gone'));
    }

    private function form(?Post $post): Response
    {
        return Inertia::render('news/edit', [
            'post' => $post === null ? null : [
                'id' => $post->id, 'title' => $post->title, 'text' => $post->text, 'day' => $post->for_day, 'live' => $post->live,
                'photo' => $post->photo === null ? null : PhotoStore::url($post->photo, 480), 'seen' => Stamp::of($post, Post::FIELDS),
            ],
            'today' => Post::today(), 'claims' => $post === null ? [] : Claims::flat(Claims::in($post->title, $post->text)),
        ]);
    }

    private function keep(Request $request, Shop $shop, ?Post $old, Library $library, AuditLog $audit): RedirectResponse
    {
        $typed = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:'.Post::LONG['title']],
            'text' => ['required', 'string', 'max:'.Post::LONG['text']],
            'day' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
            'live' => ['required', 'boolean'],
            'file' => ['nullable', 'file', 'max:8192'],
            'picture' => ['nullable', 'integer', 'min:1', 'max:999999999999999999'],
            'no_photo' => ['nullable', 'boolean'],
        ], attributes: ['title' => __('ui.news.headline'), 'text' => __('ui.news.text'), 'day' => __('ui.news.day'), 'file' => __('ui.photo')]);
        if ($old === null && Post::query()->count() >= Post::MOST) {
            throw ValidationException::withMessages(['title' => __('seller.posts_full', ['most' => Post::MOST])]);
        }

        $file = $typed['file'] ?? null;
        $added = $file instanceof UploadedFile ? ($library->add($file) ?? throw ValidationException::withMessages(['file' => __('products.photo_wrong')])) : null;
        try {
            $post = DB::transaction(function () use ($request, $typed, $old, $added, $library, $audit): Post {
                $post = $old === null ? new Post : Post::query()->lockForUpdate()->findOrFail($old->id);
                $old === null || Stamp::check($post, Post::FIELDS, $request->input('seen'));
                $before = $old === null ? null : ['title' => $post->title, 'live' => $post->live];
                $photo = $added ?? (($typed['picture'] ?? null) === null ? null : ($library->choose((int) $typed['picture']) ?? throw ValidationException::withMessages(['file' => __('seller.picture_missing')])));
                $post->fill(['title' => $typed['title'], 'text' => $typed['text'], 'for_day' => $typed['day'], 'live' => (bool) $typed['live']]);
                if ($photo !== null) {
                    $post->fill(['photo' => $photo['path'], 'photo_width' => $photo['width'], 'photo_height' => $photo['height']]);
                } elseif ($typed['no_photo'] ?? false) {
                    $post->fill(['photo' => null, 'photo_width' => null, 'photo_height' => null]);
                }
                if ($post->isDirty()) {
                    $post->save();
                    $audit->write($before === null ? 'post.written' : 'post.changed', $post, $before, ['title' => $post->title, 'live' => $post->live]);
                }

                return $post;
            });
        } catch (\Throwable $problem) {
            $added === null || $library->drop($added['path']);

            throw $problem;
        }

        return to_route('posts.edit', [$shop, $post])->with('note', __('products.saved', ['name' => $post->title]));
    }
}
