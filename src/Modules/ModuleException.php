<?php

namespace Laragento\Modules;

use Laragento\JsonApi\JsonApi;

/** Something that a visitor or a programmer asked for is not possible; the message says why */
class ModuleException extends \RuntimeException
{
    /**
     * Laravel asks the exception first. In the API of Api::routes() the answer is 422 with the message, also in a project that has no
     * handler for it; everywhere else the project decides, as the Laravel Storefront does with its pages.
     *
     * @param  \Illuminate\Http\Request  $request
     */
    public function render($request): mixed
    {
        $isApi = in_array(JsonApi::class, $request->route()?->gatherMiddleware() ?? [], true);

        return $isApi ? response()->json(['message' => __($this->getMessage())], 422) : false;
    }
}
