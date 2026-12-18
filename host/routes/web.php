<?php

use Illuminate\Support\Facades\Route;

// IAM routes are registered by the estateos/iam package from its sitemap manifest.
Route::get('/', fn () => auth()->check() ? redirect()->route('iam.home') : redirect()->route('login'));
