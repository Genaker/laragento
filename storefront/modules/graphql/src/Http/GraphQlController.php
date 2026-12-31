<?php

namespace Laragento\GraphQl\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\GraphQlException;
use Laragento\GraphQl\Server;
use Laragento\Modules\Cache;

/** One address for all questions: POST with JSON, or GET with ?query=, as in Magento */
class GraphQlController
{
    public function __invoke(Request $request, Server $server): JsonResponse
    {
        try {
            $answer = Cache::make()->batch(fn () => $server->answer(...$this->question($request), context: Context::of($request), isReading: $request->isMethod('GET')));
        } catch (GraphQlException $e) {
            $status = $e->getExtensions()['category'] === GraphQlException::NOT_LOGGED_IN ? 401 : 200;
            $answer = ['errors' => [['message' => $e->getMessage(), 'extensions' => $e->getExtensions()]]];
        } catch (\Throwable $e) {
            // a client of GraphQL reads only JSON
            report($e);
            $status = 500;
            $answer = ['errors' => [['message' => 'Internal server error']]];
        }

        return new JsonResponse($answer, $status ?? 200, options: JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array{query: string, variables: array, operation: ?string} */
    private function question(Request $request): array
    {
        if ($request->isMethod('GET')) {
            $all = $request->query();
        } else {
            $all = json_decode($request->getContent(), true);
            if (! is_array($all)) {
                throw new GraphQlException('Unable to parse the request.');
            }
        }
        $variables = $all['variables'] ?? [];
        if (is_string($variables)) {
            $variables = $variables === '' ? [] : json_decode($variables, true);
        }
        $operation = $all['operationName'] ?? null;
        if (! is_string($all['query'] ?? null) || $all['query'] === '' || ! is_array($variables) || ! (is_string($operation) || $operation === null)) {
            throw new GraphQlException('Syntax Error: Unexpected <EOF>');
        }

        return ['query' => $all['query'], 'variables' => $variables, 'operation' => $operation ?: null];
    }
}
