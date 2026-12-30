<?php

namespace Laragento\NovaPoshta\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laragento\Modules\ModuleException;
use Laragento\NovaPoshta\Api;

/** What the fields of the checkout ask while the customer types. The API of Nova Poshta is asked by the store, not by the browser */
class NovaPoshtaController
{
    public function __construct(protected Api $api) {}

    public function cities(Request $request): JsonResponse
    {
        return $this->answer(fn () => $this->api->cities($request->string('q')->toString()));
    }

    public function branches(Request $request): JsonResponse
    {
        return $this->answer(fn () => $this->api->branches($request->string('city')->toString(), $request->string('q')->toString()));
    }

    protected function answer(\Closure $find): JsonResponse
    {
        try {
            return response()->json($find());
        } catch (ModuleException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }
}
