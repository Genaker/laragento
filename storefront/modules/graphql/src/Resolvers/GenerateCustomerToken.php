<?php

namespace Laragento\GraphQl\Resolvers;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\GraphQlException;
use Laragento\GraphQl\Resolver;
use Laragento\Modules\Customers;
use Laragento\Modules\Tokens;

/** Log in: the answer is a JWT, which Magento takes too */
class GenerateCustomerToken implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        foreach (['email', 'password'] as $field) {
            if ($args[$field] === '') {
                throw new GraphQlException("Specify the \"{$field}\" value.");
            }
        }
        // Customers counts the wrong passwords and locks the account, as Magento does
        $customer = Customers::make()->login($args['email'], $args['password'], $context->store())
            ?? throw new GraphQlException('The account sign-in was incorrect or your account is disabled temporarily. Please wait and try again later.', GraphQlException::NOT_LOGGED_IN);

        return ['token' => Tokens::make()->issue($customer)];
    }
}
