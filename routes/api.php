<?php

use App\Http\Controllers\FeedController;
use App\Http\Controllers\PostController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::pattern('user', '[0-9]{1,18}');
Route::pattern('author', '[0-9]{1,18}');
Route::pattern('post', '[0-9]{1,18}');

Route::post('users', [UserController::class, 'store']);
Route::get('users/{user}', [UserController::class, 'show']);
Route::put('users/{user}/following/{author}', [UserController::class, 'follow']);
Route::delete('users/{user}/following/{author}', [UserController::class, 'unfollow']);

Route::get('users/{user}/feed', FeedController::class);

Route::post('posts', [PostController::class, 'store']);
Route::get('posts/{post}', [PostController::class, 'show']);
Route::delete('posts/{post}', [PostController::class, 'destroy']);
