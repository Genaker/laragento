<?php

namespace Laragento\GraphQl;

use GraphQL\Error\ClientAware;
use GraphQL\Error\ProvidesExtensions;

/** A mistake that the client may read, with the categories of Magento */
class GraphQlException extends \RuntimeException implements ClientAware, ProvidesExtensions
{
    public const INPUT = 'graphql-input';

    public const NOT_FOUND = 'graphql-no-such-entity';

    public const NOT_ALLOWED = 'graphql-authorization';

    public const NOT_LOGGED_IN = 'graphql-authentication';

    public function __construct(string $message, private readonly string $category = self::INPUT)
    {
        parent::__construct($message);
    }

    public function isClientSafe(): bool
    {
        return true;
    }

    public function getExtensions(): array
    {
        return ['category' => $this->category];
    }
}
