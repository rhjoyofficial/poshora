<?php

namespace App\Modules\News\Http;

use App\Http\Controllers\Controller;
use App\Modules\News\Post;
use App\Modules\Shopfront\ShopPage;
use Illuminate\Http\Response;

/** What visitors read. */
final class NewsController extends Controller
{
    private const A_PAGE = 13;

    public function index(ShopPage $page): Response
    {
        $found = Post::shown()->simplePaginate(self::A_PAGE);
        abort_if($found->isEmpty() && ($found->currentPage() > 1 || ! $page->preview), 404);

        return $page->show('news', ['found' => $found, 'posts' => $found->items(), 'query' => $found->currentPage() > 1 ? "?page={$found->currentPage()}" : '']);
    }

    public function one(ShopPage $page, string $post): Response
    {
        // Who writes it looks at it before anybody else does, with a pass for this one only.
        $one = ($page->news === (int) $post ? Post::query() : Post::shown())->find((int) $post) ?? abort(404);

        return $page->show('post', ['post' => $one, 'picture' => $one->picture(), 'others' => Post::shown()->whereKeyNot($one->id)->limit(3)->get()]);
    }
}
