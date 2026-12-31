<?php

namespace Laragento\GraphQl;

/** The "uid" of Magento: an ID, or several parts of it, in base64 */
class Uid
{
    public static function of(int|string ...$parts): string
    {
        return base64_encode(implode('/', $parts));
    }

    public static function read(string $uid): string
    {
        $id = base64_decode($uid, true);
        if ($id === false || base64_encode($id) !== $uid) {
            throw new GraphQlException("Value of uid \"{$uid}\" is incorrect.");
        }

        return $id;
    }
}
