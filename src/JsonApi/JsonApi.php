<?php

namespace Laragento\JsonApi;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiRequest;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;
use Illuminate\Http\Response;
use Laragento\ApiDocs;

/**
 * The standard JSON:API (https://jsonapi.org) for the same addresses. A request with "Accept: application/vnd.api+json" gets a document
 * with data, relationships, included, links, meta and errors; every other request gets the short JSON.
 *
 *   /api/categories/14/products?filter[color]=49&sort=-price&page[number]=2&page[size]=24&fields[products]=name,price
 *
 * Api::routes() has this middleware. It is the first one also for your own middleware when you name it before them, so that their
 * errors are in the same form: Route::middleware([JsonApi::class, 'throttle:60,1'])->group(fn () => Api::routes());
 */
class JsonApi
{
    public const TYPE = 'application/vnd.api+json';

    public function handle(Request $request, Closure $next)
    {
        $body = strtolower((string) $request->header('Content-Type'));
        if (str_starts_with($body, self::TYPE) && ! self::isAllowed($body)) {
            return self::errors(415, 'The media type can have only the parameters "ext" and "profile"');
        }
        $accepted = array_filter(array_map('trim', explode(',', strtolower((string) $request->header('Accept')))), fn ($one) => str_starts_with($one, self::TYPE));
        if ($accepted && ! array_filter($accepted, self::isAllowed(...))) {
            return self::errors(406, 'The media type can have only the parameters "ext" and "profile"');
        }
        if (str_starts_with($body, self::TYPE)) {
            // {"data": {"type": "carts", "attributes": {...}}}: the API needs the attributes
            $request->json()->replace((array) $request->json('data.attributes', $request->input('data.attributes', [])));
        }
        if (! $accepted) {
            return $next($request)->setVary('Accept', false);
        }
        if (! class_exists(JsonApiResource::class)) {
            return self::errors(406, 'JSON:API needs a newer Laravel');
        }
        $standard = JsonApiRequest::createFrom($request);
        [$path, $schema] = ApiDocs::answer($request->getMethod(), (string) $request->route()?->uri());
        self::translate($request, $schema);
        $response = $next($request);

        return ($response instanceof JsonResponse || ! $response->isSuccessful()
            ? self::convert($standard, $request, $response, $path, $schema) : $response)->setVary('Accept', false);
    }

    /** Only "ext" and "profile" may follow the type; "q" is not of the type but of the header */
    private static function isAllowed(string $type): bool
    {
        // no extension is known here
        return ! array_filter(array_map('trim', array_slice(explode(';', $type), 1)), fn ($one) => ! preg_match('/^(profile|q)\s*=/', $one));
    }

    /** The words of the standard into the ones of the API */
    private static function translate(Request $request, string $schema): void
    {
        $query = $request->query;
        $page = $query->all()['page'] ?? null;
        if (is_array($page)) {
            $query->remove('page');
            isset($page['number']) && $query->set('page', $page['number']);
            isset($page['size']) && $query->set('per_page', $page['size']);
        }
        $fields = $query->all()['fields'] ?? null;
        $query->remove('fields');
        // what nobody wants is not read; for the other answers the resources leave the fields out
        $wanted = is_array($fields) && is_string($fields['products'] ?? null)
            ? ['id', ...array_map(fn ($name) => $name === 'product_type' ? 'type' : $name, array_filter(array_map('trim', explode(',', $fields['products']))))] : null;
        if ($wanted && $schema === 'Product') {
            $query->set('fields', implode(',', $wanted));
        } elseif ($wanted && $schema === 'ProductList') {
            $query->set('fields', 'total,page,pages,filters,price,items.'.implode(',items.', $wanted));
        }
    }

    private static function convert(Request $standard, Request $request, $response, string $path, string $schema)
    {
        $status = $response->getStatusCode();
        $answer = $response instanceof JsonResponse ? $response->getData(true) : [];
        if (! $response->isSuccessful()) {
            // a wrong word in the address is 400 in the standard, 422 is for what was sent
            $status = $status === 422 && $request->isMethodSafe() ? 400 : $status;
            $converted = self::errors($status, (string) (is_array($answer) ? $answer['message'] ?? '' : ''));
        } else {
            $names = $request->route()->originalParameters();
            $document = Document::of($schema, (array) $answer, $names, $path);
            $more = array_filter(['meta' => $document['meta'] ?? null, 'links' => self::links($standard, $document['pages'] ?? null)])
                + ['jsonapi' => ['version' => '1.1']];
            if (! array_key_exists('data', $document)) {
                $converted = new JsonResponse($more);
            } elseif (array_is_list($document['data'])) {
                $converted = Resource::collection($document['data'])->additional($more)->toResponse($standard);
            } else {
                $converted = (new Resource($document['data']))->additional($more)->toResponse($standard);
            }
            $converted->setStatusCode($status);
        }
        // the limits of requests, cookies and what other middleware has added
        foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
            in_array(strtolower($name), ['content-type', 'content-length'], true) || $converted->headers->set($name, $values);
        }
        $converted->headers->set('Content-Type', self::TYPE);

        return $converted;
    }

    private static function links(Request $request, ?array $pages): array
    {
        $query = $request->query->all();
        $url = fn (array $query) => $request->url().($query ? '?'.http_build_query($query) : '');
        if ($pages === null) {
            return ['self' => $url($query)];
        }
        [$page, $last] = $pages;
        $size = is_array($query['page'] ?? null) ? array_diff_key($query['page'], ['number' => 1]) : [];
        $to = fn (int $number) => $url(['page' => ['number' => $number] + $size] + $query);

        return ['self' => $url($query), 'first' => $to(1), 'prev' => $page > 1 ? $to($page - 1) : null, 'next' => $page < $last ? $to($page + 1) : null, 'last' => $to($last)];
    }

    private static function errors(int $status, string $detail): JsonResponse
    {
        $error = ['status' => (string) $status, 'title' => Response::$statusTexts[$status] ?? 'Error'] + ($detail === '' ? [] : ['detail' => $detail]);

        return new JsonResponse(['errors' => [$error], 'jsonapi' => ['version' => '1.1']], $status, ['Content-Type' => self::TYPE]);
    }
}
