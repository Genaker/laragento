<?php

namespace App;

use Illuminate\Support\Facades\URL;
use Laragento\Models\CustomerEntity;

/** The address where a customer sets a new password, for a letter. After a change of the password it is not good any more */
class PasswordLink
{
    public function __construct(protected Shop $shop) {}

    /** The address of the store is from the settings: the one of the request can be made up by somebody else */
    public function of(CustomerEntity $customer, \DateTimeInterface $until): string
    {
        return rtrim(config('app.url'), '/').URL::temporarySignedRoute('reset', $until, ['id' => $customer->entity_id, 'mark' => $this->shop->mark($customer)], absolute: false);
    }
}
