<?php

namespace Laragento\GraphQl\Resolvers;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Resolver;
use Laragento\GraphQl\Uid;
use Laragento\Modules\Newsletter;

class Customer implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $customer = $context->customer();
        $answer = array_fill_keys(['prefix', 'middlename', 'suffix', 'gender', 'taxvat', 'firstname', 'lastname', 'email'], null);
        foreach ($answer as $field => $empty) {
            $answer[$field] = $customer->{$field};
        }

        return $answer + [
            'id' => Uid::of((int) $customer->entity_id), 'group' => ['uid' => Uid::of((int) $customer->group_id)],
            // Magento does not show it since 2.4.7, the group is in "group"
            'group_id' => null,
            'created_at' => $customer->created_at?->format('Y-m-d H:i:s'), 'date_of_birth' => $customer->dob === null ? null : substr((string) $customer->dob, 0, 10),
            'is_subscribed' => isset($info->getFieldSelection()['is_subscribed']) && Newsletter::make()->isSubscribed($customer, $context->store()),
        ];
    }
}
