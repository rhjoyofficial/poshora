<?php

namespace App\Modules\Shopfront\Http;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class ShopfrontController extends Controller
{
    public function home(Request $request): Response
    {
        return response()->view('shopfront.soon', ['shop' => $request->attributes->get('shop')])
            ->header('X-Robots-Tag', 'noindex');
    }
}
