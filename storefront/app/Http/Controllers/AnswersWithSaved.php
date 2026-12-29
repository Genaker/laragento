<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;

/** The buttons work without JavaScript too: then it is a form, and the visitor is on the same page again */
trait AnswersWithSaved
{
    protected function done(string $message): JsonResponse|RedirectResponse
    {
        return request()->expectsJson() ? response()->json(['message' => __($message)] + $this->saved->state()) : back()->with('message', __($message));
    }
}
