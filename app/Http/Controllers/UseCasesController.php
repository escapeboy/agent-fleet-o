<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Route;

/**
 * Serves individual use-case landing pages.
 * Used by GET /use-cases/{slug} in routes/web.php.
 * Separated from a closure so routes can be cached (route:cache).
 */
class UseCasesController
{
    public function __invoke(string $slug): View
    {
        $uc = config("use_cases.{$slug}");
        abort_if(! $uc, 404);

        $starterTemplate = isset($uc['agent_template'])
            ? collect(config('agent-templates', []))->firstWhere('slug', $uc['agent_template'])
            : null;

        $registerUrl = url('/');
        if (Route::has('register')) {
            $registerUrl = route('register', $starterTemplate ? ['template' => $starterTemplate['slug']] : []);
        }

        $analyticsLabel = 'use_case_'.str_replace('-', '_', $slug);

        return view('use-cases.show', compact('slug', 'uc', 'starterTemplate', 'registerUrl', 'analyticsLabel'));
    }
}
