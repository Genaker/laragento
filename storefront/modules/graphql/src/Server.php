<?php

namespace Laragento\GraphQl;

use GraphQL\Error\ClientAware;
use GraphQL\Error\DebugFlag;
use GraphQL\Error\Error;
use GraphQL\Error\FormattedError;
use GraphQL\Error\SyntaxError;
use GraphQL\Executor\Executor;
use GraphQL\GraphQL;
use GraphQL\Language\AST\DocumentNode;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Language\Parser;
use GraphQL\Type\Schema;
use GraphQL\Validator\DocumentValidator;
use GraphQL\Validator\Rules\DisableIntrospection;
use GraphQL\Validator\Rules\QueryComplexity;
use GraphQL\Validator\Rules\QueryDepth;
use Laragento\GraphQl\Schema\SchemaBuilder;
use Laragento\Modules\Cache;
use Laragento\Modules\ModuleException;

/** Answers a question. app(Server::class)->answer('{storeConfig{store_name}}', context: $context) */
class Server
{
    public function __construct(private readonly SchemaBuilder $builder) {}

    /** @param bool $isReading a request that must not change anything */
    public function answer(string $query, array $variables = [], ?string $operation = null, ?Context $context = null, bool $isReading = false): array
    {
        $schema = $this->builder->schema();
        try {
            $document = Parser::parse($query);
        } catch (SyntaxError $e) {
            return ['errors' => [$this->error($e)]];
        }
        foreach ($isReading ? $document->definitions : [] as $one) {
            if ($one instanceof OperationDefinitionNode && $one->operation !== 'query') {
                throw new GraphQlException('Mutation requests allowed only for POST requests');
            }
        }
        if ($errors = $this->check($schema, $document, $query)) {
            return ['errors' => array_map($this->error(...), $errors)];
        }
        // the library has one executor for the whole process, so another user of it gets its own back
        $usual = Executor::getImplementationFactory();
        Executor::setImplementationFactory([QuickExecutor::class, 'create']);
        try {
            $result = GraphQL::executeQuery(
                $schema, $document, null, $context, $variables, $operation,
                new FieldReader($this->builder->resolvers()),
                // the rest is checked already. This one depends on the variables
                [new QueryComplexity(config('graphql.complexity'))],
            );
        } finally {
            Executor::setImplementationFactory($usual);
        }
        $result->setErrorFormatter(fn (\Throwable $e) => $this->error($e));

        return $result->toArray();
    }

    /**
     * A frontend asks the same questions all day long, so one that is right is remembered: until the schema or the settings change
     *
     * @return Error[]
     */
    private function check(Schema $schema, DocumentNode $document, string $query): array
    {
        $isOpen = (bool) config('graphql.introspection');
        $depth = (int) config('graphql.depth');
        $key = 'graphql.right.'.hash('xxh128', serialize([$this->builder->version(), $depth, $isOpen, $query]));
        if (Cache::make()->get(Cache::DATA, $key)) {
            return [];
        }
        $errors = DocumentValidator::validate($schema, $document, [
            ...DocumentValidator::allRules(), new QueryDepth($depth), new DisableIntrospection($isOpen ? DisableIntrospection::DISABLED : DisableIntrospection::ENABLED),
        ]);
        $errors || Cache::make()->put(Cache::DATA, $key, true, [], microtime(true));

        return $errors;
    }

    private function error(\Throwable $e): array
    {
        $cause = $e->getPrevious();
        if ($cause instanceof ModuleException) {
            $e = new Error($cause->getMessage(), $e->getNodes(), $e->getSource(), $e->getPositions(), $e->getPath(), new GraphQlException($cause->getMessage()));
        } elseif ($cause && ! $cause instanceof ClientAware) {
            report($cause);
        }

        return FormattedError::createFromException($e, config('app.debug') ? DebugFlag::INCLUDE_DEBUG_MESSAGE : DebugFlag::NONE);
    }
}
